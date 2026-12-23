<?php

use App\Models\Subscription;
use App\Models\User;
use App\Support\Addons;
use App\Support\ChargeLock;
use App\Support\Dunning;
use App\Support\PaymentLinks;
use App\Support\Payments\MercadoPagoPaymentProvider;
use App\Support\Payments\NiubizPaymentProvider;
use App\Support\PlanBilling;
use App\Support\PlanTransfers;
use App\Support\Subscriptions;
use App\Support\TenantKeys;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->co = $this->company(['plan' => self::PLAN_ESENCIAL]);
    $this->sub = function (array $cambios = []): Subscription {
        Subscriptions::forget($this->co->tenant->id);
        $sub = Subscriptions::latest($this->co->tenant->id);
        $cambios && $sub->update($cambios);

        return $sub->fresh('plan');
    };
    $this->conTarjeta = fn (string $last4 = '4242', array $extra = []) => ($this->sub)($extra + [
        'status' => 'active', 'trial_ends_at' => null, 'billing_cycle' => 'monthly', 'starts_at' => now()->subDays(20), 'ends_at' => now()->addDays(10),
        'external_provider' => 'simulated', 'external_subscription_id' => 'sim_card', 'card_status' => 'authorized', 'card_brand' => 'visa', 'card_last4' => $last4, 'card_authorized_at' => now(),
    ]);
    $this->pagos = fn () => DB::table('plan_payments')->where('tenant_id', $this->co->tenant->id)->count();
});

it('si el cobro falla al activar otro plan, la empresa se queda con el plan que tenía', function () {
    ($this->conTarjeta)(PlanBilling::SIMULATED_NO_FUNDS);

    $this->as($this->co->owner)->postJson('/api/billing/activate', ['plan_id' => self::PLAN_PROFESIONAL, 'billing_cycle' => 'monthly'])->assertStatus(422);

    expect(($this->sub)()->plan_id)->toBe(self::PLAN_ESENCIAL);
});

it('mientras hay un cobro en curso no empieza otro', function () {
    $sub = ($this->conTarjeta)('4242', ['ends_at' => now()->subHours(2)]);
    $candado = Cache::lock(TenantKeys::for($sub->tenant_id, 'cobro', "plan:{$sub->id}"), 30);
    $candado->get();

    $this->as($this->co->owner)->postJson('/api/billing/activate')->assertStatus(422)->assertJsonPath('errors.plan.0', ChargeLock::BUSY);
    expect(Dunning::retryNow($sub, $this->co->owner)['message'])->toBe(ChargeLock::BUSY);
    Dunning::process($sub);
    expect(fn () => Addons::contract($sub, (string) Str::uuid(), 1, $this->co->owner))->toThrow(ValidationException::class, ChargeLock::BUSY)
        ->and(($this->pagos)())->toBe(0);

    $candado->release();
    Dunning::process($sub);
    expect(($this->pagos)())->toBe(1);
});

it('el candado se suelta aunque el cobro falle', function () {
    try {
        ChargeLock::attempt('t-1', 'prueba', fn () => throw new RuntimeException('se cayó'));
    } catch (RuntimeException) {
    }

    expect(ChargeLock::attempt('t-1', 'prueba', fn () => 'libre'))->toBe('libre');
});

it('un pago del plan ya registrado no se registra otra vez', function () {
    $sub = ($this->conTarjeta)();
    $resultado = PlanBilling::chargeSaved($sub, 'cycle');
    $fila = DB::table('plan_payments')->where('id', $resultado['payment_id'])->first();
    $facturas = DB::table('subscription_invoices')->where('subscription_id', $sub->id)->count();
    $fin = ($this->sub)()->ends_at;

    (new ReflectionMethod(PlanBilling::class, 'paid'))->invoke(null, $sub, (object) (['status' => 'pending'] + (array) $fila), 'repetido');

    expect(DB::table('subscription_invoices')->where('subscription_id', $sub->id)->count())->toBe($facturas)
        ->and(($this->sub)()->ends_at->equalTo($fin))->toBeTrue();
});

it('una transferencia se aprueba o se rechaza una sola vez', function () {
    PlanTransfers::save(['enabled' => true, 'review_text' => '1 día hábil', 'accounts' => [['id' => 'bcp', 'type' => 'bank', 'bank' => 'BCP', 'holder' => 'Plataforma', 'account_number' => '123', 'currency' => 'PEN']]]);
    $this->as($this->co->owner)->postJson('/api/billing/transfer', ['billing_cycle' => 'yearly', 'method_id' => 'bcp', 'operation_number' => '999', 'paid_on' => now()->toDateString(), 'voucher' => 'data:image/png;base64,' . base64_encode("\x89PNG\r\n\x1a\nimagen")])->assertOk();
    $id = DB::table('plan_payments')->where('tenant_id', $this->co->tenant->id)->value('id');
    $revisor = User::find($this->co->owner->id);

    PlanTransfers::approve($id, $revisor);
    expect(fn () => PlanTransfers::approve($id, $revisor))->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class)
        ->and(fn () => PlanTransfers::reject($id, $revisor, 'No'))->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class)
        ->and(DB::table('plan_payments')->where('id', $id)->value('status'))->toBe('paid');
});

it('un aviso repetido de la pasarela no devuelve un pago bueno', function () {
    $this->openCash($this->co);
    $servicio = $this->servicePriced($this->co->tenant, 118, 'Corte');
    $venta = $this->sell($this->co, [['type' => 'service', 'id' => $servicio->id]], ['customer_id' => $this->customer($this->co->tenant)->id]);
    DB::table('payment_links')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'token' => 'tok-repetido', 'purpose' => 'sale', 'status' => 'pending', 'amount' => $venta['total'], 'description' => 'Venta', 'sale_id' => $venta['id'], 'provider' => 'simulated', 'external_id' => 'ref-1', 'expires_at' => now()->addDay(), 'created_by' => $this->co->owner->id]);
    $aviso = ['event_id' => 'evt-1', 'type' => 'payment.approved', 'reference' => 'ref-1', 'amount' => $venta['total']];
    $orden = [];
    DB::listen(function ($consulta) use (&$orden) {
        str_contains($consulta->sql, '"payment_links"') && str_contains($consulta->sql, 'for update') && $orden[] = 'candado';
        str_contains($consulta->sql, 'select exists') && str_contains($consulta->sql, '"payment_events"') && $orden[] = 'repetido';
    });

    expect(PaymentLinks::handle('simulated', $aviso, $this->co->tenant->id)['status'])->toBe('paid')
        ->and(array_slice($orden, 0, 2))->toBe(['candado', 'repetido'])
        ->and(PaymentLinks::handle('simulated', $aviso, $this->co->tenant->id)['status'])->toBe('duplicate')
        ->and(DB::table('payment_events')->where('event_id', 'evt-1')->pluck('status')->all())->toBe(['processed']);
});

it('si la pasarela no acepta las llaves nuevas, la que ya estaba conectada no se borra', function () {
    DB::table('tenant_integrations')->where('tenant_id', $this->co->tenant->id)->where('kind', 'payments')->delete();
    DB::table('tenant_integrations')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'kind' => 'payments', 'provider' => 'simulated', 'mode' => 'simulated', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

    $this->as($this->co->owner)->putJson('/api/integrations/payments', ['provider' => 'culqi', 'public_key' => 'mal', 'secret_key' => 'mal'])->assertStatus(422);

    expect(DB::table('tenant_integrations')->where('tenant_id', $this->co->tenant->id)->where('kind', 'payments')->pluck('provider')->all())->toBe(['simulated']);
});

it('los números de compra de Niubiz del mismo segundo cambian', function () {
    $this->freezeTime();
    $numeros = collect(range(1, 40))->map(fn () => NiubizPaymentProvider::purchaseNumber());

    expect($numeros->unique()->count())->toBeGreaterThan(1)->and($numeros->every(fn ($n) => preg_match('/^\d{12}$/', $n) === 1))->toBeTrue();
});

it('una devolución parcial sin el detalle del cobro no se convierte en devolución total', function () {
    Http::fake(['*/v1/orders/ORD1/refund' => Http::response([], 201), '*/v1/orders/ORD1' => Http::response(['id' => 'ORD1', 'total_paid_amount' => '100.00', 'transactions' => []])]);
    $proveedor = new MercadoPagoPaymentProvider((object) ['credentials' => Crypt::encryptString(json_encode(['secret_key' => 'TEST-x'])), 'settings' => null]);

    expect($proveedor->refund((object) ['external_reference' => 'ORD1'], 30.0)['ok'])->toBeFalse();
    Http::assertNotSent(fn ($pedido) => str_contains($pedido->url(), '/refund'));
});
