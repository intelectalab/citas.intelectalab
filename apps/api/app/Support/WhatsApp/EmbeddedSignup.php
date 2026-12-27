<?php

namespace App\Support\WhatsApp;

use App\Models\Tenant;
use App\Models\User;
use App\Support\IntegrationLog;
use App\Support\MetaApp;
use App\Support\Rls;
use App\Support\WhatsApp;
use App\Support\WhatsAppTemplates;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EmbeddedSignup
{
    public const STATE_MINUTES = 30;

    public const PIN_MINUTES = 60;

    private const PAGES = 5;

    private const PIN_CODES = ['133005'];

    private const WAIT_CODES = ['133008', '133009', '133015', '133016'];

    public const TAKEN = 'Ese número de WhatsApp ya está conectado a otro negocio. Desconéctalo primero ahí o elige otro número.';

    public const ACCOUNT_TAKEN = 'Esa cuenta de WhatsApp Business ya está conectada a otro negocio. Elige o crea otra cuenta en la ventana de Meta.';

    public static function open(Tenant $tenant, User $user): array
    {
        $app = MetaApp::config();
        abort_unless(MetaApp::ready(), 422, 'La conexión con Meta todavía no está disponible. Escríbenos a soporte.');

        DB::table('whatsapp_signups')->where('tenant_id', $tenant->id)->where('expires_at', '<=', now())->whereNotNull('credentials')
            ->update(['credentials' => null, 'status' => 'failed', 'updated_at' => now()]);

        $state = Str::random(48);
        DB::table('whatsapp_signups')->insert([
            'id'         => (string) Str::uuid(),
            'tenant_id'  => $tenant->id,
            'user_id'    => $user->id,
            'state_hash' => hash('sha256', $state),
            'status'     => 'open',
            'expires_at' => now()->addMinutes(self::STATE_MINUTES),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            'app_id'        => $app['app_id'],
            'config_id'     => $app['config_id'],
            'state'         => $state,
            'graph_version' => (string) config('services.whatsapp.graph_version'),
            'version'       => (string) config('services.whatsapp.signup_version'),
            'coexistence'   => $app['coexistence'],
        ];
    }

    private static function claim(Tenant $tenant, User $user, string $state): object
    {
        $row = DB::table('whatsapp_signups')->where('tenant_id', $tenant->id)->where('user_id', $user->id)
            ->where('state_hash', hash('sha256', $state))->first();
        $claimed = $row ? DB::table('whatsapp_signups')->where('id', $row->id)->where('status', 'open')->where('expires_at', '>', now())
            ->update(['status' => 'used', 'used_at' => now(), 'updated_at' => now()]) : 0;

        if (!$claimed) {
            throw ValidationException::withMessages(['state' => 'Esta conexión venció o ya se usó. Vuelve a tocar «Conectar mi WhatsApp».']);
        }

        return $row;
    }

    public static function finish(Tenant $tenant, User $user, array $data): array
    {
        $signup = self::claim($tenant, $user, $data['state']);

        try {
            $token = self::exchange($data['code']);
            $number = self::number($token, $data['waba_id'], $data['phone_number_id'] ?? null);
            self::ensureFree($tenant, $data['waba_id'], $number['id']);

            $secret = ['token' => $token, 'verify_token' => Str::random(40)];
            $settings = [
                'connection'          => 'embedded',
                'phone_number_id'     => $number['id'],
                'business_account_id' => $data['waba_id'],
                'display_phone'       => $number['display_phone_number'] ?? null,
                'verified_name'       => $number['verified_name'] ?? null,
                'coexistence'         => !empty($number['is_on_biz_app']),
            ];
            DB::table('whatsapp_signups')->where('id', $signup->id)->update(['waba_id' => $data['waba_id'], 'phone_number_id' => $number['id'], 'updated_at' => now()]);

            if (!$settings['coexistence'] && strtoupper((string) ($number['status'] ?? '')) !== 'CONNECTED') {
                $pin = (string) random_int(100000, 999999);
                $registered = self::register($token, $number['id'], $pin);

                if ($registered === 'pin') {
                    DB::table('whatsapp_signups')->where('id', $signup->id)->update([
                        'status' => 'needs_pin', 'credentials' => Crypt::encryptString(json_encode($secret)), 'settings' => json_encode($settings),
                        'expires_at' => now()->addMinutes(self::PIN_MINUTES), 'updated_at' => now(),
                    ]);

                    return ['needs_pin' => true];
                }

                $secret['pin'] = $pin;
            }

            self::complete($tenant, $signup->id, $settings, $secret);
        } catch (\Throwable $e) {
            self::fail($tenant, $signup->id, $e);
        }

        return ['needs_pin' => false];
    }

    public static function pending(string $tenantId): ?object
    {
        return DB::table('whatsapp_signups')->where('tenant_id', $tenantId)->where('status', 'needs_pin')->where('expires_at', '>', now())
            ->whereNotNull('credentials')->orderByDesc('created_at')->first();
    }

    public static function withPin(Tenant $tenant, string $pin): void
    {
        $signup = self::pending($tenant->id);

        if (!$signup) {
            throw ValidationException::withMessages(['pin' => 'Pasó mucho tiempo desde que empezaste. Vuelve a tocar «Conectar mi WhatsApp».']);
        }

        $secret = json_decode(Crypt::decryptString($signup->credentials), true) ?: [];
        $settings = json_decode($signup->settings, true) ?: [];
        self::ensureFree($tenant, $settings['business_account_id'], $settings['phone_number_id']);

        if (self::register($secret['token'], $settings['phone_number_id'], $pin) === 'pin') {
            throw ValidationException::withMessages(['pin' => 'Ese PIN no es el de tu número. Revísalo en WhatsApp → Ajustes → Cuenta → Verificación en dos pasos.']);
        }

        try {
            self::complete($tenant, $signup->id, $settings, $secret + ['pin' => $pin]);
        } catch (\Throwable $e) {
            self::fail($tenant, $signup->id, $e);
        }
    }

    private static function fail(Tenant $tenant, string $signupId, \Throwable $e): never
    {
        DB::table('whatsapp_signups')->where('id', $signupId)->update(['status' => 'failed', 'credentials' => null, 'updated_at' => now()]);

        if ($e instanceof UniqueConstraintViolationException) {
            abort(409, self::TAKEN);
        }

        $known = $e instanceof ValidationException || $e instanceof \Symfony\Component\HttpKernel\Exception\HttpException;
        IntegrationLog::write($tenant->id, 'whatsapp', 'cloud', 'connect', false, $known ? $e->getMessage() : 'No se pudo terminar la conexión con Meta.');

        if ($known) {
            throw $e;
        }

        report(new \RuntimeException('Conexión de WhatsApp: falló un paso (' . class_basename($e) . ' en ' . basename($e->getFile()) . ':' . $e->getLine() . ').'));

        throw ValidationException::withMessages(['code' => 'No se pudo terminar la conexión. Vuelve a tocar «Conectar mi WhatsApp».']);
    }

    private static function call(string $token, string $method, string $path, array $data = []): Response
    {
        try {
            $http = Http::withToken($token)->acceptJson()->connectTimeout(5)->timeout(20);
            $url = CloudApiProvider::base() . '/' . $path;

            return $method === 'GET' ? $http->get($url, $data) : ($method === 'DELETE' ? $http->delete($url) : $http->post($url, $data));
        } catch (\Throwable) {
            throw ValidationException::withMessages(['code' => 'Meta no respondió. Espera unos minutos y vuelve a tocar «Conectar mi WhatsApp».']);
        }
    }

    private static function exchange(string $code): string
    {
        $app = MetaApp::config();

        try {
            $response = Http::acceptJson()->connectTimeout(5)->timeout(20)->get(CloudApiProvider::base() . '/oauth/access_token', [
                'client_id' => $app['app_id'], 'client_secret' => $app['app_secret'], 'code' => $code,
            ]);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['code' => 'Meta no respondió. Espera unos minutos y vuelve a tocar «Conectar mi WhatsApp».']);
        }

        $token = $response->successful() ? $response->json('access_token') : null;

        if (!is_string($token) || $token === '') {
            throw ValidationException::withMessages(['code' => 'Meta no aceptó el permiso: puede haber vencido. Vuelve a tocar «Conectar mi WhatsApp».']);
        }

        return $token;
    }

    private static function number(string $token, string $wabaId, ?string $phoneId): array
    {
        $numbers = [];
        $after = null;

        for ($page = 0; $page < self::PAGES; $page++) {
            $response = self::call($token, 'GET', "{$wabaId}/phone_numbers", array_filter([
                'fields' => 'id,display_phone_number,verified_name,status,is_on_biz_app,platform_type', 'limit' => 100, 'after' => $after,
            ]));

            if ($response->failed()) {
                throw ValidationException::withMessages(['waba_id' => 'Meta no confirma que esa cuenta de WhatsApp sea la que autorizaste. Vuelve a conectar y elige tu cuenta.']);
            }

            $numbers = array_merge($numbers, (array) $response->json('data'));
            $after = $response->json('paging.next') ? $response->json('paging.cursors.after') : null;

            if (!$after) {
                break;
            }
        }

        $numbers = collect($numbers)->filter(fn ($n) => !empty($n['id']));

        if ($phoneId) {
            $found = $numbers->first(fn ($n) => (string) $n['id'] === $phoneId);

            if (!$found) {
                throw ValidationException::withMessages(['phone_number_id' => 'Meta no confirma que ese número sea de la cuenta que autorizaste. Vuelve a conectar y elige tu número.']);
            }

            return ['id' => (string) $found['id']] + $found;
        }

        $app = $numbers->filter(fn ($n) => !empty($n['is_on_biz_app']));
        $only = $app->count() === 1 ? $app->first() : ($numbers->count() === 1 ? $numbers->first() : null);

        if (!$only) {
            throw ValidationException::withMessages(['phone_number_id' => 'No se pudo saber qué número elegiste. Vuelve a conectar y marca un solo número.']);
        }

        return ['id' => (string) $only['id']] + $only;
    }

    public static function takenElsewhere(string $tenantId, string $field, string $value, bool $embeddedOnly = false): bool
    {
        return $value !== '' && Rls::bypass(fn () => DB::table('tenant_integrations')->where('kind', 'whatsapp')->where('tenant_id', '!=', $tenantId)
            ->where("settings->{$field}", $value)
            ->when($embeddedOnly, fn ($q) => $q->where('settings->connection', 'embedded'))->exists());
    }

    private static function ensureFree(Tenant $tenant, string $wabaId, string $phoneId): void
    {
        abort_if(self::takenElsewhere($tenant->id, 'phone_number_id', $phoneId), 409, self::TAKEN);
        abort_if(self::takenElsewhere($tenant->id, 'business_account_id', $wabaId, true), 409, self::ACCOUNT_TAKEN);
    }

    private static function register(string $token, string $phoneId, string $pin): string
    {
        $response = self::call($token, 'POST', "{$phoneId}/register", ['messaging_product' => 'whatsapp', 'pin' => $pin]);

        if ($response->successful()) {
            return 'ok';
        }

        $code = (string) $response->json('error.code');

        if (in_array($code, self::PIN_CODES, true)) {
            return 'pin';
        }

        throw ValidationException::withMessages(['phone_number_id' => in_array($code, self::WAIT_CODES, true)
            ? 'Meta pide esperar porque hubo varios intentos con este número. Prueba más tarde; puede tardar hasta 72 horas.'
            : 'Meta no pudo registrar el número' . ($code !== '' ? " (código {$code})" : '') . '. Revisa en la ventana de Meta que esté verificado y vuelve a conectar.']);
    }

    private static function complete(Tenant $tenant, string $signupId, array $settings, array $secret): void
    {
        DB::table('whatsapp_signups')->where('id', $signupId)->update(['credentials' => Crypt::encryptString(json_encode($secret)), 'expires_at' => now()->addMinutes(self::PIN_MINUTES), 'updated_at' => now()]);

        $subscribed = self::call($secret['token'], 'POST', $settings['business_account_id'] . '/subscribed_apps', [
            'override_callback_uri' => self::callback($tenant->id), 'verify_token' => $secret['verify_token'],
        ]);

        if ($subscribed->failed()) {
            $code = (string) $subscribed->json('error.code');
            throw ValidationException::withMessages(['waba_id' => 'Meta no dejó recibir los mensajes de esta cuenta' . ($code !== '' ? " (código {$code})" : '') . '. Vuelve a conectar en unos minutos.']);
        }

        $old = WhatsApp::config($tenant->id);
        $sameAccount = $old && ($old['business_account_id'] ?? null) === $settings['business_account_id'];
        $values = [
            'provider'    => 'cloud',
            'mode'        => 'production',
            'status'      => 'active',
            'settings'    => json_encode($settings + [
                'templates'     => (object) ($sameAccount ? ($old['templates'] ?? []) : []),
                'account_state' => 'active',
                'payment_state' => 'unknown',
                'connected_at'  => now()->toIso8601String(),
                'test_ok'       => true,
                'tested_at'     => now()->toIso8601String(),
                'test_message'  => 'Conectado con la ventana de Meta.',
            ]),
            'credentials' => Crypt::encryptString(json_encode($secret)),
            'updated_at'  => now(),
        ];

        DB::transaction(function () use ($tenant, $signupId, $values) {
            $current = WhatsApp::integration($tenant->id);

            $current
                ? DB::table('tenant_integrations')->where('id', $current->id)->update($values)
                : DB::table('tenant_integrations')->insert($values + ['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'kind' => 'whatsapp', 'created_at' => now()]);

            DB::table('whatsapp_signups')->where('id', $signupId)->update(['status' => 'done', 'credentials' => null, 'completed_at' => now(), 'updated_at' => now()]);
        });

        IntegrationLog::write($tenant->id, 'whatsapp', 'cloud', 'connect', true, 'WhatsApp quedó conectado con la ventana de Meta.');

        if (!empty($settings['coexistence'])) {
            self::syncPhoneApp($tenant, $secret['token'], $settings['phone_number_id']);
        }

        try {
            WhatsAppTemplates::sync($tenant);
        } catch (\Throwable) {
            IntegrationLog::write($tenant->id, 'whatsapp', 'cloud', 'templates', false, 'No se pudieron leer las plantillas al conectar. Tráelas con el botón de la pantalla.');
        }
    }

    private static function syncPhoneApp(Tenant $tenant, string $token, string $phoneId): void
    {
        foreach (['smb_app_state_sync', 'history'] as $type) {
            try {
                $ok = self::call($token, 'POST', "{$phoneId}/smb_app_data", ['messaging_product' => 'whatsapp', 'sync_type' => $type])->successful();
            } catch (\Throwable) {
                $ok = false;
            }

            if (!$ok) {
                IntegrationLog::write($tenant->id, 'whatsapp', 'cloud', 'connect', false, 'Meta no pudo sincronizar la app WhatsApp Business de tu celular. Si en 24 horas deja de funcionar, vuelve a conectar.');
            }
        }
    }

    public static function callback(string $tenantId): string
    {
        return rtrim((string) config('app.url'), '/') . '/api/webhooks/whatsapp/' . $tenantId;
    }

    public static function verifies(string $tenantId, string $token): bool
    {
        if ($token === '') {
            return false;
        }

        foreach (DB::table('whatsapp_signups')->where('tenant_id', $tenantId)->whereIn('status', ['used', 'needs_pin'])->where('expires_at', '>', now())->whereNotNull('credentials')->pluck('credentials') as $credentials) {
            try {
                $expected = (string) (json_decode(Crypt::decryptString($credentials), true)['verify_token'] ?? '');
            } catch (\Throwable) {
                continue;
            }

            if ($expected !== '' && hash_equals($expected, $token)) {
                return true;
            }
        }

        return false;
    }

    public static function unsubscribe(array $config): void
    {
        if (($config['connection'] ?? null) !== 'embedded' || empty($config['token']) || empty($config['business_account_id'])) {
            return;
        }

        try {
            self::call($config['token'], 'DELETE', $config['business_account_id'] . '/subscribed_apps');
        } catch (\Throwable) {
            IntegrationLog::write($config['tenant_id'], 'whatsapp', 'cloud', 'connect', false, 'Se desconectó aquí, pero Meta no respondió. Puedes quitar el permiso también desde Meta.');
        }
    }

    public static function usedThisWeek(): int
    {
        return Rls::bypass(fn () => DB::table('whatsapp_signups')->where('status', 'done')->where('completed_at', '>', now()->subDays(MetaApp::WEEK_DAYS))->distinct()->count('waba_id'));
    }
}
