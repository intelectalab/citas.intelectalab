<?php

require_once __DIR__ . '/../SeguridadIngreso/Ayudantes.php';

use App\Support\Audit;
use App\Support\AuditPrivacy;
use App\Support\PasswordRule;
use App\Support\SignupGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

function decRegistro($test, array $extra = [])
{
    TestCase::forgetCaches();

    return $test->withServerVariables(['REMOTE_ADDR' => '10.9.' . random_int(1, 250) . '.' . random_int(1, 250)])->postJson('/api/register-tenant', $extra + [
        'ruc' => '20123456786', 'company_name' => 'Spa Decisión ' . Str::upper(Str::random(4)), 'department' => 'Lima',
        'first_name' => 'Lucía', 'last_name' => 'Flores', 'email' => 'lucia.' . Str::lower(Str::random(6)) . '@correo.test',
        'password' => 'Clave-segura-123', 'plan_id' => TestCase::PLAN_PROFESIONAL, 'accept_terms' => true,
        'form_token' => SignupGuard::token(now()->subMinute()),
    ]);
}

beforeEach(function () {
    config([
        'services.turnstile.site_key' => null,
        'services.turnstile.secret_key' => null,
        'services.signup.min_seconds' => 4,
        'services.signup.per_minute_ip' => 50,
        'services.signup.per_hour_ip' => 50,
        'services.signup.per_hour_email' => 50,
    ]);
});

describe('Contraseña segura en todas las entradas', function () {
    it('la regla pide 8 caracteres, mayúscula, minúscula y número', function () {
        expect(PasswordRule::valid('Clave-123'))->toBeTrue()
            ->and(PasswordRule::valid('clave-123'))->toBeFalse()
            ->and(PasswordRule::valid('CLAVE-123'))->toBeFalse()
            ->and(PasswordRule::valid('Clave-abc'))->toBeFalse()
            ->and(PasswordRule::valid('Cl-1'))->toBeFalse();
    });

    it('el registro de empresa rechaza una contraseña sin mayúscula con el mismo mensaje', function () {
        decRegistro($this, ['password' => 'clave-segura-123'])
            ->assertStatus(422)->assertJsonPath('errors.password.0', PasswordRule::MISSING);

        decRegistro($this)->assertCreated();
    });

    it('restablecer la contraseña con el enlace exige una contraseña segura', function () {
        segCorreoListo();
        $co = $this->company();
        $this->postJson('/api/password/forgot', ['email' => $co->owner->email])->assertOk();
        $enlace = segEnlace();

        $this->postJson('/api/password/reset', ['token' => $enlace, 'password' => 'solominusculas1', 'password_confirmation' => 'solominusculas1'])
            ->assertStatus(422)->assertJsonPath('errors.password.0', PasswordRule::MISSING);

        $this->postJson('/api/password/reset', ['token' => $enlace, 'password' => 'Nueva-clave-1', 'password_confirmation' => 'Nueva-clave-1'])->assertOk();
    });

    it('aceptar una invitación también exige una contraseña segura', function () {
        segCorreoListo();
        $co = $this->company();
        $persona = $this->staff($co, 'reception');
        \App\Support\AccountSecurity::invite($persona, $co->tenant, false);
        $enlace = segEnlace();

        $this->postJson('/api/password/reset', ['token' => $enlace, 'password' => 'SOLOMAYUS123', 'password_confirmation' => 'SOLOMAYUS123'])
            ->assertStatus(422)->assertJsonValidationErrors('password');

        $this->postJson('/api/password/reset', ['token' => $enlace, 'password' => 'Mi-clave-9', 'password_confirmation' => 'Mi-clave-9'])->assertOk();
    });

    it('el cambio obligatorio de la contraseña temporal exige una contraseña segura', function () {
        $co = $this->company();
        $recepcion = $this->staff($co, 'reception');
        $temporal = $this->as($co->owner)->postJson("/api/access/users/{$recepcion->id}/password")->assertOk()->json('temporary_password');
        $token = segEntrar($recepcion->email, $temporal)->json('access_token');

        segCon($token, 'PUT', '/api/account/password', ['current_password' => $temporal, 'password' => 'sinmayuscula1', 'password_confirmation' => 'sinmayuscula1'])
            ->assertStatus(422)->assertJsonPath('errors.password.0', PasswordRule::MISSING);

        segCon($token, 'PUT', '/api/account/password', ['current_password' => $temporal, 'password' => 'Propia-clave-7', 'password_confirmation' => 'Propia-clave-7'])->assertOk();
    });

    it('el registro y el cambio de contraseña del portal de clientes también la exigen', function () {
        $co = $this->company();
        $codigo = $co->tenant->code;

        $this->postJson('/api/register-customer', ['tenant_code' => $codigo, 'first_name' => 'Ana', 'last_name' => 'Ríos', 'email' => 'ana.' . Str::lower(Str::random(5)) . '@cliente.test', 'password' => 'clavedebil1', 'accept_privacy' => true])
            ->assertStatus(422)->assertJsonPath('errors.password.0', PasswordRule::MISSING);

        $clienta = $this->customer($co->tenant);
        $this->as($clienta)->putJson('/api/portal/password', ['current_password' => 'clave-de-prueba-123', 'password' => 'otraclave12', 'password_confirmation' => 'otraclave12'])
            ->assertStatus(422)->assertJsonPath('errors.password.0', PasswordRule::MISSING);
        $this->as($clienta)->putJson('/api/portal/password', ['current_password' => 'clave-de-prueba-123', 'password' => 'Otra-clave-12', 'password_confirmation' => 'Otra-clave-12'])->assertOk();
    });
});

describe('Aceptar términos al registrar la empresa', function () {
    it('sin aceptar los términos no se crea la empresa', function () {
        decRegistro($this, ['accept_terms' => null])
            ->assertStatus(422)->assertJsonPath('errors.accept_terms.0', 'Para crear tu cuenta acepta los términos y la política de privacidad.');

        $datos = ['email' => 'sin.terminos.' . Str::lower(Str::random(5)) . '@correo.test'];
        TestCase::forgetCaches();
        $sinCampo = $this->postJson('/api/register-tenant', [
            'ruc' => '20123456786', 'company_name' => 'Spa Sin Términos', 'department' => 'Lima', 'first_name' => 'Ana', 'last_name' => 'Paz',
            'password' => 'Clave-segura-123', 'plan_id' => TestCase::PLAN_PROFESIONAL, 'form_token' => SignupGuard::token(now()->subMinute()),
        ] + $datos);

        $sinCampo->assertStatus(422)->assertJsonValidationErrors('accept_terms');
        expect(DB::table('users')->where('email', $datos['email'])->exists())->toBeFalse();
    });

    it('marcar que no acepta tampoco sirve', function () {
        decRegistro($this, ['accept_terms' => false])->assertStatus(422)->assertJsonValidationErrors('accept_terms');
    });
});

describe('La auditoría no guarda datos personales de clientes', function () {
    it('al crear y cambiar un cliente solo queda que el dato se registró o cambió', function () {
        $co = $this->company();
        $id = $this->as($co->owner)->postJson('/api/customers', [
            'first_name' => 'Rosa', 'last_name' => 'Quispe', 'document_number' => '45678912',
            'email' => 'rosa.quispe@correo.test', 'phone' => '987654321', 'address' => 'Av. Los Olivos 123',
        ])->assertCreated()->json('customer.id');

        $this->as($co->owner)->putJson("/api/customers/{$id}", ['email' => 'rosa.nueva@correo.test', 'phone' => '912345678', 'address' => 'Jr. Lima 456'])->assertOk();

        $filas = DB::table('audit_events')->where('entity_id', $id)->get();
        $texto = $filas->map(fn ($fila) => $fila->before_data . ' ' . $fila->after_data)->implode(' ');

        expect($filas)->not->toBeEmpty()
            ->and($texto)->not->toContain('rosa.quispe@correo.test')
            ->and($texto)->not->toContain('rosa.nueva@correo.test')
            ->and($texto)->not->toContain('987654321')
            ->and($texto)->not->toContain('912345678')
            ->and($texto)->not->toContain('45678912')
            ->and($texto)->not->toContain('Olivos')
            ->and($texto)->not->toContain('Jr. Lima');

        $cambio = json_decode($filas->firstWhere('action', 'customer.updated')->after_data, true);
        expect($cambio['email'])->toBe(AuditPrivacy::CHANGED)
            ->and($cambio['phone'])->toBe(AuditPrivacy::CHANGED);

        $eventos = $this->as($co->owner)->getJson('/api/audit')->assertOk()->json('events');
        $actualizado = collect($eventos)->firstWhere('action', 'customer.updated');
        $correo = collect($actualizado['changes'])->firstWhere('field', 'Correo');
        expect($correo['to'])->toBe('Cambió')->and($correo['from'])->toBe(AuditPrivacy::HIDDEN);
    });

    it('los dependientes, la salud y las acciones del portal también se ocultan', function () {
        $co = $this->company();
        $clienta = $this->customer($co->tenant, 'Lía', 'Soto');
        $peticion = Request::create('/api/x', 'POST');

        Audit::log($peticion, 'customer_dependent.updated', [
            'tenant' => $co->tenant->id, 'entity_type' => 'customer_dependent', 'entity_id' => (string) Str::uuid(),
            'before' => ['notes' => 'Asma leve', 'birth_date' => '2015-02-01', 'relationship' => 'Hija'],
            'after'  => ['notes' => 'Asma y alergia al maní', 'birth_date' => '2015-03-01', 'relationship' => 'Hija'],
        ]);

        $this->actingAs($clienta);
        Audit::log($peticion, 'portal.profile', [
            'tenant' => $co->tenant->id, 'entity_type' => 'appointment', 'actor' => $clienta,
            'after' => ['Teléfono' => '999888777', 'service' => 'Corte'],
        ]);

        $texto = DB::table('audit_events')->where('tenant_id', $co->tenant->id)->get()->map(fn ($f) => $f->before_data . ' ' . $f->after_data)->implode(' ');
        expect($texto)->not->toContain('Asma')->not->toContain('2015-')->not->toContain('999888777')
            ->toContain('Hija')->toContain('Corte');
    });

    it('lo que no es de clientes sigue igual', function () {
        $co = $this->company();
        Audit::log(Request::create('/api/x', 'POST'), 'branch.updated', [
            'tenant' => $co->tenant->id, 'entity_type' => 'branch', 'entity_id' => $co->branch->id,
            'before' => ['phone' => '014445555'], 'after' => ['phone' => '014446666'],
        ]);

        $fila = DB::table('audit_events')->where('action', 'branch.updated')->where('tenant_id', $co->tenant->id)->first();
        expect(json_decode($fila->after_data, true)['phone'])->toBe('014446666');
    });

    it('la migración limpia los datos personales ya guardados', function () {
        $co = $this->company();
        $id = (string) Str::uuid();
        DB::unprepared('ALTER TABLE audit_events DISABLE TRIGGER audit_events_sin_cambios');
        DB::table('audit_events')->insert([
            'id' => $id, 'tenant_id' => $co->tenant->id, 'action' => 'customer.created', 'entity_type' => 'customer', 'entity_id' => (string) Str::uuid(),
            'before_data' => null, 'after_data' => json_encode(['code' => 'CLI-1', 'email' => 'vieja@correo.test', 'phone' => '987000111', 'name' => 'Rosa']), 'created_at' => now(),
        ]);
        DB::unprepared('ALTER TABLE audit_events ENABLE TRIGGER audit_events_sin_cambios');

        $migracion = require database_path('migrations/2026_12_02_000601_auditoria_sin_datos_personales.php');
        $migracion->up();

        $after = json_decode(DB::table('audit_events')->where('id', $id)->value('after_data'), true);
        expect($after['email'])->toBe(AuditPrivacy::ADDED)
            ->and($after['phone'])->toBe(AuditPrivacy::ADDED)
            ->and($after['code'])->toBe('CLI-1');

        expect(fn () => DB::table('audit_events')->where('id', $id)->update(['action' => 'x']))->toThrow(Exception::class);
    });
});
