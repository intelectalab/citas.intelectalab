<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company();
    $this->pro = $this->professional($this->co, 'Ana Torres');
    $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Masaje');
    $this->visita = function (object $clienta, int $dias, ?object $pro = null) {
        $inicio = now()->subDays($dias)->setTime(15, 0);
        DB::table('appointments')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'code' => 'CIT-' . Str::random(6), 'branch_id' => $this->co->branch->id, 'customer_id' => $clienta->id,
            'service_id' => $this->servicio->id, 'professional_id' => ($pro ?? $this->pro)->id, 'starts_at' => $inicio->toIso8601String(), 'ends_at' => $inicio->copy()->addMinutes(30)->toIso8601String(), 'status' => 'completed',
            'price' => 80, 'created_at' => now(), 'updated_at' => now(),
        ]);
    };
    $this->buscar = fn (?string $texto = null, $quien = null) => $this->as($quien ?? $this->co->owner)->getJson('/api/customers?pick=1' . ($texto !== null ? '&search=' . urlencode($texto) : ''))->assertOk()->json('data');
    $this->nueva = fn (array $datos, array $mas = []) => $this->as($mas['as'] ?? $this->co->owner)->postJson('/api/appointments', [
        'new_customer' => $datos, 'service_id' => $this->servicio->id, 'professional_id' => $this->pro->id, 'branch_id' => $this->co->branch->id, 'starts_at' => $mas['starts_at'] ?? $this->at($this->co->tenant, '10:00'),
    ] + array_diff_key($mas, ['as' => 1]));
});

it('sin escribir muestra los cinco últimos atendidos, del más reciente al más antiguo', function () {
    $todas = collect(range(1, 7))->map(function (int $i) {
        $c = $this->customer($this->co->tenant, "Clienta{$i}", 'Prueba');
        ($this->visita)($c, $i);

        return $c->id;
    });
    $filas = ($this->buscar)();

    expect(array_column($filas, 'id'))->toBe($todas->take(5)->all())
        ->and($filas[0]['last_visit_at'])->not->toBeNull()
        ->and($filas[0]['last_service'])->toMatchArray(['service_id' => $this->servicio->id, 'professional_id' => $this->pro->id])
        ->and($filas[0]['group']['key'])->toBe('new');
});

it('«nunez» encuentra a «Núñez» y «987 65» encuentra su celular', function () {
    $nunez = $this->customer($this->co->tenant, 'Óscar', 'Núñez');
    $this->customer($this->co->tenant, 'Rosa', 'Vega');
    DB::table('customers')->where('id', $nunez->id)->update(['phone' => '+51987654321', 'document_number' => '44556677']);

    foreach (['nunez', 'NÚÑEZ', 'oscar nu', 'nunez oscar', '987 65', '+51 987 65', '4455'] as $texto) {
        expect(array_column(($this->buscar)($texto), 'id'))->toBe([$nunez->id]);
    }
});

it('muestra seis como máximo: primero quienes empiezan así y, entre ellos, los más recientes', function () {
    $dentro = $this->customer($this->co->tenant, 'Juliana', 'Mariano');
    $vieja = $this->customer($this->co->tenant, 'Ana', 'Vieja');
    $reciente = $this->customer($this->co->tenant, 'Ana', 'Reciente');
    ($this->visita)($dentro, 1);
    ($this->visita)($vieja, 40);
    ($this->visita)($reciente, 5);
    expect(array_column(($this->buscar)('ana'), 'id'))->toBe([$reciente->id, $vieja->id, $dentro->id]);

    foreach (range(1, 8) as $i) {
        $this->customer($this->co->tenant, "Ana{$i}", 'Más');
    }
    expect(($this->buscar)('ana'))->toHaveCount(6);
});

it('encuentra a la persona por el nombre de su mascota', function () {
    $this->setRules($this->co->tenant, ['dependents.enabled' => true]);
    $c = $this->customer($this->co->tenant, 'Rosa', 'Vega');
    $this->as($this->co->owner)->postJson("/api/customers/{$c->id}/dependents", ['name' => 'Toby'])->assertSuccessful();
    $filas = ($this->buscar)('toby');
    expect(array_column($filas, 'id'))->toBe([$c->id])->and($filas[0]['dependents'][0]['name'])->toBe('Toby');
});

it('no ofrece repetir si el servicio o el profesional ya no están', function () {
    $c = $this->customer($this->co->tenant, 'Rosa', 'Vega');
    ($this->visita)($c, 3);
    expect(($this->buscar)('rosa')[0]['last_service'])->not->toBeNull();

    $otro = $this->professional($this->co, 'Luis Rojas');
    DB::table('service_professionals')->insert(['tenant_id' => $this->co->tenant->id, 'service_id' => $this->servicio->id, 'professional_id' => $otro->id]);
    $fila = ($this->buscar)('rosa')[0];
    expect($fila['last_service'])->toBeNull()->and($fila['last_visit_at'])->not->toBeNull();
});

it('un profesional ve en los últimos solo a los suyos y de los ajenos solo lo básico', function () {
    $luis = $this->professional($this->co, 'Luis Rojas');
    $suya = $this->customer($this->co->tenant, 'Suya', 'Vega');
    $ajena = $this->customer($this->co->tenant, 'Ajena', 'Vega');
    ($this->visita)($suya, 3);
    ($this->visita)($ajena, 1, $luis);

    expect(array_column(($this->buscar)(null, $this->pro->user), 'id'))->toBe([$suya->id]);
    $fila = ($this->buscar)('ajena', $this->pro->user)[0];
    expect($fila['id'])->toBe($ajena->id)->and($fila['last_visit_at'])->toBeNull()->and($fila['group'])->toBeNull()->and($fila['last_service'])->toBeNull();
});

it('la persona nueva se registra al agendar, junto con la cita', function () {
    $res = ($this->nueva)(['first_name' => 'Ana', 'last_name' => 'Torres', 'phone' => '987 654 321'])->assertCreated()->json();
    $c = DB::table('customers')->where('tenant_id', $this->co->tenant->id)->where('first_name', 'Ana')->first();
    expect($c->phone)->toBe('+51987654321')->and($res['customer']['id'])->toBe($c->id);
});

it('si la cita no entra, la persona no queda registrada', function () {
    $this->book($this->co, $this->customer($this->co->tenant), $this->servicio, $this->pro, $this->at($this->co->tenant, '10:00'))->assertCreated();
    ($this->nueva)(['first_name' => 'Ana', 'last_name' => 'Torres', 'phone' => '987654321'])->assertStatus(409);
    ($this->nueva)(['first_name' => 'Ana', 'phone' => '987654321'], ['starts_at' => 'mal'])->assertUnprocessable();
    expect(DB::table('customers')->where('first_name', 'Ana')->count())->toBe(0);
});

it('si el celular ya es de alguien ofrece usar a esa persona', function () {
    $c = $this->customer($this->co->tenant, 'Rosa', 'Vega');
    DB::table('customers')->where('id', $c->id)->update(['phone' => '+51987654321']);
    ($this->nueva)(['first_name' => 'Ana', 'phone' => '987654321'])->assertStatus(409)->assertJsonPath('code', 'CUSTOMER_PHONE_TAKEN')->assertJsonPath('customer.id', $c->id);
    ($this->nueva)(['first_name' => 'Ana', 'phone' => '987654321', 'same_phone' => true])->assertCreated();
});

it('tocar dos veces no registra dos veces', function () {
    $clave = (string) Str::uuid();
    $uno = ($this->nueva)(['first_name' => 'Ana', 'phone' => '987654321'], ['request_key' => $clave])->assertCreated()->json('id');
    expect(($this->nueva)(['first_name' => 'Ana', 'phone' => '987654321'], ['request_key' => $clave])->assertCreated()->json('id'))->toBe($uno)
        ->and(DB::table('customers')->where('first_name', 'Ana')->count())->toBe(1);
});

it('quien no puede registrar clientes no lo hace al agendar', function () {
    $recepcion = $this->staff($this->co, 'reception');
    $rol = DB::table('user_roles')->where('user_id', $recepcion->id)->value('role_id');
    DB::table('role_permissions')->where('role_id', $rol)->whereIn('permission_id', DB::table('permissions')->where('name', 'customers.create')->select('id'))->delete();
    ($this->nueva)(['first_name' => 'Ana', 'phone' => '987654321'], ['as' => $recepcion])->assertForbidden();
});
