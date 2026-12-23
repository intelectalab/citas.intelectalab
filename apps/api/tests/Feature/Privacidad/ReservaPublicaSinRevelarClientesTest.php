<?php

use App\Support\PublicBooking;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->slug = DB::table('tenants')->where('id', $this->co->tenant->id)->value('slug');
    $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Manicure');
    DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 60, 'online_booking' => true, 'requires_deposit' => false]);
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->beto = $this->professional($this->co, 'Beto Rojas');
    RateLimiter::clear('write|' . $this->slug . '|127.0.0.1');

    $this->duena = $this->customer($this->co->tenant, 'Rosalinda', 'Huamaní');
    DB::table('customers')->where('id', $this->duena->id)->update(['document_number' => '45678912', 'phone' => '987654321', 'email' => 'verdadera@cliente.test', 'must_change_password' => true]);

    $this->reservar = fn (array $extra = []) => $this->postJson("/api/public/booking/{$this->slug}/appointments", $extra + [
        'service_id'      => $this->servicio->id,
        'branch_id'       => $this->co->branch->id,
        'professional_id' => $this->ana->id,
        'starts_at'       => $this->at($this->co->tenant, '10:00'),
        'first_name'      => 'Persona',
        'last_name'       => 'Curiosa',
        'phone'           => '987654321',
        'accept_privacy'  => true,
        'request_key'     => (string) Str::uuid(),
    ]);

    $this->faltar = function () {
        $cita = ($this->reservar)()->assertCreated()->json();
        DB::table('appointments')->where('id', $cita['id'])->update(['status' => 'no_show', 'starts_at' => now()->subDay(), 'ends_at' => now()->subDay()->addHour()]);
    };
});

it('responde lo mismo sobre el portal a una clienta conocida y a una persona nueva', function (array $datos) {
    $conocida = ($this->reservar)(['phone' => '987654321'] + $datos)->assertCreated();
    $nueva = ($this->reservar)(['phone' => '911222333', 'starts_at' => $this->at($this->co->tenant, '12:00')] + $datos)->assertCreated();

    expect(DB::table('appointments')->where('id', $conocida->json('id'))->value('customer_id'))->toBe($this->duena->id)
        ->and($conocida->json('portal'))->toBe($nueva->json('portal'))
        ->and(array_keys($conocida->json()))->toBe(array_keys($nueva->json()))
        ->and($conocida->getContent())->not->toContain('cl•••')->not->toContain('verdadera@cliente.test')->not->toContain('Rosalinda');
})->with([
    'sin correo'               => [[]],
    'con otro correo'          => [['email' => 'curiosa@otra.test']],
]);

it('no muestra la cita que esa clienta ya tiene a la misma hora', function () {
    $cita = ($this->reservar)()->assertCreated()->json();
    $choque = ($this->reservar)(['professional_id' => $this->beto->id])->assertStatus(409);
    $ocupado = ($this->reservar)(['phone' => '911222333'])->assertStatus(409);

    expect(Illuminate\Support\Arr::except($choque->json(), 'error.request_id'))->toBe(Illuminate\Support\Arr::except($ocupado->json(), 'error.request_id'))
        ->and($choque->getContent())->not->toContain('Rosalinda')->not->toContain($cita['code'])->not->toContain('Manicure');
});

it('a quien no puede reservar por faltas le pide comunicarse, sin decir por qué', function () {
    $this->setRules($this->co->tenant, ['booking.miss_action' => 'block', 'booking.miss_limit' => 1, 'booking.block_days' => 30]);
    ($this->faltar)();

    $respuesta = ($this->reservar)()->assertStatus(403)->assertJsonPath('message', PublicBooking::ASK_BRANCH);
    expect($respuesta->getContent())->not->toContain('inasist')->not->toContain('BLOCKED')
        ->and(DB::table('appointments')->where('customer_id', $this->duena->id)->where('status', 'pending')->count())->toBe(0);
});

it('en las clases tampoco dice que es por faltas', function () {
    $yoga = $this->servicePriced($this->co->tenant, 35, 'Yoga');
    DB::table('services')->where('id', $yoga->id)->update(['kind' => 'group', 'capacity' => 3, 'duration_minutes' => 60, 'online_booking' => true]);
    $clase = $this->as($this->co->owner)->postJson('/api/classes', [
        'service_id' => $yoga->id, 'professional_id' => $this->beto->id, 'branch_id' => $this->co->branch->id,
        'date' => $this->workday($this->co->tenant)->format('Y-m-d'), 'time' => '18:00',
    ])->assertCreated()->json('class');
    auth()->forgetGuards();
    $this->setRules($this->co->tenant, ['booking.miss_action' => 'block', 'booking.miss_limit' => 1, 'booking.block_days' => 30]);
    ($this->faltar)();

    $respuesta = $this->postJson("/api/public/booking/{$this->slug}/classes/{$clase['id']}/enroll", [
        'first_name' => 'Persona', 'last_name' => 'Curiosa', 'phone' => '987654321', 'accept_privacy' => true, 'request_key' => (string) Str::uuid(),
    ])->assertStatus(403)->assertJsonPath('message', PublicBooking::ASK_BRANCH);

    expect($respuesta->getContent())->not->toContain('BLOCKED');
});

it('si por faltas le toca adelanto y no hay cobro en línea, tampoco lo cuenta', function () {
    $this->setRules($this->co->tenant, ['booking.miss_action' => 'deposit', 'booking.miss_limit' => 1, 'booking.block_days' => 30]);
    ($this->faltar)();
    config(['payments.simulation' => false]);

    $respuesta = ($this->reservar)()->assertStatus(422);
    expect($respuesta->json('errors.service_id.0'))->toBe(PublicBooking::ASK_BRANCH)
        ->and($respuesta->getContent())->not->toContain('nasistencias');
});

it('no muestra el paquete ni los datos guardados de la mascota de esa clienta', function () {
    $this->setRules($this->co->tenant, ['dependents.enabled' => true]);
    $paquete = (string) Str::uuid();
    DB::table('customer_packages')->insert([
        'id' => $paquete, 'tenant_id' => $this->co->tenant->id, 'code' => 'PQ-0001', 'customer_id' => $this->duena->id, 'name' => 'Pack manos',
        'price' => 200, 'conditions' => json_encode(['late_policy' => 'return']), 'expires_at' => now()->addYear(),
    ]);
    DB::table('customer_package_items')->insert(['tenant_id' => $this->co->tenant->id, 'customer_package_id' => $paquete, 'service_id' => $this->servicio->id, 'sessions_total' => 5]);
    DB::table('customer_dependents')->insert(['tenant_id' => $this->co->tenant->id, 'customer_id' => $this->duena->id, 'name' => 'Firulais', 'species' => 'Hurón']);

    $cita = ($this->reservar)(['dependent_name' => 'firulais', 'dependent_species' => 'Perro'])->assertCreated();

    expect(DB::table('appointments')->where('id', $cita->json('id'))->value('customer_package_id'))->toBe($paquete)
        ->and($cita->json('package'))->toBeNull()
        ->and($cita->json('dependent.name'))->toBe('firulais')
        ->and($cita->json('dependent.species'))->toBe('Perro')
        ->and($cita->getContent())->not->toContain('Pack manos')->not->toContain('Hur');
});

it('explica a todos por igual cómo entrar al portal la primera vez', function () {
    expect(($this->reservar)(['document_number' => '45678912', 'email' => 'verdadera@cliente.test'])->assertCreated()->json('portal'))
        ->toBe(['email' => 'verdadera@cliente.test', 'first_access' => 'document'])
        ->and(($this->reservar)(['phone' => '911222333', 'email' => 'nueva@cliente.test', 'starts_at' => $this->at($this->co->tenant, '12:00')])->assertCreated()->json('portal'))
        ->toBe(['email' => 'nueva@cliente.test', 'first_access' => null]);
});
