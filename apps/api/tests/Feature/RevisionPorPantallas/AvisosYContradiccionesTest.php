<?php

use App\Models\User;
use App\Support\PortalLook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function rppPlataforma(string $rol): User
{
    $usuario = User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Ana', 'last_name' => 'Consola', 'email' => 'rpp.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
    DB::table('user_roles')->insert(['tenant_id' => null, 'user_id' => $usuario->id, 'role_id' => DB::table('roles')->whereNull('tenant_id')->where('slug', $rol)->value('id')]);

    return $usuario;
}

beforeEach(function () {
    $this->co = $this->company();
    $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Manicure');
    DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 60, 'online_booking' => true, 'requires_deposit' => false]);
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    DB::table('customers')->where('id', $this->clienta->id)->update(['email' => 'lucia.avisos@example.com']);

    $this->reservar = fn () => $this->as($this->clienta)->postJson('/api/portal/appointments', [
        'service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'professional_id' => $this->ana->id, 'starts_at' => $this->at($this->co->tenant, '10:00'),
    ])->assertCreated()->json('id');
    $this->avisos = fn (string $cita) => DB::table('messages')->where('entity_id', $cita)->where('kind', 'appointment_confirmed')->count();
});

describe('aviso de cita confirmada', function () {
    it('le llega una sola vez a quien reservó en línea cuando la sede confirma', function () {
        $cita = ($this->reservar)();
        expect(($this->avisos)($cita))->toBe(0);

        $this->as($this->co->owner)->postJson("/api/appointments/{$cita}/status", ['status' => 'confirmed'])->assertOk();
        expect(($this->avisos)($cita))->toBe(1);

        $this->as($this->co->owner)->postJson("/api/appointments/{$cita}/status", ['status' => 'pending'])->assertOk();
        $this->as($this->co->owner)->postJson("/api/appointments/{$cita}/status", ['status' => 'confirmed'])->assertOk();
        expect(($this->avisos)($cita))->toBe(1);
    });

    it('no se envía si confirma la propia clienta', function () {
        $cita = ($this->reservar)();
        $this->as($this->clienta)->postJson("/api/portal/appointments/{$cita}/confirm")->assertOk();

        expect(DB::table('appointments')->where('id', $cita)->value('status'))->toBe('confirmed')
            ->and(($this->avisos)($cita))->toBe(0);
    });

    it('no se envía en las citas que agenda la recepción', function () {
        $cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '12:00'))->assertCreated()->json('id');
        DB::table('appointments')->where('id', $cita)->update(['status' => 'pending']);
        $this->as($this->co->owner)->postJson("/api/appointments/{$cita}/status", ['status' => 'confirmed'])->assertOk();

        expect(($this->avisos)($cita))->toBe(0);
    });
});

it('horarios no dice que alguien está sin horario si atiende en otra sede', function () {
    $norte = $this->branch($this->co, 'Sede Norte');
    $berta = $this->professional($this->co, 'Berta Norte', 0, $norte);
    DB::table('professional_schedules')->where('professional_id', $berta->id)->delete();
    $nadie = $this->professional($this->co, 'Nadie Sin Horario');
    DB::table('professional_schedules')->where('professional_id', $nadie->id)->delete();
    DB::table('professional_schedules')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'professional_id' => $berta->id,
        'branch_id' => $norte->id, 'weekday' => 1, 'starts_local' => '09:00', 'ends_local' => '18:00',
    ]);

    $nombres = collect($this->as($this->staff($this->co, 'reception', $this->co->branch))->getJson('/api/schedules')->assertOk()->json('without_schedule'))->pluck('display_name');

    expect($nombres)->toContain('Nadie Sin Horario')->not->toContain('Berta Norte');
});

it('los datos de ejemplo no marcan como hechos el equipo ni la primera cita', function () {
    DB::table('professional_schedules')->where('tenant_id', $this->co->tenant->id)->delete();
    DB::table('customers')->where('tenant_id', $this->co->tenant->id)->delete();
    $this->as($this->co->owner)->postJson('/api/tenant/sample-data')->assertCreated();
    $pasos = collect($this->as($this->co->owner)->getJson('/api/tenant/onboarding')->assertOk()->json('steps'))->keyBy('key');

    expect($pasos['team']['done'])->toBeFalse()->and($pasos['appointment']['done'])->toBeFalse();
});

it('la política de privacidad no muestra un hueco cuando falta el correo', function () {
    DB::table('companies')->where('tenant_id', $this->co->tenant->id)->update(['phone' => '999888777']);
    $html = PortalLook::privacyHtml($this->co->tenant->fresh())['html'];

    expect($html)->toContain('Llámanos al 999888777')->not->toContain('Escríbenos a');
});

it('la plataforma recibe un mensaje claro en el tablero de clientes y en lo que es solo de administradores', function () {
    $this->as(rppPlataforma('saas_admin'))->getJson('/api/customer-board')->assertForbidden();

    $soporte = $this->as(rppPlataforma('saas_support'));
    $ruta = collect(app('router')->getRoutes()->getRoutes())->first(fn ($r) => in_array('GET', $r->methods(), true) && in_array('saas:admin', $r->gatherMiddleware(), true) && !str_contains($r->uri(), '{'));
    $soporte->getJson('/' . $ruta->uri())->assertForbidden()->assertJsonPath('message', 'Esta parte es solo para los administradores de la plataforma. Si la necesitas, pídesela a uno de ellos.');
});
