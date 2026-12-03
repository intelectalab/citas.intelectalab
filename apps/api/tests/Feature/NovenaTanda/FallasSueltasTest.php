<?php

use App\Support\Invoicing;
use App\Support\Messaging;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
});

describe('presupuestos', function () {
    beforeEach(function () {
        $this->clienta = $this->customer($this->co->tenant, 'Paciente', 'Sedes');
        $this->servicio = $this->servicePriced($this->co->tenant, 100, 'Limpieza');
        $this->sedeDos = $this->branch($this->co, 'Sede Norte');
        $this->ana = $this->professional($this->co, 'Ana Centro');
        $this->beto = $this->professional($this->co, 'Beto Norte', 0, $this->sedeDos);

        $this->guardar = fn (string $sede, string $profesional) => $this->as($this->co->owner)->postJson('/api/quotes', [
            'customer_id' => $this->clienta->id, 'branch_id' => $sede, 'professional_id' => $profesional, 'title' => 'Plan',
            'items' => [['item_type' => 'service', 'reference_id' => $this->servicio->id, 'description' => 'Limpieza', 'quantity' => 1, 'unit_price' => 100]],
        ]);
    });

    it('no deja guardar un presupuesto con un profesional que no atiende en esa sede', function () {
        ($this->guardar)($this->co->branch->id, $this->beto->id)->assertStatus(422)->assertJsonValidationErrors('professional_id');
        ($this->guardar)($this->sedeDos->id, $this->beto->id)->assertOk();
    });

    it('la pantalla recibe en qué sedes atiende cada profesional y ya no la lista de clientes', function () {
        $datos = $this->as($this->co->owner)->getJson('/api/quotes')->assertOk()->json();
        $beto = collect($datos['professionals'])->firstWhere('id', $this->beto->id);

        expect($datos)->not->toHaveKey('customers')
            ->and($beto['branch_ids'])->toBe([$this->sedeDos->id]);
    });
});

describe('comprobantes simulados', function () {
    it('sin facturador conectado el comprobante dice que es de prueba y no se envió a SUNAT', function () {
        $this->openCash($this->co);
        $servicio = $this->servicePriced($this->co->tenant, 118, 'Limpieza');
        $venta = $this->sell($this->co, [['type' => 'service', 'id' => $servicio->id]]);
        $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => 118, 'doc_type' => 'boleta'])->assertOk();

        $boleta = DB::table('invoices')->where('sale_id', $venta['id'])->first();
        $texto = Invoicing::stateLabel($boleta);

        expect((bool) $boleta->simulated)->toBeTrue()
            ->and($texto)->toContain('no se envió a SUNAT')
            ->and($texto)->not->toContain('Aceptado')
            ->and(Invoicing::present($boleta)['state_label'])->toBe($texto);
    });

    it('el correo del comprobante avisa que es de prueba', function () {
        DB::table('tenant_integrations')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'kind' => 'email', 'provider' => 'simulated', 'mode' => 'simulated',
            'settings' => json_encode(['from_address' => 'citas@empresa.test', 'from_name' => 'Empresa']), 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->openCash($this->co);
        $clienta = $this->customer($this->co->tenant, 'Rosa', 'Correo');
        DB::table('customers')->where('id', $clienta->id)->update(['email' => 'rosa@cliente.test']);
        $servicio = $this->servicePriced($this->co->tenant, 50, 'Corte');
        $venta = $this->sell($this->co, [['type' => 'service', 'id' => $servicio->id]], ['customer_id' => $clienta->id]);
        $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => 50, 'doc_type' => 'boleta'])->assertOk();

        $mensaje = Messaging::receipt($this->co->tenant->fresh(), DB::table('sales')->where('id', $venta['id'])->first(), null, true);

        expect($mensaje)->not->toBeNull()
            ->and($mensaje->body)->toContain('no se envió a SUNAT');
    });
});

describe('direcciones que no existen', function () {
    it('responden «no encontrado» y no un error del servidor', function (string $direccion) {
        $this->as($this->co->owner)->getJson($direccion)->assertNotFound();
    })->with([
        'tablero de clientes' => '/api/customers/board',
        'ficha con texto' => '/api/customers/no-existe/profile',
        'servicio con texto' => '/api/services/texto/impact',
        'presupuesto con texto' => '/api/quotes/abc/pdf',
        'cita con texto' => '/api/appointments/hoy',
        'venta con texto' => '/api/sales/ultima',
    ]);

    it('un id con forma válida que no existe sigue siendo «no encontrado»', function () {
        $this->as($this->co->owner)->getJson('/api/customers/' . Str::uuid())->assertNotFound();
    });
});

describe('cancelar tarde desde el portal', function () {
    beforeEach(function () {
        $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Manicure');
        DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 60, 'online_booking' => true, 'requires_deposit' => false]);
        $this->ana = $this->professional($this->co, 'Ana Torres');
        $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
        $this->setRules($this->co->tenant, ['penalties.enabled' => true, 'cancel.late_fee_percent' => 25, 'cancel.window_hours' => 24]);
        $this->cita = $this->as($this->clienta)->postJson('/api/portal/appointments', [
            'service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'professional_id' => $this->ana->id,
            'starts_at' => $this->at($this->co->tenant, '10:00'),
        ])->assertCreated()->json('id');
        $this->inicio = Carbon::parse(DB::table('appointments')->where('id', $this->cita)->value('starts_at'));
    });

    it('con tiempo cancela sin cargo; dentro del plazo el portal la manda a la sede y la sede cobra la penalidad', function () {
        $this->as($this->clienta)->getJson('/api/portal/overview')->assertOk()->assertJsonPath('policies.late_fee_percent', 25);

        $this->travelTo($this->inicio->copy()->subHours(5));
        $this->as($this->clienta)->postJson("/api/portal/appointments/{$this->cita}/cancel")->assertForbidden()->assertJsonPath('code', 'POLICY');

        $this->as($this->co->owner)->postJson("/api/appointments/{$this->cita}/status", ['status' => 'cancelled', 'reason' => 'Llamó para cancelar', 'by_customer' => true])
            ->assertOk()->assertJsonPath('penalty.total', 20);
    });

    it('antes del plazo la clienta cancela en línea y no se le cobra nada', function () {
        $this->travelTo($this->inicio->copy()->subHours(30));
        $this->as($this->clienta)->postJson("/api/portal/appointments/{$this->cita}/cancel")->assertOk();

        expect(DB::table('sale_items')->where('appointment_id', $this->cita)->where('item_type', 'penalty')->exists())->toBeFalse();
    });
});
