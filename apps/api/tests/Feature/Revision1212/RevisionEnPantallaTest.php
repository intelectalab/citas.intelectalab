<?php

use App\Support\Access;
use App\Support\AppointmentFlow;
use App\Support\Coupons;
use App\Support\RecordFields;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
});

it('al alargarse la atención no dice que no pudo avisar cuando la siguiente persona ya llegó', function () {
    $servicio = $this->servicePriced($this->co->tenant, 80, 'Limpieza facial');
    DB::table('services')->where('id', $servicio->id)->update(['duration_minutes' => 60, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0]);
    $ana = $this->professional($this->co, 'Ana Torres');
    $actual = $this->book($this->co, $this->customer($this->co->tenant, 'Lucía', 'Paredes'), $servicio, $ana, $this->at($this->co->tenant, '08:00'))->assertCreated()->json('id');
    $siguiente = $this->book($this->co, $this->customer($this->co->tenant, 'Rosa', 'Quispe'), $servicio, $ana, $this->at($this->co->tenant, '10:00'))->assertCreated()->json('id');
    $this->travelTo($this->at($this->co->tenant, '08:50'));
    $base = now()->startOfMinute();
    DB::table('appointments')->where('id', $actual)->update([
        'status' => AppointmentFlow::IN_PROGRESS, 'starts_at' => $base->copy()->subMinutes(50), 'ends_at' => $base->copy()->addMinutes(10),
        'checked_in_at' => $base->copy()->subMinutes(55), 'started_at' => $base->copy()->subMinutes(50),
    ]);
    DB::table('appointments')->where('id', $siguiente)->update([
        'status' => AppointmentFlow::CHECKED_IN, 'checked_in_at' => $base, 'starts_at' => $base->copy()->addMinutes(15), 'ends_at' => $base->copy()->addMinutes(75),
    ]);

    $respuesta = $this->as($this->co->owner)->postJson("/api/appointments/{$actual}/running-late", ['minutes' => 30, 'move' => true])->assertOk()->json();

    expect($respuesta['message'])->toContain('ya llegó')
        ->and($respuesta['message'])->not->toContain('no se pudo avisar');
});

it('el tipo de cambio guardado se confirma con la fecha en días, mes y año', function () {
    $hoy = now($this->co->tenant->zone());
    $fecha = $hoy->format('Y-m-d');

    $this->as($this->co->owner)->postJson('/api/currency/rates', ['currency' => 'USD', 'rate' => 3.75, 'date' => $fecha])
        ->assertOk()
        ->assertJsonPath('message', 'Listo: se guardó el tipo de cambio del ' . $hoy->format('d/m/Y') . '.');
});

it('una especialidad repetida avisa con el nombre que ya existe', function () {
    $this->as($this->co->owner)->postJson('/api/specialties', ['name' => 'Odontopediatría'])->assertSuccessful();

    $this->postJson('/api/specialties', ['name' => '  odontopediatría '])
        ->assertStatus(422)
        ->assertJsonFragment(['Ya existe la especialidad «Odontopediatría».']);
});

it('«Qué avisos recibo» nombra a los clientes con la palabra de la empresa', function () {
    DB::table('tenant_settings')->where('tenant_id', $this->co->tenant->id)->update(['vocabulary' => json_encode(['clients' => 'Pacientes'])]);

    $avisos = $this->as($this->co->owner)->getJson('/api/notifications/settings')->assertOk()->json('categories');
    $clientes = collect($avisos)->firstWhere('key', 'customers');

    expect($clientes['label'])->toBe('Pacientes')
        ->and($clientes['desc'])->toContain('pacientes que ya no pueden reservar')
        ->and(collect($avisos)->map(fn ($a) => $a['label'] . ' ' . $a['desc'])->implode(' '))->not->toContain('{');
});

it('el odontograma por caras se lee en el portal sin romperse', function () {
    $campo = ['type' => 'odontogram', 'label' => 'Piezas tratadas'];

    expect(RecordFields::display($campo, ['16' => ['O' => 'caries', 'M' => 'restored'], '13' => 'crown']))
        ->toBe('Pieza 16: Caries en oclusal o incisal, Restaurada en mesial; Pieza 13: Corona');
});

it('en el portal el cupón para clientes nuevos le habla a la persona', function () {
    $this->openCash($this->co);
    $corte = $this->servicePriced($this->co->tenant, 100, 'Corte');
    $clienta = $this->customer($this->co->tenant);
    $cupon = $this->as($this->co->owner)->postJson('/api/coupons', [
        'code' => 'NUEVA' . Str::upper(Str::random(4)), 'discount_type' => 'percent', 'discount_value' => 10, 'new_customers_only' => true, 'per_customer_limit' => 1,
    ])->assertCreated()->json();
    $venta = $this->sell($this->co, [['type' => 'service', 'id' => $corte->id]], ['customer_id' => $clienta->id]);
    $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => $venta['total']])->assertOk();

    $mensaje = function (array $contexto) use ($cupon) {
        try {
            Coupons::check($this->co->tenant->id, $cupon['code'], 100, 'PEN', $contexto);
        } catch (ValidationException $e) {
            return $e->errors()['coupon_code'][0];
        }

        return null;
    };

    expect($mensaje(['customer_id' => $clienta->id, 'self' => true]))->toBe('Ese cupón es solo para tu primera compra, y ya compraste antes.')
        ->and($mensaje(['customer_id' => $clienta->id]))->toBe('Ese cupón es solo para clientes nuevos, y este cliente ya compró antes.');
});

it('los roles del rubro en la consola no muestran marcas sin reemplazar', function () {
    $catalogo = json_encode(Access::rubroRolesCatalog()['modules'], JSON_UNESCAPED_UNICODE);

    expect($catalogo)->not->toContain('{clients}')
        ->and($catalogo)->not->toContain('{pros}')
        ->and($catalogo)->toContain('Ver clientes y su página');
});
