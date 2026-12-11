<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AccountSecurity
{
    public const MAX_ATTEMPTS = 5;

    public const LOCK_MINUTES = 15;

    public const LOCK_MINUTES_CAP = 240;

    public const MIN_LOCK_ATTEMPTS = 3;

    public const MAX_LOCK_ATTEMPTS = 10;

    public const CODE_MINUTES = 10;

    public const CODE_ATTEMPTS = 5;

    public const RESEND_SECONDS = 60;

    public const TRUST_DAYS = 30;

    public const RESET_MINUTES = 60;

    public const INVITE_DAYS = 3;

    public static function ready(): bool
    {
        static $ready = null;

        return $ready ??= Schema::hasTable('account_tokens') && Schema::hasColumn('users', 'locked_until');
    }

    public static function type(User|Customer $account): string
    {
        return $account instanceof Customer ? 'customer' : 'user';
    }

    private static function hash(string $value): string
    {
        return hash_hmac('sha256', $value, (string) config('app.key'));
    }

    private static function find(string $type, string $id): User|Customer|null
    {
        return $type === 'customer' ? Customer::with('tenant')->find($id) : User::with('tenant')->find($id);
    }

    private static function tenantOf(User|Customer $account): ?Tenant
    {
        return $account->tenant_id ? Tenant::with(['settings', 'businessType'])->find($account->tenant_id) : null;
    }

    public static function lockedMinutes(User|Customer $account): ?int
    {
        if (!self::ready() || !$account->locked_until || Carbon::parse($account->locked_until)->isPast()) {
            return null;
        }

        return max(1, (int) ceil(now()->diffInSeconds(Carbon::parse($account->locked_until)) / 60));
    }

    public static function tenantAttempts(Tenant $tenant): int
    {
        return max(self::MIN_LOCK_ATTEMPTS, min(self::MAX_LOCK_ATTEMPTS, (int) ($tenant->rules()['security.lock_attempts'] ?? self::MAX_ATTEMPTS)));
    }

    public static function maxAttempts(User|Customer $account): int
    {
        $tenant = $account->tenant_id ? self::tenantOf($account) : null;

        return $tenant ? self::tenantAttempts($tenant) : self::MAX_ATTEMPTS;
    }

    public static function lockMinutesFor(User|Customer $account): int
    {
        $recent = Schema::hasTable('audit_events') ? (int) Rls::bypass(fn () => DB::table('audit_events')
            ->where('action', 'auth.locked')
            ->where('entity_type', self::type($account))
            ->where('entity_id', $account->id)
            ->where('created_at', '>', now()->subDay())
            ->count()) : 0;

        return min(self::LOCK_MINUTES_CAP, self::LOCK_MINUTES * (2 ** min($recent, 5)));
    }

    public static function minutesText(int $minutes): string
    {
        if ($minutes < 60) {
            return "{$minutes} minutos";
        }

        $hours = intdiv($minutes, 60);

        return $hours === 1 ? '1 hora' : "{$hours} horas";
    }

    public const ACCOUNT_FACTOR = 3;

    public const WINDOW_HOURS = 24;

    private const ALL_SOURCES = '*todos';

    public static function locksReady(): bool
    {
        static $ready = null;

        return $ready ??= self::ready() && Schema::hasColumn('customers', 'pending_email');
    }

    public static function source(Request $request): string
    {
        $device = (string) $request->input('device_id', '');

        return preg_match('/^[A-Za-z0-9_-]{16,64}$/', $device) === 1
            ? 'equipo:' . $device
            : 'red:' . $request->ip() . '|' . mb_substr((string) $request->userAgent(), 0, 255);
    }

    private static function lockRows(User|Customer $account)
    {
        return DB::table('account_tokens')->where('kind', 'login_lock')->where('account_type', self::type($account))->where('account_id', $account->id);
    }

    public static function lockedFor(Request $request, User|Customer $account): ?int
    {
        if (!self::locksReady()) {
            return self::lockedMinutes($account);
        }

        $until = self::lockRows($account)
            ->whereIn('token_hash', [self::hash(self::source($request)), self::hash(self::ALL_SOURCES)])
            ->whereNotNull('used_at')
            ->where('expires_at', '>', now())
            ->max('expires_at');

        return $until ? max(1, (int) ceil(now()->diffInSeconds(Carbon::parse($until)) / 60)) : null;
    }

    public static function failed(Request $request, User|Customer $account): void
    {
        if (!self::ready() || self::lockedFor($request, $account)) {
            return;
        }

        if (!self::locksReady()) {
            self::failedWholeAccount($request, $account);

            return;
        }

        $max = self::maxAttempts($account);
        $hash = self::hash(self::source($request));
        $row = self::lockRows($account)->where('token_hash', $hash)->first();

        if ($row && ($row->used_at || Carbon::parse($row->expires_at)->isPast())) {
            self::lockRows($account)->where('id', $row->id)->delete();
            $row = null;
        }

        $attempts = (int) ($row->attempts ?? 0) + 1;
        $total = (int) $account->failed_logins + 1;
        $values = ['failed_logins' => $total];
        $place = ['ip' => mb_substr((string) $request->ip(), 0, 45), 'user_agent' => mb_substr((string) $request->userAgent(), 0, 255)];

        if ($attempts >= $max) {
            $minutes = self::lockMinutesFor($account);
            $until = now()->addMinutes($minutes);
            self::saveLock($account, $hash, $row?->id, ['attempts' => $attempts, 'used_at' => now(), 'expires_at' => $until] + $place);
            $values['locked_until'] = $account->locked_until && Carbon::parse($account->locked_until)->gt($until) ? $account->locked_until : $until;
            self::lockedNotice($request, $account, $max, $minutes, 'device');
        } else {
            self::saveLock($account, $hash, $row?->id, ['attempts' => $attempts, 'used_at' => null, 'expires_at' => now()->addHours(self::WINDOW_HOURS)] + $place);
        }

        if ($total >= $max * self::ACCOUNT_FACTOR) {
            $minutes = self::lockMinutesFor($account);
            $until = now()->addMinutes($minutes);
            self::lockRows($account)->where('token_hash', self::hash(self::ALL_SOURCES))->delete();
            self::saveLock($account, self::hash(self::ALL_SOURCES), null, ['attempts' => $total, 'used_at' => now(), 'expires_at' => $until] + $place);
            $values = ['failed_logins' => 0, 'locked_until' => $until];
            self::lockedNotice($request, $account, $total, $minutes, 'account');
        }

        $account->forceFill($values)->saveQuietly();
    }

    private static function saveLock(User|Customer $account, string $hash, ?string $id, array $values): void
    {
        if ($id) {
            DB::table('account_tokens')->where('id', $id)->update($values);

            return;
        }

        DB::table('account_tokens')->insert($values + [
            'id'           => (string) Str::uuid(),
            'kind'         => 'login_lock',
            'account_type' => self::type($account),
            'account_id'   => $account->id,
            'token_hash'   => $hash,
            'created_at'   => now(),
        ]);
    }

    private static function failedWholeAccount(Request $request, User|Customer $account): void
    {
        $count = (int) $account->failed_logins + 1;
        $values = ['failed_logins' => $count];
        $max = self::maxAttempts($account);
        $minutes = $count >= $max ? self::lockMinutesFor($account) : 0;

        if ($count >= $max) {
            $values = ['failed_logins' => 0, 'locked_until' => now()->addMinutes($minutes)];
        }

        $account->forceFill($values)->saveQuietly();

        if ($count >= $max) {
            self::lockedNotice($request, $account, $max, $minutes, 'account');
        }
    }

    private static function lockedNotice(Request $request, User|Customer $account, int $attempts, int $minutes, string $scope): void
    {
        Audit::log($request, 'auth.locked', [
            'actor'        => $account,
            'tenant'       => $account->tenant_id,
            'impersonator' => null,
            'entity_type'  => self::type($account),
            'entity_id'    => $account->id,
            'after'        => ['attempts' => $attempts, 'minutes' => $minutes, 'scope' => $scope],
        ]);

        $tenant = self::tenantOf($account);
        $time = self::minutesText($minutes);
        $where = $tenant ? ' en <strong>' . e($tenant->name) . '</strong>' : '';
        $longer = $minutes > self::LOCK_MINUTES ? ' Es más tiempo que la vez anterior porque se repitió en el mismo día.' : '';

        if ($scope === 'device') {
            $device = self::deviceLabel((string) $request->userAgent());
            $subject = 'Bloqueamos un equipo por ' . $time;
            $body = '<p>Hola ' . e($account->first_name) . ':</p><p>Alguien escribió mal la contraseña de tu cuenta ' . $attempts . ' veces seguidas' . $where . ' desde ' . e($device) . ' (dirección ' . e((string) $request->ip()) . '). Por seguridad bloqueamos el ingreso desde ese equipo ' . $time . '.' . $longer . '</p>'
                . '<p>Desde tus otros equipos puedes seguir entrando como siempre. Si fuiste tú, espera y vuelve a intentarlo, o usa "¿Olvidaste tu contraseña?". Si no fuiste tú, cambia tu contraseña cuando vuelvas a entrar.</p>';
        } else {
            $subject = 'Bloqueamos tu cuenta por ' . $time;
            $body = '<p>Hola ' . e($account->first_name) . ':</p><p>Escribieron mal la contraseña de tu cuenta ' . $attempts . ' veces' . $where . ', desde varios equipos. Por seguridad bloqueamos la cuenta ' . $time . '.' . $longer . '</p>'
                . '<p>Si fuiste tú, espera y vuelve a intentarlo, o usa "¿Olvidaste tu contraseña?". Si no fuiste tú, cambia tu contraseña cuando vuelvas a entrar.</p>';
        }

        PlatformMail::trySend($account->email, $subject, $body, $tenant);
    }

    public static function succeeded(User|Customer $account, ?Request $request = null): void
    {
        if (!self::ready()) {
            return;
        }

        if (self::locksReady() && $request) {
            self::lockRows($account)->where('token_hash', self::hash(self::source($request)))->delete();
            $until = self::lockRows($account)->whereNotNull('used_at')->where('expires_at', '>', now())->max('expires_at');

            if ($account->failed_logins || $account->locked_until) {
                $account->forceFill(['failed_logins' => 0, 'locked_until' => $until])->saveQuietly();
            }

            return;
        }

        if ($account->failed_logins || $account->locked_until) {
            $account->forceFill(['failed_logins' => 0, 'locked_until' => null])->saveQuietly();
        }
    }

    public static function unlock(User|Customer $account): void
    {
        if (self::locksReady()) {
            self::lockRows($account)->delete();
        }

        $account->forceFill(['failed_logins' => 0, 'locked_until' => null])->saveQuietly();
    }

    public static function codeRequired(User|Customer $account): bool
    {
        if (!self::ready() || !PlatformMail::ready()) {
            return false;
        }

        if ($account instanceof Customer) {
            return self::locksReady() && (bool) $account->verify_email_on_login && !$account->email_verified_at;
        }

        if ($account->mfa_mode === 'off') {
            return false;
        }

        if ($account->mfa_mode === 'required') {
            return true;
        }

        if (!$account->tenant_id) {
            return ($account->isSaasAdmin() || $account->isSaasSupport()) && (bool) \App\Models\PlatformSetting::value('mfa_platform');
        }

        $tenant = self::tenantOf($account);

        return $tenant && $account->isTenantAdmin() && self::adminRule($tenant);
    }

    public static function adminRule(Tenant $tenant): bool
    {
        return (bool) ($tenant->rules()['security.mfa_admin'] ?? \App\Models\PlatformSetting::value('mfa_tenant_admins'));
    }

    public static function trusted(User|Customer $account, ?string $device): bool
    {
        if (!$device || !self::ready()) {
            return false;
        }

        return DB::table('account_tokens')
            ->where('kind', 'trusted_device')
            ->where('account_type', self::type($account))
            ->where('account_id', $account->id)
            ->where('token_hash', self::hash($device))
            ->where('expires_at', '>', now())
            ->exists();
    }

    public static function challenge(Request $request, User|Customer $account): array
    {
        DB::table('account_tokens')
            ->where('kind', 'login_code')
            ->where('account_type', self::type($account))
            ->where('account_id', $account->id)
            ->whereNull('used_at')
            ->update(['used_at' => now()]);

        $id = (string) Str::uuid();
        $code = self::code();

        DB::table('account_tokens')->insert([
            'id'           => $id,
            'kind'         => 'login_code',
            'account_type' => self::type($account),
            'account_id'   => $account->id,
            'token_hash'   => self::hash($id . ':' . $code),
            'expires_at'   => now()->addMinutes(self::CODE_MINUTES),
            'sent_at'      => now(),
            'ip'           => mb_substr((string) $request->ip(), 0, 45),
            'user_agent'   => mb_substr((string) $request->userAgent(), 0, 255),
            'created_at'   => now(),
        ]);

        self::sendCode($account, $code);

        return [
            'requires_code' => true,
            'challenge'     => $id,
            'email_hint'    => PlatformMail::mask($account->email),
            'minutes'       => self::CODE_MINUTES,
            'trust_days'    => self::TRUST_DAYS,
        ];
    }

    private static function code(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    private static function sendCode(User|Customer $account, string $code): void
    {
        $tenant = self::tenantOf($account);

        PlatformMail::send(
            $account->email,
            "{$code} es tu código para entrar",
            '<p>Hola ' . e($account->first_name) . ':</p><p>Tu código para entrar' . ($tenant ? ' a <strong>' . e($tenant->name) . '</strong>' : ' a ' . e(PlatformMail::productName())) . ' es:</p>'
                . '<h2>' . $code . '</h2>'
                . '<p>Vence en ' . self::CODE_MINUTES . ' minutos. Si no intentaste entrar, ignora este correo y cambia tu contraseña.</p>',
            $tenant,
        );
    }

    private static function pending(string $challenge): ?object
    {
        if (!Str::isUuid($challenge)) {
            return null;
        }

        return DB::table('account_tokens')->where('id', $challenge)->where('kind', 'login_code')->first();
    }

    public static function resend(Request $request, string $challenge): array
    {
        $row = self::pending($challenge);

        if (!$row || $row->used_at || Carbon::parse($row->expires_at)->isPast()) {
            throw ValidationException::withMessages(['code' => 'Este ingreso venció. Vuelve a escribir tu contraseña.']);
        }

        $wait = self::RESEND_SECONDS - (int) Carbon::parse($row->sent_at)->diffInSeconds(now());

        if ($wait > 0) {
            throw ValidationException::withMessages(['code' => "Espera {$wait} segundos para pedir otro código."]);
        }

        $account = self::find($row->account_type, $row->account_id);
        abort_unless($account, 404);
        $code = self::code();

        DB::table('account_tokens')->where('id', $row->id)->update([
            'token_hash' => self::hash($row->id . ':' . $code),
            'attempts'   => 0,
            'expires_at' => now()->addMinutes(self::CODE_MINUTES),
            'sent_at'    => now(),
        ]);

        self::sendCode($account, $code);

        return ['message' => 'Te enviamos un código nuevo a ' . PlatformMail::mask($account->email) . '.'];
    }

    public static function verify(Request $request, string $challenge, string $code): User|Customer
    {
        $row = self::pending($challenge);

        if (!$row || $row->used_at || Carbon::parse($row->expires_at)->isPast()) {
            throw ValidationException::withMessages(['code' => 'El código venció. Vuelve a escribir tu contraseña para recibir otro.']);
        }

        $account = self::find($row->account_type, $row->account_id);
        abort_unless($account, 404);

        if (!hash_equals($row->token_hash, self::hash($row->id . ':' . preg_replace('/\D/', '', $code)))) {
            $attempts = (int) $row->attempts + 1;
            DB::table('account_tokens')->where('id', $row->id)->update(['attempts' => $attempts] + ($attempts >= self::CODE_ATTEMPTS ? ['used_at' => now()] : []));

            Audit::log($request, 'auth.code_failed', [
                'actor'        => $account,
                'tenant'       => $account->tenant_id,
                'impersonator' => null,
                'entity_type'  => self::type($account),
                'entity_id'    => $account->id,
            ]);

            if ($attempts >= self::CODE_ATTEMPTS) {
                self::failed($request, $account);
                throw ValidationException::withMessages(['code' => 'Escribiste mal el código ' . self::CODE_ATTEMPTS . ' veces. Vuelve a escribir tu contraseña para recibir otro.']);
            }

            $left = self::CODE_ATTEMPTS - $attempts;
            throw ValidationException::withMessages(['code' => "Ese código no es correcto. Te quedan {$left} " . ($left === 1 ? 'intento' : 'intentos') . '.']);
        }

        DB::table('account_tokens')->where('id', $row->id)->update(['used_at' => now()]);

        if ($account instanceof Customer) {
            self::markEmailVerified($account);
        }

        return $account;
    }

    public static function trust(Request $request, User|Customer $account): string
    {
        $device = Str::random(48);

        DB::table('account_tokens')->insert([
            'id'           => (string) Str::uuid(),
            'kind'         => 'trusted_device',
            'account_type' => self::type($account),
            'account_id'   => $account->id,
            'token_hash'   => self::hash($device),
            'expires_at'   => now()->addDays(self::TRUST_DAYS),
            'ip'           => mb_substr((string) $request->ip(), 0, 45),
            'user_agent'   => mb_substr((string) $request->userAgent(), 0, 255),
            'created_at'   => now(),
        ]);

        return $device;
    }

    public static function devices(User|Customer $account, ?string $current): array
    {
        $currentHash = $current ? self::hash($current) : null;

        return DB::table('account_tokens')
            ->where('kind', 'trusted_device')
            ->where('account_type', self::type($account))
            ->where('account_id', $account->id)
            ->where('expires_at', '>', now())
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($row) => [
                'id'         => $row->id,
                'label'      => self::deviceLabel((string) $row->user_agent),
                'ip'         => $row->ip,
                'created_at' => $row->created_at,
                'expires_at' => $row->expires_at,
                'current'    => $currentHash !== null && hash_equals($row->token_hash, $currentHash),
            ])
            ->all();
    }

    public static function forgetDevice(User|Customer $account, string $id): bool
    {
        return \Illuminate\Support\Str::isUuid($id) && DB::table('account_tokens')
            ->where('id', $id)
            ->where('kind', 'trusted_device')
            ->where('account_type', self::type($account))
            ->where('account_id', $account->id)
            ->delete() > 0;
    }

    public static function deviceLabel(string $agent): string
    {
        $browser = match (true) {
            str_contains($agent, 'Edg/')                                   => 'Edge',
            str_contains($agent, 'OPR/')                                   => 'Opera',
            str_contains($agent, 'Firefox/')                               => 'Firefox',
            str_contains($agent, 'Chrome/')                                => 'Chrome',
            str_contains($agent, 'Safari/')                                => 'Safari',
            default                                                        => 'Navegador',
        };
        $system = match (true) {
            str_contains($agent, 'Android')                                => 'Android',
            str_contains($agent, 'iPhone') || str_contains($agent, 'iPad') => 'iPhone o iPad',
            str_contains($agent, 'Windows')                                => 'Windows',
            str_contains($agent, 'Mac OS')                                 => 'Mac',
            str_contains($agent, 'Linux')                                  => 'Linux',
            default                                                        => null,
        };

        return $system ? "{$browser} en {$system}" : $browser;
    }

    public static function trustedCount(User|Customer $account): int
    {
        return self::ready() ? DB::table('account_tokens')->where('kind', 'trusted_device')->where('account_type', self::type($account))->where('account_id', $account->id)->where('expires_at', '>', now())->count() : 0;
    }

    public static function resetSecondFactor(User|Customer $account): int
    {
        $devices = self::trustedCount($account);
        self::forgetDevices($account);
        DB::table('account_tokens')->where('kind', 'login_code')->where('account_type', self::type($account))->where('account_id', $account->id)->whereNull('used_at')->update(['used_at' => now()]);

        return $devices;
    }

    public static function forgetDevices(User|Customer $account): void
    {
        DB::table('account_tokens')->where('kind', 'trusted_device')->where('account_type', self::type($account))->where('account_id', $account->id)->delete();
    }

    public static function forgot(Request $request, string $email): ?bool
    {
        $email = mb_strtolower(trim($email));
        $accounts = User::with('tenant')->whereRaw('lower(email) = ?', [$email])->where('status', 'active')->get()
            ->concat(Customer::with('tenant')->whereRaw('lower(email) = ?', [$email])->where(fn ($q) => $q->whereNull('portal_enabled')->orWhere('portal_enabled', true))->get()->filter(fn (Customer $c) => $c->password_hash || ($c->tenant instanceof Tenant && self::portalLink($c->tenant))))
            ->filter(fn ($account) => !$account->tenant_id || $account->tenant?->isActive())
            ->values();

        if ($accounts->isEmpty()) {
            return null;
        }

        $recent = DB::table('account_tokens')->where('kind', 'reset')
            ->whereIn('account_id', $accounts->pluck('id'))
            ->where('created_at', '>', now()->subMinute())
            ->exists();

        if ($recent) {
            return null;
        }

        $links = [];

        foreach ($accounts as $account) {
            DB::table('account_tokens')->where('kind', 'reset')->where('account_type', self::type($account))->where('account_id', $account->id)->whereNull('used_at')->update(['used_at' => now()]);

            $token = Str::random(64);
            DB::table('account_tokens')->insert([
                'id'           => (string) Str::uuid(),
                'kind'         => 'reset',
                'account_type' => self::type($account),
                'account_id'   => $account->id,
                'token_hash'   => self::hash($token),
                'expires_at'   => now()->addMinutes(self::RESET_MINUTES),
                'sent_at'      => now(),
                'ip'           => mb_substr((string) $request->ip(), 0, 45),
                'user_agent'   => mb_substr((string) $request->userAgent(), 0, 255),
                'created_at'   => now(),
            ]);

            $where = $account->tenant?->name ?? 'Administración de ' . PlatformMail::productName();
            $who = $account instanceof Customer ? 'tu cuenta del portal' : 'tu cuenta del equipo';
            $links[] = ['url' => rtrim((string) config('app.frontend_url'), '/') . '/restablecer/' . $token, 'label' => "{$where} ({$who})"];

            Audit::log($request, 'auth.reset_requested', [
                'actor'        => $account,
                'tenant'       => $account->tenant_id,
                'impersonator' => null,
                'entity_type'  => self::type($account),
                'entity_id'    => $account->id,
            ]);
        }

        $first = $accounts->first();
        $tenant = $accounts->count() === 1 ? self::tenantOf($first) : null;
        $list = count($links) === 1
            ? '<p><a href="' . e($links[0]['url']) . '">Crear mi contraseña nueva</a></p>'
            : '<p>Tu correo tiene varias cuentas. Elige la que quieres cambiar:</p><ul>' . collect($links)->map(fn ($l) => '<li><a href="' . e($l['url']) . '">' . e($l['label']) . '</a></li>')->implode('') . '</ul>';

        return PlatformMail::trySend(
            $first->email,
            'Crea tu contraseña nueva',
            '<p>Hola ' . e($first->first_name) . ':</p><p>Pediste cambiar tu contraseña' . ($tenant ? ' de <strong>' . e($tenant->name) . '</strong>' : '') . '.</p>' . $list
                . '<p>El enlace vale ' . self::RESET_MINUTES . ' minutos y sirve una sola vez. Si no lo pediste, ignora este correo: tu contraseña sigue igual.</p>',
            $tenant,
        );
    }

    private static function resetRow(string $token): ?object
    {
        if (strlen($token) < 40 || strlen($token) > 100) {
            return null;
        }

        $row = DB::table('account_tokens')->whereIn('kind', ['reset', 'invite'])->where('token_hash', self::hash($token))->first();

        return $row && !$row->used_at && Carbon::parse($row->expires_at)->isFuture() ? $row : null;
    }

    public static function resetInfo(string $token): ?array
    {
        $row = self::resetRow($token);
        $account = $row ? self::find($row->account_type, $row->account_id) : null;

        if (!$account) {
            return null;
        }

        return [
            'email'   => PlatformMail::mask($account->email),
            'where'   => $account->tenant?->name ?? 'Administración de la plataforma',
            'account' => $row->account_type === 'customer' ? 'customer' : 'staff',
            'invite'  => $row->kind === 'invite',
            'name'    => $account->first_name,
        ];
    }

    public static function reset(Request $request, string $token, string $password): array
    {
        $row = self::resetRow($token);
        $account = $row ? self::find($row->account_type, $row->account_id) : null;

        if (!$account) {
            throw ValidationException::withMessages(['token' => 'Este enlace ya no sirve: venció o ya se usó. Pide uno nuevo.']);
        }

        DB::transaction(function () use ($row, $account, $password) {
            DB::table('account_tokens')->where('id', $row->id)->update(['used_at' => now()]);
            DB::table('account_tokens')->whereIn('kind', ['reset', 'invite'])->where('account_type', $row->account_type)->where('account_id', $account->id)->whereNull('used_at')->update(['used_at' => now()]);

            $values = ['password_hash' => Hash::make($password), 'failed_logins' => 0, 'locked_until' => null];

            if ($account instanceof Customer || Schema::hasColumn('users', 'must_change_password')) {
                $values['must_change_password'] = false;
            }

            $account->forceFill($values)->saveQuietly();
            $account->tokens()->delete();
        });

        self::forgetDevices($account);
        self::unlock($account);

        if ($account instanceof Customer) {
            self::markEmailVerified($account);
        }

        Audit::log($request, $row->kind === 'invite' ? 'auth.invite_accepted' : 'auth.password_reset', [
            'actor'        => $account,
            'tenant'       => $account->tenant_id,
            'impersonator' => null,
            'entity_type'  => self::type($account),
            'entity_id'    => $account->id,
        ]);

        return ['account' => $account, 'invite' => $row->kind === 'invite'];
    }

    public static function invite(User $user, Tenant $tenant, bool $card): bool
    {
        if (!self::ready() || !PlatformMail::ready()) {
            return false;
        }

        DB::table('account_tokens')->where('kind', 'invite')->where('account_type', 'user')->where('account_id', $user->id)->whereNull('used_at')->update(['used_at' => now()]);
        $token = Str::random(64);
        DB::table('account_tokens')->insert([
            'id'           => (string) Str::uuid(),
            'kind'         => 'invite',
            'account_type' => 'user',
            'account_id'   => $user->id,
            'token_hash'   => self::hash($token),
            'expires_at'   => now()->addDays(self::INVITE_DAYS),
            'sent_at'      => now(),
            'created_at'   => now(),
        ]);

        $url = rtrim((string) config('app.frontend_url'), '/') . '/restablecer/' . $token;
        $tenant->loadMissing(['settings', 'businessType']);

        return PlatformMail::trySend(
            $user->email,
            'Te damos la bienvenida a ' . $tenant->name,
            '<p>Hola ' . e($user->first_name) . ':</p><p>Ya está lista la cuenta de <strong>' . e($tenant->name) . '</strong> en ' . e(PlatformMail::productName()) . '. Entras con este correo y una contraseña que eliges tú.</p>'
                . '<p><a href="' . e($url) . '">Crear mi contraseña</a></p>'
                . ($card ? '<p>Después te pediremos autorizar tu tarjeta en Mercado Pago para el pago del plan. Ahí la escribes tú; nadie más la ve.</p>' : '')
                . '<p>El enlace vale ' . self::INVITE_DAYS . ' días. Si vence, pídenos uno nuevo.</p>',
            $tenant,
        );
    }

    public const CUSTOMER_INVITE_DAYS = 7;

    private static array $linkMemo = [];

    public static function portalLink(?Tenant $tenant): bool
    {
        if (!$tenant || !self::locksReady() || !PlatformMail::ready()) {
            return false;
        }

        return (bool) RuleCatalog::value($tenant, 'security.portal_link');
    }

    public static function portalLinkFor(?string $tenantId): bool
    {
        if (!$tenantId) {
            return false;
        }

        return self::$linkMemo[$tenantId] ??= self::portalLink(Tenant::with(['settings', 'businessType'])->find($tenantId));
    }

    public static function markEmailVerified(Customer $customer): void
    {
        if (self::locksReady()) {
            $customer->forceFill(['email_verified_at' => now(), 'verify_email_on_login' => false])->saveQuietly();
        }
    }

    public static function inviteCustomer(Customer $customer, Tenant $tenant): bool
    {
        if (!$customer->email || !self::portalLink($tenant)) {
            return false;
        }

        DB::table('account_tokens')->where('kind', 'invite')->where('account_type', 'customer')->where('account_id', $customer->id)->whereNull('used_at')->update(['used_at' => now()]);
        $token = Str::random(64);
        DB::table('account_tokens')->insert([
            'id'           => (string) Str::uuid(),
            'kind'         => 'invite',
            'account_type' => 'customer',
            'account_id'   => $customer->id,
            'token_hash'   => self::hash($token),
            'expires_at'   => now()->addDays(self::CUSTOMER_INVITE_DAYS),
            'sent_at'      => now(),
            'created_at'   => now(),
        ]);

        $url = rtrim((string) config('app.frontend_url'), '/') . '/restablecer/' . $token;
        $tenant->loadMissing(['settings', 'businessType']);
        $sent = PlatformMail::trySend(
            $customer->email,
            'Crea tu contraseña para el portal de ' . $tenant->name,
            '<p>Hola ' . e($customer->first_name) . ':</p><p><strong>' . e($tenant->name) . '</strong> te dio acceso a su portal. Ahí ves tus citas, reservas en línea y revisas tus paquetes.</p>'
                . '<p><a href="' . e($url) . '">Crear mi contraseña</a></p>'
                . '<p>Entrarás con este correo y la contraseña que elijas. El enlace vale ' . self::CUSTOMER_INVITE_DAYS . ' días y sirve una sola vez. Si no eres ' . e($customer->first_name) . ' o no esperabas este correo, ignóralo: nadie podrá entrar sin este enlace.</p>',
            $tenant,
        );

        if ($sent) {
            $customer->forceFill(['portal_invited_at' => now()])->saveQuietly();
        }

        return $sent;
    }

    public static function startEmailChange(Request $request, Customer $customer, string $email): array
    {
        $email = trim($email);
        $taken = Customer::where('tenant_id', $customer->tenant_id)->where('id', '!=', $customer->id)->whereRaw('lower(email) = ?', [mb_strtolower($email)])->exists();

        if ($taken) {
            throw ValidationException::withMessages(['email' => 'Ese correo ya lo usa otra cuenta en esta empresa. Si es tuyo, comunícate con la empresa.']);
        }

        DB::table('account_tokens')->where('kind', 'email_change')->where('account_type', 'customer')->where('account_id', $customer->id)->whereNull('used_at')->update(['used_at' => now()]);

        $id = (string) Str::uuid();
        $code = self::code();
        DB::table('account_tokens')->insert([
            'id'           => $id,
            'kind'         => 'email_change',
            'account_type' => 'customer',
            'account_id'   => $customer->id,
            'token_hash'   => self::hash($id . ':' . mb_strtolower($email) . ':' . $code),
            'expires_at'   => now()->addMinutes(self::CODE_MINUTES),
            'sent_at'      => now(),
            'ip'           => mb_substr((string) $request->ip(), 0, 45),
            'user_agent'   => mb_substr((string) $request->userAgent(), 0, 255),
            'created_at'   => now(),
        ]);

        $customer->forceFill(['pending_email' => $email])->saveQuietly();
        $tenant = self::tenantOf($customer);
        $same = mb_strtolower($email) === mb_strtolower((string) $customer->email);

        PlatformMail::send(
            $email,
            "{$code} es tu código para confirmar tu correo",
            '<p>Hola ' . e($customer->first_name) . ':</p><p>' . ($same ? 'Para confirmar que este correo es tuyo' . ($tenant ? ' en tu cuenta de <strong>' . e($tenant->name) . '</strong>' : '') : 'Para usar este correo en tu cuenta' . ($tenant ? ' de <strong>' . e($tenant->name) . '</strong>' : '')) . ', escribe este código en el portal:</p>'
                . '<h2>' . $code . '</h2>'
                . '<p>Vence en ' . self::CODE_MINUTES . ' minutos. Si no lo pediste, ignora este correo.</p>',
            $tenant,
        );

        return ['challenge' => $id, 'email_hint' => PlatformMail::mask($email), 'minutes' => self::CODE_MINUTES];
    }

    public static function confirmEmailChange(Request $request, Customer $customer, string $challenge, string $code): Customer
    {
        $row = Str::isUuid($challenge) ? DB::table('account_tokens')->where('id', $challenge)->where('kind', 'email_change')->where('account_type', 'customer')->where('account_id', $customer->id)->first() : null;
        $email = (string) $customer->pending_email;

        if (!$row || $row->used_at || Carbon::parse($row->expires_at)->isPast() || $email === '') {
            throw ValidationException::withMessages(['code' => 'El código venció. Pide uno nuevo.']);
        }

        if (!hash_equals($row->token_hash, self::hash($row->id . ':' . mb_strtolower($email) . ':' . preg_replace('/\D/', '', $code)))) {
            $attempts = (int) $row->attempts + 1;
            DB::table('account_tokens')->where('id', $row->id)->update(['attempts' => $attempts] + ($attempts >= self::CODE_ATTEMPTS ? ['used_at' => now()] : []));

            if ($attempts >= self::CODE_ATTEMPTS) {
                throw ValidationException::withMessages(['code' => 'Escribiste mal el código ' . self::CODE_ATTEMPTS . ' veces. Pide uno nuevo.']);
            }

            $left = self::CODE_ATTEMPTS - $attempts;
            throw ValidationException::withMessages(['code' => "Ese código no es correcto. Te quedan {$left} " . ($left === 1 ? 'intento' : 'intentos') . '.']);
        }

        $taken = Customer::where('tenant_id', $customer->tenant_id)->where('id', '!=', $customer->id)->whereRaw('lower(email) = ?', [mb_strtolower($email)])->exists();

        if ($taken) {
            throw ValidationException::withMessages(['code' => 'Ese correo ya lo usa otra cuenta en esta empresa.']);
        }

        $before = (string) $customer->email;
        DB::table('account_tokens')->where('id', $row->id)->update(['used_at' => now()]);
        $customer->forceFill(['email' => $email, 'pending_email' => null, 'email_verified_at' => now(), 'verify_email_on_login' => false])->saveQuietly();

        $changed = mb_strtolower($before) !== mb_strtolower($email);
        Audit::log($request, $changed ? 'customer.email_changed' : 'customer.email_verified', [
            'tenant'      => $customer->tenant_id,
            'entity_type' => 'customer',
            'entity_id'   => $customer->id,
            'before'      => $changed ? ['correo' => PlatformMail::mask($before)] : [],
            'after'       => ['correo' => PlatformMail::mask($email)],
        ]);

        if ($changed && $before !== '') {
            $tenant = self::tenantOf($customer);
            PlatformMail::trySend(
                $before,
                'Cambiaste el correo de tu cuenta',
                '<p>Hola ' . e($customer->first_name) . ':</p><p>El correo de tu cuenta' . ($tenant ? ' de <strong>' . e($tenant->name) . '</strong>' : '') . ' ahora es ' . e(PlatformMail::mask($email)) . '. Desde hoy entras con ese correo.</p><p>Si no fuiste tú, comunícate con la empresa cuanto antes.</p>',
                $tenant,
            );
        }

        return $customer->refresh();
    }

    public static function present(User|Customer $account): array
    {
        $tenantRequired = $account instanceof User && $account->tenant_id && $account->isTenantAdmin()
            && ($tenant = self::tenantOf($account)) && self::adminRule($tenant);

        return [
            'mfa_mode'      => self::ready() ? ($account->mfa_mode ?? null) : null,
            'mfa_active'    => self::ready() && $account instanceof User && $account->mfa_mode !== 'off' && ($account->mfa_mode === 'required' || $tenantRequired),
            'locked_until'  => self::lockedMinutes($account) ? Carbon::parse($account->locked_until)->toIso8601String() : null,
            'locked_minutes' => self::lockedMinutes($account),
            'trusted_devices' => self::trustedCount($account),
        ];
    }
}
