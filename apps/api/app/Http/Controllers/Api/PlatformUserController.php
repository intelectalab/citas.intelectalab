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
        $users = User::whereNull('tenant_id')->with('roles')->orderBy('first_name')->orderBy('last_name')->get()
            ->filter(fn (User $user) => $user->isPlatformUser())
            ->map(fn (User $user) => $this->present($user, $request->user()))
            ->values();

        return response()->json([
            'users'      => $users,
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
            'user'               => $this->present($user->fresh('roles'), $request->user()),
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

        if ($status !== 'active' || $before['email'] !== $data['email']) {
            $target->tokens()->delete();

            if (AccountSecurity::ready()) {
                AccountSecurity::forgetDevices($target);
            }
        }

        $this->audit($request, 'platform.user_updated', $target, $before, ['email' => $target->email, 'role' => $data['role'], 'status' => $status]);

        return response()->json(['user' => $this->present($target->fresh('roles'), $me)]);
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

    private function present(User $user, ?User $me): array
    {
        $role = $this->roleOf($user);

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
