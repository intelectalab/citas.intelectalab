<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AccountSecurity;
use App\Support\Audit;
use App\Support\PlatformMail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PlatformUserController extends Controller
{
    public const ROLES = [
        'saas_admin'   => 'Administrador',
        'saas_support' => 'Soporte',
    ];

    private const MESSAGES = [
        'first_name.required' => 'Escribe el nombre.',
        'last_name.required'  => 'Escribe el apellido.',
        'email.required'      => 'Escribe el correo.',
        'email.email'         => 'Ese correo no es válido.',
        'email.unique'        => 'Otra cuenta de la plataforma ya usa ese correo.',
        'role.required'       => 'Elige si es administrador o soporte.',
        'role.in'             => 'Elige si es administrador o soporte.',
        'status.in'           => 'Elige si la cuenta está activa o desactivada.',
    ];

    public function index(Request $request)
    {
        $accounts = User::whereNull('tenant_id')->with('roles')->orderBy('first_name')->orderBy('last_name')->get()
            ->filter(fn (User $user) => $user->isPlatformUser())
            ->values();
        $invites = $this->latestInvites($accounts->pluck('id')->all());
        $users = $accounts->map(fn (User $user) => $this->present($user, $request->user(), $invites[$user->id] ?? null))->values();

        return response()->json([
            'users'       => $users,
            'invitations' => $this->invitations($accounts, $invites),
            'roles'      => collect(self::ROLES)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'mail_ready' => PlatformMail::ready() && AccountSecurity::ready(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $invite = $request->boolean('send_invite') && PlatformMail::ready() && AccountSecurity::ready();
        $password = Str::password(10, symbols: false);

        $user = DB::transaction(function () use ($data, $password) {
            $user = User::forceCreate([
                'id'            => (string) Str::uuid(),
                'tenant_id'     => null,
                'first_name'    => $data['first_name'],
                'last_name'     => $data['last_name'],
                'email'         => $data['email'],
                'password_hash' => Hash::make($password),
                'is_owner'      => false,
                'status'        => 'active',
            ] + (Schema::hasColumn('users', 'must_change_password') ? ['must_change_password' => true] : []));
            $this->assignRole($user, $data['role']);

            return $user;
        });

        $sent = $invite && AccountSecurity::invite($user, null, false);
        $this->audit($request, 'platform.user_created', $user, null, ['email' => $user->email, 'role' => $data['role']]);

        return response()->json([
            'user'               => $this->presentFresh($user, $request->user()),
            'temporary_password' => $sent ? null : $password,
            'message'            => $sent
                ? "Le enviamos a {$user->email} un enlace para crear su contraseña. Vale " . AccountSecurity::INVITE_DAYS . ' días.'
                : 'Cuenta creada. Dale esta contraseña temporal: la cambiará al entrar.',
        ], 201);
    }

    public function update(Request $request, string $user)
    {
        $target = $this->find($user);
        $me = $request->user();
        $data = $this->validated($request, $target);
        $status = $request->validate(['status' => ['nullable', Rule::in(['active', 'inactive'])]], self::MESSAGES)['status'] ?? $target->status;
        $before = ['email' => $target->email, 'role' => $this->roleOf($target), 'status' => $target->status];

        if ($target->id === $me->id && ($data['role'] !== $before['role'] || $status !== 'active')) {
            throw ValidationException::withMessages(['role' => 'No puedes quitarte el rol de administrador ni desactivar tu propia cuenta.']);
        }

        $leavesAdmin = $before['role'] === 'saas_admin' && $before['status'] === 'active' && ($data['role'] !== 'saas_admin' || $status !== 'active');

        if ($leavesAdmin && $this->activeAdmins()->where('id', '!=', $target->id)->isEmpty()) {
            throw ValidationException::withMessages(['role' => 'La plataforma necesita al menos un administrador activo.']);
        }

        DB::transaction(function () use ($target, $data, $status) {
            $target->forceFill(['first_name' => $data['first_name'], 'last_name' => $data['last_name'], 'email' => $data['email'], 'status' => $status])->saveQuietly();
            $this->assignRole($target, $data['role']);
        });

        if ($status !== 'active' && $before['status'] === 'active') {
            \App\Support\PlatformInbox\Share::release($target->id);
        }

        if ($status !== 'active' || $before['email'] !== $data['email']) {
            $target->tokens()->delete();

            if (AccountSecurity::ready()) {
                AccountSecurity::forgetDevices($target);
            }
        }

        $this->audit($request, 'platform.user_updated', $target, $before, ['email' => $target->email, 'role' => $data['role'], 'status' => $status]);

        return response()->json(['user' => $this->presentFresh($target, $me)]);
    }

    public function password(Request $request, string $user)
    {
        $target = $this->find($user);
        abort_if($target->id === $request->user()->id, 422, 'Para cambiar tu propia contraseña usa Mi cuenta.');
        $password = Str::password(10, symbols: false);

        $target->forceFill(['password_hash' => Hash::make($password)]
            + (Schema::hasColumn('users', 'must_change_password') ? ['must_change_password' => true] : [])
            + (AccountSecurity::ready() ? ['failed_logins' => 0, 'locked_until' => null] : []))->saveQuietly();
        $target->tokens()->delete();

        if (AccountSecurity::ready()) {
            AccountSecurity::forgetDevices($target);
        }

        $this->audit($request, 'platform.user_password', $target, null, ['email' => $target->email]);

        return response()->json(['email' => $target->email, 'temporary_password' => $password]);
    }

    public function invite(Request $request, string $user)
    {
        $target = $this->find($user);
        abort_unless(PlatformMail::ready() && AccountSecurity::ready(), 422, 'El correo de la plataforma no está funcionando: dale una contraseña temporal.');
        abort_unless(AccountSecurity::invite($target, null, false), 503, 'No se pudo enviar la invitación. Revisa el correo de la plataforma.');
        $this->audit($request, 'platform.user_invited', $target, null, ['email' => $target->email]);

        return response()->json(['message' => "Le enviamos la invitación a {$target->email}. El enlace vale " . AccountSecurity::INVITE_DAYS . ' días.']);
    }

    public function cancelInvite(Request $request, string $user)
    {
        $target = $this->find($user);
        $cancelled = DB::table('account_tokens')->where('kind', 'invite')->where('account_type', 'user')->where('account_id', $target->id)
            ->whereNull('used_at')->where('expires_at', '>', now())->update(['used_at' => now()]);
        abort_unless($cancelled > 0, 422, 'Esa invitación ya no está pendiente: venció, la aceptó o ya la anularon.');
        $this->audit($request, 'platform.invite_cancelled', $target, null, ['email' => $target->email]);

        return response()->json(['message' => "Anulamos la invitación de {$target->email}. El enlace que recibió ya no sirve."]);
    }

    private function latestInvites(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $rows = DB::table('account_tokens')->where('kind', 'invite')->where('account_type', 'user')->whereIn('account_id', $ids)
            ->orderByRaw('used_at IS NULL DESC')->orderByDesc('created_at')->orderByDesc('used_at')->get(['account_id', 'expires_at', 'used_at', 'sent_at', 'created_at'])
            ->unique('account_id');

        $events = DB::table('audit_events')->whereNull('tenant_id')->where('entity_type', 'user')->whereIn('entity_id', $ids)
            ->whereIn('action', ['platform.user_created', 'platform.user_invited', 'platform.invite_cancelled', 'auth.invite_accepted', 'auth.password_reset'])
            ->orderByDesc('created_at')->get(['entity_id', 'action', 'actor_user_id', 'actor_name', 'created_at'])
            ->groupBy('entity_id');

        $names = User::whereIn('id', $events->flatten(1)->pluck('actor_user_id')->filter()->unique()->all())->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn (User $u) => [$u->id => trim($u->first_name . ' ' . $u->last_name)]);

        $result = [];

        foreach ($rows as $row) {
            $sent = \Illuminate\Support\Carbon::parse($row->sent_at ?? $row->created_at);
            $log = collect($events[$row->account_id] ?? []);
            $after = fn (array $actions) => $log->first(fn ($e) => in_array($e->action, $actions, true) && \Illuminate\Support\Carbon::parse($e->created_at)->gte($sent->copy()->subMinute()));
            $sender = $log->first(fn ($e) => in_array($e->action, ['platform.user_invited', 'platform.user_created'], true) && \Illuminate\Support\Carbon::parse($e->created_at)->lte($sent->copy()->addMinute()));

            if ($row->used_at === null) {
                $state = \Illuminate\Support\Carbon::parse($row->expires_at)->isFuture() ? 'pending' : 'expired';
            } else {
                $state = $after(['auth.invite_accepted', 'auth.password_reset']) ? 'accepted' : 'cancelled';
            }

            $result[$row->account_id] = [
                'state'      => $state,
                'sent_at'    => $sent->toIso8601String(),
                'expires_at' => \Illuminate\Support\Carbon::parse($row->expires_at)->toIso8601String(),
                'closed_at'  => $row->used_at ? \Illuminate\Support\Carbon::parse($row->used_at)->toIso8601String() : null,
                'sent_by'    => $sender ? ($names[$sender->actor_user_id] ?? $sender->actor_name) : null,
            ];
        }

        return $result;
    }

    private function invitations($accounts, array $invites): array
    {
        $order = ['pending' => 0, 'expired' => 1, 'cancelled' => 2, 'accepted' => 3];

        return $accounts->filter(fn (User $u) => isset($invites[$u->id]))
            ->map(function (User $u) use ($invites) {
                $role = $this->roleOf($u);

                return ['user_id' => $u->id, 'name' => trim($u->first_name . ' ' . $u->last_name), 'email' => $u->email, 'role' => $role, 'role_label' => self::ROLES[$role], 'account_active' => $u->status === 'active'] + $invites[$u->id];
            })
            ->sortBy([fn ($a, $b) => $order[$a['state']] <=> $order[$b['state']], fn ($a, $b) => strcmp($b['sent_at'], $a['sent_at'])])
            ->values()->all();
    }

    private function validated(Request $request, ?User $target = null): array
    {
        $request->merge(['email' => is_string($request->email) ? Str::lower(trim($request->email)) : $request->email]);

        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name'  => ['required', 'string', 'max:100'],
            'email'      => ['required', 'email', 'max:190', Rule::unique('users', 'email')->whereNull('tenant_id')->ignore($target?->id)],
            'role'       => ['required', Rule::in(array_keys(self::ROLES))],
        ], self::MESSAGES);

        $data['first_name'] = trim($data['first_name']);
        $data['last_name'] = trim($data['last_name']);

        return $data;
    }

    private function find(string $id): User
    {
        abort_unless(Str::isUuid($id), 404);
        $user = User::whereNull('tenant_id')->find($id);
        abort_unless($user && $user->isPlatformUser(), 404, 'Esa cuenta no es de la plataforma.');

        return $user;
    }

    private function roleOf(User $user): string
    {
        return $user->isSaasSupport() ? 'saas_support' : 'saas_admin';
    }

    private function activeAdmins()
    {
        return User::whereNull('tenant_id')->where('status', 'active')->get()
            ->filter(fn (User $user) => $user->isSaasAdmin());
    }

    private function assignRole(User $user, string $role): void
    {
        $roles = DB::table('roles')->whereNull('tenant_id')->whereIn('slug', array_keys(self::ROLES))->pluck('id', 'slug');
        DB::table('user_roles')->where('user_id', $user->id)->whereIn('role_id', $roles->values()->all())->delete();

        if ($roles->has($role)) {
            DB::table('user_roles')->insert(['tenant_id' => null, 'user_id' => $user->id, 'role_id' => $roles[$role]]);
        }
    }

    private function presentFresh(User $user, ?User $me): array
    {
        return $this->present($user->fresh('roles'), $me, $this->latestInvites([$user->id])[$user->id] ?? null);
    }

    private function present(User $user, ?User $me, ?array $invite = null): array
    {
        $role = $this->roleOf($user);
        $waiting = $invite && in_array($invite['state'], ['pending', 'expired'], true) && $user->last_login_at === null;

        return [
            'id'                   => $user->id,
            'first_name'           => $user->first_name,
            'last_name'            => $user->last_name,
            'name'                 => trim($user->first_name . ' ' . $user->last_name),
            'email'                => $user->email,
            'role'                 => $role,
            'role_label'           => self::ROLES[$role],
            'status'               => $user->status === 'active' ? 'active' : 'inactive',
            'last_login_at'        => $user->last_login_at?->toIso8601String(),
            'must_change_password' => (bool) ($user->must_change_password ?? false),
            'locked'               => AccountSecurity::ready() && (bool) AccountSecurity::lockedMinutes($user),
            'is_me'                => $me !== null && $me->id === $user->id,
            'invite_state'         => $waiting ? $invite['state'] : null,
            'invite_expires_at'    => $waiting ? $invite['expires_at'] : null,
        ];
    }

    private function audit(Request $request, string $action, User $target, ?array $before, ?array $after): void
    {
        Audit::log($request, $action, [
            'entity_type'  => 'user',
            'entity_id'    => $target->id,
            'entity_label' => trim($target->first_name . ' ' . $target->last_name),
            'before'       => $before,
            'after'        => $after,
        ]);
    }
}
