<?php

use App\Models\Appointment;
use App\Support\AppointmentLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->slug = DB::table('tenants')->where('id', $this->co->tenant->id)->value('slug');
    $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Manicure');
    DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 60, 'online_booking' => true, 'requires_deposit' => false]);
    $this->ana = $this->professional($this->co, 'Ana Torres');
    RateLimiter::clear('write|' . $this->slug . '|127.0.0.1');

    $this->datos = fn (array $extra = []) => $extra + [
        'service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'professional_id' => $this->ana->id,
        'starts_at' => $this->at($this->co->tenant, '10:00'), 'first_name' => 'Rosa', 'last_name' => 'Huamán',
        'document_number' => '45678912', 'phone' => '987 654 321', 'email' => 'rosa.huaman@cliente.test',
        'accept_privacy' => true, 'request_key' => (string) Str::uuid(),
    ];
});

it('la página pública, su catálogo, los horarios y una reserva como invitado siguen el contrato', function () {
    $consulta = ['service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id];
    $dia = substr($this->at($this->co->tenant, '10:00'), 0, 10);

    $pagina = $this->getJson("/api/public/booking/{$this->slug}")->assertOk()->json();
    expect($pagina['branches'])->not->toBeEmpty();
    $this->assertContrato($pagina, 'reserva', 'PublicBookingInfo');
    $this->assertContrato($this->getJson("/api/public/booking/{$this->slug}/catalog")->assertOk()->json(), 'reserva', 'PortalCatalog');
    $this->assertContrato($this->getJson("/api/public/booking/{$this->slug}/availability?" . http_build_query($consulta + ['date' => $dia]))->assertOk()->json(), 'reserva', 'PortalAvailability');
    $this->assertContrato($this->getJson("/api/public/booking/{$this->slug}/days?" . http_build_query($consulta + ['from' => $dia]))->assertOk()->json(), 'reserva', 'PortalDaysData');

    $this->assertContrato($this->postJson("/api/public/booking/{$this->slug}/appointments", ($this->datos)())->assertCreated()->json(), 'reserva', 'PublicBooked');
});

it('la reserva como invitado con adelanto sigue el contrato', function () {
    $this->setRules($this->co->tenant, ['booking.require_deposit' => true]);
    DB::table('services')->where('id', $this->servicio->id)->update(['requires_deposit' => true, 'deposit_type' => 'percent', 'deposit_value' => 30]);

    $reserva = $this->postJson("/api/public/booking/{$this->slug}/appointments", ($this->datos)())->assertStatus(202)->json();
    expect($reserva['deposit']['token'])->not->toBeEmpty();
    $this->assertContrato($reserva, 'reserva', 'PublicDepositHold');
});

it('las clases abiertas al público y la inscripción siguen el contrato', function () {
    $yoga = $this->servicePriced($this->co->tenant, 35, 'Yoga');
    DB::table('services')->where('id', $yoga->id)->update(['kind' => 'group', 'capacity' => 3, 'duration_minutes' => 60, 'online_booking' => true]);
    $clase = $this->as($this->co->owner)->postJson('/api/classes', [
        'service_id' => $yoga->id, 'professional_id' => $this->ana->id, 'branch_id' => $this->co->branch->id,
        'date' => $this->workday($this->co->tenant)->addDay()->format('Y-m-d'), 'time' => '18:00',
    ])->assertCreated()->json('class');
    auth()->forgetGuards();

    $clases = $this->getJson("/api/public/booking/{$this->slug}/classes")->assertOk()->json();
    expect($clases['classes'])->toHaveCount(1);
    $this->assertContrato($clases, 'reserva', 'PublicClassesData');
    $this->assertContrato($this->postJson("/api/public/booking/{$this->slug}/classes/{$clase['id']}/enroll", [
        'first_name' => 'Rosa', 'last_name' => 'Nueva', 'document_number' => '44556677', 'phone' => '987654321',
        'email' => 'rosa.nueva@cliente.test', 'accept_privacy' => true, 'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json(), 'reserva', 'PublicClassEnrolled');
});

it('la página de enlaces sigue el contrato', function () {
    $this->as($this->co->owner)->putJson('/api/link-page', [
        'enabled' => true, 'title' => 'Spa Bella', 'bio' => 'Reserva en un minuto',
        'links' => [['label' => 'Nuestra carta', 'url' => 'https://spa.test/carta']],
        'show_reviews' => true, 'show_whatsapp' => true, 'show_location' => true,
    ])->assertOk();
    auth()->forgetGuards();

    $this->assertContrato($this->getJson("/api/public/link/{$this->slug}")->assertOk()->json(), 'reserva', 'LinkPageData');
    $this->postJson("/api/public/link/{$this->slug}/visit")->assertNoContent();
});

it('el enlace de la cita, confirmarla y cancelarla siguen el contrato', function () {
    $clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    $cita = $this->book($this->co, $clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated()->json('id');
    DB::table('appointments')->where('id', $cita)->update(['status' => 'pending', 'confirmed_at' => null]);
    $token = AppointmentLinks::token(Appointment::find($cita));
    auth()->forgetGuards();

    $this->assertContrato($this->getJson("/api/public/appointment/{$token}")->assertOk()->json(), 'reserva', 'AppointmentLinkData');
    $this->assertContrato($this->postJson("/api/public/appointment/{$token}/confirm")->assertOk()->json(), 'reserva', 'PortalAppointment');
    $this->assertContrato($this->postJson("/api/public/appointment/{$token}/cancel", ['reason' => 'Me surgió un viaje'])->assertOk()->json(), 'reserva', 'PortalAppointment');
});

it('el enlace de una cita cancelada responde como dice el contrato', function () {
    $clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    $vieja = $this->book($this->co, $clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '15:00'))->assertCreated()->json('id');
    DB::table('appointments')->where('id', $vieja)->update(['status' => 'cancelled']);
    auth()->forgetGuards();
    $this->assertContrato($this->getJson('/api/public/appointment/' . AppointmentLinks::token(Appointment::find($vieja)))->assertStatus(410)->json(), 'reserva', 'ExpiredLink');
});

it('el contrato de reserva está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/reserva.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
