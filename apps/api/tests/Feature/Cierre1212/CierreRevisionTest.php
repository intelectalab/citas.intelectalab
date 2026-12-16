<?php

use App\Http\Controllers\Api\DataExportController;
use App\Support\Coupons;
use App\Support\Loyalty;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
});

it('los mensajes del cupón usan la palabra de la empresa para quien se atiende', function () {
    DB::table('tenant_settings')->where('tenant_id', $this->co->tenant->id)->update(['vocabulary' => json_encode(['client' => 'Paciente', 'clients' => 'Pacientes', 'client_gender' => 'm'])]);
    $this->openCash($this->co);
    $consulta = $this->servicePriced($this->co->tenant, 100, 'Consulta');
    $paciente = $this->customer($this->co->tenant);
    $nuevo = $this->as($this->co->owner)->postJson('/api/coupons', [
        'code' => 'NUEVO' . Str::upper(Str::random(4)), 'discount_type' => 'percent', 'discount_value' => 10, 'new_customers_only' => true,
    ])->assertCreated()->json();
    $unaVez = $this->as($this->co->owner)->postJson('/api/coupons', [
        'code' => 'UNA' . Str::upper(Str::random(4)), 'discount_type' => 'percent', 'discount_value' => 10, 'per_customer_limit' => 1,
    ])->assertCreated()->json();
    $venta = $this->sell($this->co, [['type' => 'service', 'id' => $consulta->id]], ['customer_id' => $paciente->id, 'coupon_code' => $unaVez['code']]);
    $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => $venta['total']])->assertOk();

    $mensaje = function (string $codigo, array $contexto) {
        try {
            Coupons::check($this->co->tenant->id, $codigo, 100, 'PEN', $contexto);
        } catch (ValidationException $e) {
            return $e->errors()['coupon_code'][0];
        }

        return null;
    };

    expect($mensaje($nuevo['code'], []))->toBe('Ese cupón es por paciente: elige primero al paciente.')
        ->and($mensaje($nuevo['code'], ['customer_id' => $paciente->id]))->toBe('Ese cupón es solo para pacientes nuevos, y este paciente ya compró antes.')
        ->and($mensaje($unaVez['code'], ['customer_id' => $paciente->id]))->toBe('Este paciente ya usó ese cupón.');

    $this->as($this->co->owner)->postJson('/api/coupons', [
        'code' => 'MAL' . Str::upper(Str::random(4)), 'discount_type' => 'percent', 'discount_value' => 10, 'per_customer_limit' => 0,
    ])->assertStatus(422)->assertJsonFragment(['Los usos por paciente deben ser al menos 1. Déjalo vacío para no limitarlos.']);
});

it('con palabra en femenino el cupón dice «esta clienta» y «clientas nuevas»', function () {
    DB::table('tenant_settings')->where('tenant_id', $this->co->tenant->id)->update(['vocabulary' => json_encode(['client' => 'Clienta', 'clients' => 'Clientas', 'client_gender' => 'f'])]);

    expect(Coupons::who($this->co->tenant->id))->toBe(['one' => 'clienta', 'the' => 'la clienta', 'to_the' => 'a la clienta', 'this' => 'esta clienta', 'new' => 'clientas nuevas']);
});

it('el PDF de una lista con muchas columnas se reparte en partes legibles', function () {
    expect(DataExportController::columnBlocks(5))->toBe([[0, 1, 2, 3, 4]])
        ->and(DataExportController::columnBlocks(8))->toHaveCount(1)
        ->and(DataExportController::columnBlocks(17))->toBe([[0, 1, 2, 3, 4, 5, 6, 7], [0, 8, 9, 10, 11, 12, 13, 14], [0, 15, 16]])
        ->and(DataExportController::fontSize(17))->toBe(9)
        ->and(DataExportController::fontSize(4))->toBe(10);

    $headers = array_map(fn ($i) => "Columna {$i}", range(1, 17));
    $html = view('exports.list', [
        'title' => 'Pacientes', 'company' => 'Clínica', 'color' => '#0f172a', 'onColor' => '#ffffff', 'logo' => null,
        'at' => '15/12/2026 10:00', 'by' => 'Ana', 'scope' => 'Todo', 'filters' => [], 'notice' => null,
        'headers' => $headers, 'align' => array_fill(0, 17, 'left'), 'rows' => [array_map(fn ($i) => "Dato {$i}", range(1, 17))],
        'totals' => null, 'blocks' => DataExportController::columnBlocks(17), 'fontSize' => DataExportController::fontSize(17),
    ])->render();

    expect(substr_count($html, '<table class="rows">'))->toBe(3)
        ->and($html)->toContain('Parte 2 de 3: Columna 9, Columna 10')
        ->and(substr_count($html, '<th class="">Columna 1</th>'))->toBe(3)
        ->and($html)->toContain('font-size: 9px');

    $this->as($this->co->owner)->postJson('/api/data-exports/pdf', [
        'screen' => 'customers', 'title' => 'Pacientes', 'format' => 'pdf', 'scope' => 'filtered', 'rows' => 1,
        'table' => ['headers' => $headers, 'align' => array_fill(0, 17, 'left'), 'rows' => [array_map(fn ($i) => "Dato {$i}", range(1, 17))]],
    ])->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

it('la vista previa de puntos al cobrar suma el doble a quien es VIP, igual que al pagar', function () {
    $this->openCash($this->co);
    $servicio = $this->servicePriced($this->co->tenant, 200);
    $vip = $this->customer($this->co->tenant);
    $otro = $this->customer($this->co->tenant, 'Otro', 'Cliente');
    $this->setRules($this->co->tenant, ['crm.vip_spend' => 150, 'loyalty.amount_per_point' => 10]);
    $venta = $this->sell($this->co, [['type' => 'service', 'id' => $servicio->id]], ['customer_id' => $vip->id]);
    $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => $venta['total']])->assertOk();

    expect(Loyalty::chargeContext($this->co->tenant, $vip, 50)['points']['will_earn'])->toBe(10)
        ->and(Loyalty::chargeContext($this->co->tenant, $otro, 50)['points']['will_earn'])->toBe(5);
});

it('el historial del presupuesto dice «al paciente» cuando la empresa usa esa palabra', function () {
    DB::table('tenant_settings')->where('tenant_id', $this->co->tenant->id)->update(['vocabulary' => json_encode(['client' => 'Paciente', 'clients' => 'Pacientes', 'client_gender' => 'm'])]);
    $servicio = $this->servicePriced($this->co->tenant, 100, 'Limpieza dental');
    $paciente = $this->customer($this->co->tenant);
    $this->as($this->co->owner)->postJson('/api/quotes', [
        'customer_id' => $paciente->id, 'branch_id' => $this->co->branch->id, 'title' => 'Plan', 'status' => 'sent',
        'items' => [['item_type' => 'service', 'reference_id' => $servicio->id, 'description' => 'Limpieza', 'quantity' => 1, 'unit_price' => 100]],
    ])->assertOk();
    $q = DB::table('quotes')->where('tenant_id', $this->co->tenant->id)->first();
    $this->as($this->co->owner)->postJson("/api/quotes/{$q->id}/status", ['status' => 'accepted'])->assertOk();
    $notas = DB::table('quote_status_history')->where('quote_id', $q->id)->pluck('note')->implode(' | ');

    expect($notas)->toContain('al paciente')
        ->and($notas)->toContain('aprobado por el paciente')
        ->and($notas)->not->toContain('cliente');
});

it('ajustar puntos o anotar un referido sin elegir a nadie lo pide con la palabra de la empresa', function () {
    DB::table('tenant_settings')->where('tenant_id', $this->co->tenant->id)->update(['vocabulary' => json_encode(['client' => 'Paciente', 'clients' => 'Pacientes', 'client_gender' => 'm'])]);
    $paciente = $this->customer($this->co->tenant);

    $this->as($this->co->owner)->postJson('/api/loyalty/points/adjust', ['type' => 'adjust', 'direction' => 'add', 'points' => 5, 'reason' => 'Prueba'])
        ->assertStatus(422)->assertJsonFragment(['Elige al paciente.']);
    $this->as($this->co->owner)->postJson('/api/loyalty/referrals', ['bonus_points' => 10])
        ->assertStatus(422)->assertJsonFragment(['Elige al paciente que recomendó.'])->assertJsonFragment(['Elige al paciente que llegó recomendado.']);
    $this->as($this->co->owner)->postJson('/api/loyalty/referrals', ['referrer_id' => $paciente->id, 'referred_id' => $paciente->id, 'bonus_points' => 10])
        ->assertStatus(422)->assertJsonFragment(['Elige dos pacientes distintos.']);
});
