<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->yoga = $this->servicePriced($this->co->tenant, 35, 'Yoga');
    DB::table('services')->where('id', $this->yoga->id)->update(['kind' => 'group', 'capacity' => 2, 'duration_minutes' => 60, 'online_booking' => true]);
    $this->ana = $this->professional($this->co, 'Ana Instructora');
    $this->sala = (string) Str::uuid();
    DB::table('rooms')->insert(['id' => $this->sala, 'tenant_id' => $this->co->tenant->id, 'branch_id' => $this->co->branch->id, 'name' => 'Sala principal', 'kind' => 'room', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $this->as($this->co->owner);

    $this->programar = fn (array $extra = []) => $this->postJson('/api/classes', $extra + [
        'service_id' => $this->yoga->id, 'professional_id' => $this->ana->id, 'branch_id' => $this->co->branch->id,
        'room_id' => $this->sala, 'date' => $this->workday($this->co->tenant)->format('Y-m-d'), 'time' => '18:00',
    ]);
    $this->inscripcion = fn (string $clase, $cliente) => DB::table('class_enrollments')->where('class_session_id', $clase)->where('customer_id', $cliente->id)->value('id');
});

it('programar una serie y ver el tablero siguen el contrato', function () {
    $dia = $this->workday($this->co->tenant);
    while (DB::table('holidays')->where('tenant_id', $this->co->tenant->id)->where('date', $dia->copy()->addWeek()->format('Y-m-d'))->exists()) {
        $dia = $this->workday($this->co->tenant, (int) now('America/Lima')->startOfDay()->diffInDays($dia) + 1);
    }
    $creada = ($this->programar)(['repeat_weeks' => 2, 'date' => $dia->format('Y-m-d')])->assertCreated()->json();
    $this->assertContrato($creada, 'clases', 'ClassCreated');

    $tablero = $this->getJson('/api/classes')->assertOk()->json();
    expect($tablero['classes'])->not->toBeEmpty();
    $this->assertContrato($tablero, 'clases', 'ClassesBoardData');

    $detalle = $this->getJson("/api/classes/{$creada['class']['id']}")->assertOk()->json();
    expect($detalle['series'])->not->toBeEmpty();
    $this->assertContrato($detalle, 'clases', 'ClassDetailData');
});

it('inscribir, lista de espera, sacar, subir de la lista y cambiar la clase siguen el contrato', function () {
    $clase = ($this->programar)()->assertCreated()->json('class.id');
    $lucia = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    $rosa = $this->customer($this->co->tenant, 'Rosa', 'Quispe');
    $eva = $this->customer($this->co->tenant, 'Eva', 'Ramos');

    $this->assertContrato($this->postJson("/api/classes/{$clase}/enrollments", ['customer_id' => $lucia->id])->assertCreated()->json(), 'clases', 'ClassDetailData');
    $this->postJson("/api/classes/{$clase}/enrollments", ['customer_id' => $rosa->id])->assertCreated();
    $espera = $this->postJson("/api/classes/{$clase}/enrollments", ['customer_id' => $eva->id])->assertCreated()->json();
    expect($espera['result']['status'])->toBe('waitlist');
    $this->assertContrato($espera, 'clases', 'ClassDetailData');

    DB::table('class_sessions')->where('id', $clase)->update(['capacity' => 3]);
    $this->assertContrato($this->postJson('/api/class-enrollments/' . ($this->inscripcion)($clase, $eva) . '/promote')->assertOk()->json(), 'clases', 'ClassDetailData');
    $this->assertContrato($this->postJson('/api/class-enrollments/' . ($this->inscripcion)($clase, $rosa) . '/leave')->assertOk()->json(), 'clases', 'ClassDetailData');
    $this->assertContrato($this->putJson("/api/classes/{$clase}", ['capacity' => 4])->assertOk()->json(), 'clases', 'ClassDetailData');
});

it('cobrar, pagar con paquete, asistencia y cancelar siguen el contrato', function () {
    $plan = $this->postJson('/api/package-plans', [
        'name' => 'Ocho clases', 'price' => 240, 'validity_days' => 60,
        'booking_mode' => 'free', 'frequency' => 'weekly', 'professional_mode' => 'any',
        'late_policy' => 'lose', 'refund_policy' => 'unused_normal',
        'items' => [['service_id' => $this->yoga->id, 'sessions' => 8]],
    ])->assertCreated()->json();
    $conPaquete = $this->customer($this->co->tenant, 'Rosa', 'Quispe');
    $venta = $this->sell($this->co, [['type' => 'package', 'id' => $plan['id']]], ['customer_id' => $conPaquete->id]);
    $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => $venta['total']])->assertOk();
    $lucia = $this->customer($this->co->tenant, 'Lucía', 'Paredes');

    $clase = ($this->programar)()->assertCreated()->json('class.id');
    $this->postJson("/api/classes/{$clase}/enrollments", ['customer_id' => $lucia->id])->assertCreated();
    $this->postJson("/api/classes/{$clase}/enrollments", ['customer_id' => $conPaquete->id])->assertCreated();

    $cobro = $this->postJson('/api/class-enrollments/' . ($this->inscripcion)($clase, $lucia) . '/charge')->assertOk()->json();
    expect($cobro['result']['sale'])->not->toBeNull();
    $this->assertContrato($cobro, 'clases', 'ClassDetailData');
    $this->assertContrato($this->postJson('/api/class-enrollments/' . ($this->inscripcion)($clase, $conPaquete) . '/package')->assertOk()->json(), 'clases', 'ClassDetailData');

    $this->travelTo(\Illuminate\Support\Carbon::parse(DB::table('class_sessions')->where('id', $clase)->value('starts_at'))->addMinutes(10));
    $this->assertContrato($this->postJson('/api/class-enrollments/' . ($this->inscripcion)($clase, $lucia) . '/attendance', ['status' => 'attended'])->assertOk()->json(), 'clases', 'ClassDetailData');
    $this->assertContrato($this->postJson("/api/classes/{$clase}/attend-all")->assertOk()->json(), 'clases', 'ClassDetailData');
    $this->travelBack();

    $otra = ($this->programar)(['time' => '15:00'])->assertCreated()->json('class.id');
    $this->postJson("/api/classes/{$otra}/enrollments", ['customer_id' => $lucia->id])->assertCreated();
    $this->assertContrato($this->postJson("/api/classes/{$otra}/cancel", ['reason' => 'La instructora está enferma'])->assertOk()->json(), 'clases', 'ClassDetailData');
});

it('el contrato de clases está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/clases.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
