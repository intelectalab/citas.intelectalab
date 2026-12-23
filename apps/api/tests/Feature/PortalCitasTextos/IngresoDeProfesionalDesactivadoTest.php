<?php

require_once __DIR__ . '/../SeguridadIngreso/Ayudantes.php';

use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company();
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->cuenta = User::findOrFail($this->ana->user_id);
    $estado = fn (string $slug) => DB::table('statuses')->where('slug', $slug)->whereIn('module_id', DB::table('status_modules')->where('name', 'professionals')->select('id'))->value('id');
    $this->inactivo = $estado('inactive');
    $this->activo = $estado('active');
    $this->entrar = fn (User $user) => $this->postJson('/api/login', ['email' => $user->email, 'password' => 'clave-de-prueba-123']);
});

it('al desactivar a un profesional se cierran sus sesiones y ya no entra', function () {
    $this->cuenta->createToken('auth_token');

    $this->as($this->co->owner)->putJson("/api/professionals/{$this->ana->id}", ['status_id' => $this->inactivo])
        ->assertOk()
        ->assertJsonPath('notice', 'Se desactivó. Ya no puede entrar al sistema.');

    expect($this->cuenta->tokens()->count())->toBe(0)
        ->and($this->cuenta->fresh()->status)->toBe('active');

    ($this->entrar)($this->cuenta)->assertStatus(403)->assertJsonPath('code', 'ACCOUNT_DISABLED');
});

it('quien ya estaba desactivado tampoco entra ni usa una sesión abierta', function () {
    $this->as($this->cuenta)->getJson('/api/appointments')->assertOk();
    DB::table('professionals')->where('id', $this->ana->id)->update(['status_id' => $this->inactivo]);

    $this->as($this->cuenta)->getJson('/api/appointments')->assertStatus(401);
    ($this->entrar)($this->cuenta)->assertStatus(403);
});

it('no recibe un enlace para cambiar su contraseña', function () {
    segCorreoListo();
    $enlaces = fn () => DB::table('account_tokens')->where('kind', 'reset')->where('account_id', $this->cuenta->id)->count();
    DB::table('professionals')->where('id', $this->ana->id)->update(['status_id' => $this->inactivo]);
    $this->postJson('/api/password/forgot', ['email' => $this->cuenta->email])->assertOk();
    expect($enlaces())->toBe(0);

    DB::table('professionals')->where('id', $this->ana->id)->update(['status_id' => $this->activo]);
    $this->postJson('/api/password/forgot', ['email' => $this->cuenta->email])->assertOk();
    expect($enlaces())->toBe(1);
});

it('al volver a activarlo entra con su misma contraseña', function () {
    DB::table('professionals')->where('id', $this->ana->id)->update(['status_id' => $this->inactivo]);
    $this->as($this->co->owner)->putJson("/api/professionals/{$this->ana->id}", ['status_id' => $this->activo])->assertOk();

    ($this->entrar)($this->cuenta)->assertOk()->assertJsonStructure(['access_token']);
});

it('la dueña que también atiende no se queda fuera', function () {
    DB::table('professionals')->where('id', $this->ana->id)->update(['user_id' => $this->co->owner->id]);
    $aviso = $this->as($this->co->owner)->putJson("/api/professionals/{$this->ana->id}", ['status_id' => $this->inactivo])->assertOk()->json('notice');

    expect($aviso)->toBeNull();
    $this->as($this->co->owner)->getJson('/api/appointments')->assertOk();
    ($this->entrar)($this->co->owner)->assertOk();
});

it('Usuarios muestra que no puede entrar', function () {
    $fila = fn () => collect($this->as($this->co->owner)->getJson('/api/access/users')->assertOk()->json('users'))->firstWhere('id', $this->cuenta->id);
    expect($fila()['professional_inactive'])->toBeFalse();

    DB::table('professionals')->where('id', $this->ana->id)->update(['status_id' => $this->inactivo]);
    expect($fila()['professional_inactive'])->toBeTrue();
    $this->getJson("/api/access/users/{$this->cuenta->id}")->assertOk()->assertJsonPath('user.professional_inactive', true);
});

it('al eliminar a un profesional su cuenta queda desactivada y ya no entra', function () {
    $this->cuenta->createToken('auth_token');

    $this->as($this->co->owner)->deleteJson("/api/professionals/{$this->ana->id}")
        ->assertOk()
        ->assertJsonPath('message', 'Se eliminó correctamente. Su cuenta quedó desactivada: ya no puede entrar al sistema.');

    expect($this->cuenta->tokens()->count())->toBe(0)
        ->and($this->cuenta->fresh()->status)->toBe('inactive')
        ->and(DB::table('audit_events')->where('action', 'user.deactivated')->where('entity_id', $this->cuenta->id)->exists())->toBeTrue();

    ($this->entrar)($this->cuenta)->assertStatus(403)->assertJsonPath('code', 'ACCOUNT_DISABLED');
});

it('si no se puede eliminar porque tiene historia, su cuenta sigue igual', function () {
    $clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    $this->book($this->co, $clienta, $this->servicePriced($this->co->tenant, 80, 'Manicure'), $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated();

    $this->as($this->co->owner)->deleteJson("/api/professionals/{$this->ana->id}")->assertStatus(409);
    ($this->entrar)($this->cuenta)->assertOk();
});

it('al eliminar el registro de la dueña que atiende, ella sigue entrando', function () {
    DB::table('professionals')->where('id', $this->ana->id)->update(['user_id' => $this->co->owner->id]);

    $this->as($this->co->owner)->deleteJson("/api/professionals/{$this->ana->id}")->assertOk()->assertJsonPath('message', 'Se eliminó correctamente.');
    expect($this->co->owner->fresh()->status)->toBe('active');
    ($this->entrar)($this->co->owner)->assertOk();
});
