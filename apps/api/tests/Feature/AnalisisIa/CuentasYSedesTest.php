<?php

use App\Support\Access;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->rol = fn (string $slug) => DB::table('roles')->where('tenant_id', $this->co->tenant->id)->where('slug', $slug)->value('id');
    $this->conPermisos = function ($usuario, array $permisos) {
        foreach ($permisos as $permiso) {
            DB::table('user_permissions')->insert(['user_id' => $usuario->id, 'permission_id' => Access::permissionIds()[$permiso], 'tenant_id' => $this->co->tenant->id, 'granted' => true, 'created_by' => $this->co->owner->id, 'created_at' => now()]);
        }

        return $usuario;
    };
    $this->delegado = ($this->conPermisos)($this->staff($this->co, 'marketing', null, 'Dora Delegada'), ['users.view', 'users.edit', 'professionals.view', 'professionals.edit']);
    $this->ficha = fn ($usuario, array $cambios = []) => $cambios + [
        'first_name' => $usuario->first_name, 'last_name' => $usuario->last_name, 'email' => $usuario->email,
        'role_id' => Access::roleOf($usuario)->id, 'branch_id' => $usuario->branch_id,
    ];
});

it('quien no es administrador no cambia el correo del dueño ni de otro administrador', function () {
    $admin = $this->staff($this->co, 'owner', null, 'Alma Admin');
    $dueno = $this->co->owner;

    foreach ([$admin, $dueno] as $persona) {
        $antes = $persona->email;
        $estado = $this->as($this->delegado)->putJson("/api/access/users/{$persona->id}", ($this->ficha)($persona, ['email' => 'robo.' . Str::lower(Str::random(5)) . '@otro.test']))->status();
        expect($estado)->toBeIn([403, 422])->and($persona->fresh()->email)->toBe($antes);
    }
});

it('ni otro administrador cambia el correo del dueño, pero el dueño sí y los demás se editan igual', function () {
    $admin = $this->staff($this->co, 'owner', null, 'Alma Admin');
    $recepcion = $this->staff($this->co, 'reception');
    $dueno = $this->co->owner;

    $this->as($admin)->putJson("/api/access/users/{$dueno->id}", ($this->ficha)($dueno, ['email' => 'otro@correo.test']))->assertStatus(422);
    $this->as($dueno)->putJson("/api/access/users/{$dueno->id}", ($this->ficha)($dueno, ['email' => 'nuevo@correo.test']))->assertOk();
    $this->as($this->delegado)->putJson("/api/access/users/{$recepcion->id}", ($this->ficha)($recepcion, ['email' => 'recepcion.nueva@correo.test']))->assertOk();

    expect($dueno->fresh()->email)->toBe('nuevo@correo.test')->and($recepcion->fresh()->email)->toBe('recepcion.nueva@correo.test');
});

it('quien no es administrador no mueve de sede a un administrador ni le da otras sedes', function () {
    $sede = $this->branch($this->co, 'Sede Norte');
    $admin = $this->staff($this->co, 'owner', null, 'Alma Admin');
    $recepcion = $this->staff($this->co, 'reception');

    $this->as($this->delegado)->postJson('/api/access/users/move-branch', ['user_ids' => [$recepcion->id, $admin->id], 'branch_id' => $sede->id])->assertForbidden();
    $this->as($this->delegado)->putJson("/api/access/users/{$admin->id}/branches", ['extra_branch_ids' => [$sede->id]])->assertForbidden();
    expect($recepcion->fresh()->branch_id)->toBe($this->co->branch->id);

    $this->as($this->delegado)->postJson('/api/access/users/move-branch', ['user_ids' => [$recepcion->id], 'branch_id' => $sede->id])->assertOk();
});

it('desde Profesionales tampoco se cambia el correo de un administrador que atiende', function () {
    $pro = $this->professional($this->co, 'Alma Doctora');
    DB::table('user_roles')->where('user_id', $pro->user->id)->update(['role_id' => ($this->rol)('owner')]);
    $antes = $pro->user->email;

    $this->as($this->delegado)->putJson("/api/professionals/{$pro->id}", ['display_name' => 'Alma Doctora', 'email' => 'robo@otro.test'])->assertForbidden();
    expect(DB::table('users')->where('id', $pro->user->id)->value('email'))->toBe($antes);

    $this->as($this->delegado)->putJson("/api/professionals/{$pro->id}", ['display_name' => 'Dra. Alma', 'email' => $antes])->assertOk();
});

it('los estados solo los cambia quien puede cambiar la configuración', function () {
    $caja = $this->staff($this->co, 'cashier');
    $modulo = DB::table('status_modules')->value('id');

    $this->as($caja)->getJson('/api/statuses')->assertOk();
    $this->as($caja)->postJson('/api/statuses', ['module_id' => $modulo, 'name' => 'Mío', 'slug' => 'mio'])->assertForbidden();
});

it('quien trabaja en una sede no edita otra ni toca sus mensajes', function () {
    $otra = $this->branch($this->co, 'Sede Norte');
    $gerente = ($this->conPermisos)($this->staff($this->co, 'manager'), ['branches.edit']);
    $mensaje = (string) Str::uuid();
    DB::table('messages')->insert(['id' => $mensaje, 'tenant_id' => $this->co->tenant->id, 'branch_id' => $otra->id, 'channel' => 'email', 'kind' => 'manual', 'to_address' => 'x@y.test', 'subject' => 'Hola', 'body' => 'Hola', 'status' => 'scheduled', 'scheduled_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);

    $this->as($gerente)->postJson("/api/branches/{$otra->id}/status", ['status' => 'inactive'])->assertForbidden();
    $this->as($gerente)->postJson("/api/messages/{$mensaje}/cancel")->assertForbidden();
    expect(DB::table('messages')->where('id', $mensaje)->value('status'))->toBe('scheduled');

    $this->as($this->co->owner)->postJson("/api/messages/{$mensaje}/cancel")->assertOk();
});
