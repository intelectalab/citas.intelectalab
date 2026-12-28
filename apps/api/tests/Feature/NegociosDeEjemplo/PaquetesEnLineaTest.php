<?php

use App\Support\Microsite;
use App\Support\PackageSales;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../Micrositio/ayudas.php';

beforeEach(function () {
    $this->co = $this->company();
    $this->servicio = $this->servicePriced($this->co->tenant, 50, 'Masaje de prueba');
    $this->professional($this->co, 'Ana Prueba');
    $this->clienta = $this->customer($this->co->tenant);
    $this->crear = fn (array $datos = []) => $this->as($this->co->owner)->postJson('/api/package-plans', $datos + [
        'name' => 'Cuatro masajes', 'price' => 160, 'validity_days' => 90, 'booking_mode' => 'free', 'frequency' => 'weekly', 'professional_mode' => 'any',
        'late_policy' => 'lose', 'refund_policy' => 'unused_normal', 'sell_online' => true, 'items' => [['service_id' => $this->servicio->id, 'sessions' => 4]],
    ])->assertCreated()->json();
    encenderMicrositio($this->co);
    Microsite::save(negocio($this->co), ['sections' => [['key' => 'packages', 'on' => true]]]);
    $this->sitio = function () {
        app('auth')->forgetGuards();

        return $this->getJson("/api/public/booking/{$this->co->tenant->slug}/site")->assertOk()->json();
    };
    $this->comprar = fn (array $plan, array $datos = []) => $this->as($this->clienta)->postJson("/api/portal/shop/packages/{$plan['id']}", $datos + ['branch_id' => $this->co->branch->id]);
});

it('muestra en el micrositio los mismos paquetes que se compran en el portal', function () {
    $plan = ($this->crear)();
    ($this->crear)(['name' => 'Solo en la sede', 'sell_online' => false]);
    $sitio = ($this->sitio)();
    $this->assertContrato($sitio, 'micrositio', 'PublicSite');
    $tienda = $this->as($this->clienta)->getJson('/api/portal/shop')->assertOk()->json('packages');

    expect($sitio['sections'])->toContain('packages')->and(array_column($sitio['packages'], 'id'))->toBe([$plan['id']])->and(array_column($tienda, 'id'))->toBe([$plan['id']])
        ->and((float) $sitio['packages'][0]['price'])->toBe(160.0)->and((float) $sitio['packages'][0]['savings'])->toBe(40.0)
        ->and($sitio['packages'][0]['items'])->toBe([['name' => 'Masaje de prueba', 'sessions' => 4]]);
});

it('no los muestra si la sección está apagada o el plan no los incluye', function () {
    ($this->crear)();
    Microsite::save(negocio($this->co), ['sections' => [['key' => 'packages', 'on' => false]]]);
    expect(($this->sitio)()['packages'])->toBe([]);

    Microsite::save(negocio($this->co), ['sections' => [['key' => 'packages', 'on' => true]]]);
    DB::table('tenants')->where('id', $this->co->tenant->id)->update(['modules_off' => json_encode(['packages'])]);
    Microsite::forget($this->co->tenant->id);
    expect(($this->sitio)()['packages'])->toBe([]);
    $this->as($this->clienta)->getJson('/api/portal/shop')->assertForbidden();
});

it('un cambio de precio se ve al momento en la página', function () {
    $plan = ($this->crear)();
    expect((float) ($this->sitio)()['packages'][0]['price'])->toBe(160.0);
    $this->as($this->co->owner)->putJson("/api/package-plans/{$plan['id']}", [
        'name' => 'Cuatro masajes', 'price' => 150, 'validity_days' => 90, 'booking_mode' => 'free', 'frequency' => 'weekly', 'professional_mode' => 'any',
        'late_policy' => 'lose', 'refund_policy' => 'unused_normal', 'sell_online' => true, 'items' => [['service_id' => $this->servicio->id, 'sessions' => 4]],
    ])->assertOk();
    expect((float) ($this->sitio)()['packages'][0]['price'])->toBe(150.0);
});

it('el precio lo pone el servidor aunque el navegador mande otro', function () {
    $plan = ($this->crear)();
    ($this->comprar)($plan, ['price' => 1, 'amount' => 1, 'total' => 1])->assertCreated();
    expect((float) DB::table('sales')->where('notes', PackageSales::ONLINE_NOTE)->value('total'))->toBe(160.0);
});

it('comprar dos veces seguidas devuelve el mismo pago', function () {
    $plan = ($this->crear)();
    $uno = ($this->comprar)($plan)->assertCreated()->json();
    $dos = ($this->comprar)($plan)->assertOk()->json();
    expect($dos['token'])->toBe($uno['token'])->and($dos['reused'])->toBeTrue()->and(DB::table('sales')->where('notes', PackageSales::ONLINE_NOTE)->count())->toBe(1);
});

it('pagado al instante, repetir el toque no compra otro y más tarde sí se puede', function () {
    $plan = ($this->crear)();
    ($this->comprar)($plan)->assertCreated();
    DB::table('payment_links')->where('customer_id', $this->clienta->id)->update(['status' => 'paid']);
    DB::table('sales')->where('customer_id', $this->clienta->id)->update(['status' => 'paid', 'paid' => 160, 'balance' => 0]);
    ($this->comprar)($plan)->assertOk()->assertJsonPath('paid', true)->assertJsonPath('token', null);
    expect(DB::table('sales')->where('customer_id', $this->clienta->id)->count())->toBe(1);

    $this->travel(2)->minutes();
    ($this->comprar)($plan)->assertCreated();
    expect(DB::table('sales')->where('customer_id', $this->clienta->id)->count())->toBe(2);
});

it('si cambia el cupón, la sede o el precio, anula el pago anterior y empieza otro', function () {
    $plan = ($this->crear)();
    $uno = ($this->comprar)($plan)->assertCreated()->json('token');
    DB::table('package_plans')->where('id', $plan['id'])->update(['price' => 150]);
    $dos = ($this->comprar)($plan)->assertCreated()->json('token');
    expect($dos)->not->toBe($uno)->and(DB::table('payment_links')->where('token', $uno)->value('status'))->toBe('cancelled')
        ->and(DB::table('sales')->where('notes', PackageSales::ONLINE_NOTE)->where('status', 'pending')->pluck('total')->map(fn ($v) => (float) $v)->all())->toBe([150.0]);

    $otra = $this->branch($this->co, 'Sede Norte');
    ($this->comprar)($plan, ['branch_id' => $otra->id]);
    expect(DB::table('sales')->where('notes', PackageSales::ONLINE_NOTE)->where('status', 'pending')->count())->toBe(1);
});

it('mientras el banco confirma un pago, no empieza otro', function () {
    $plan = ($this->crear)();
    $uno = ($this->comprar)($plan)->assertCreated()->json('token');
    DB::table('payment_links')->where('token', $uno)->update(['status' => 'confirming']);
    DB::table('package_plans')->where('id', $plan['id'])->update(['price' => 150]);
    expect(($this->comprar)($plan)->assertOk()->json('token'))->toBe($uno);
});

it('no vende el paquete de otra empresa', function () {
    $plan = ($this->crear)();
    $otra = $this->company();
    $this->as($this->customer($otra->tenant))->postJson("/api/portal/shop/packages/{$plan['id']}", ['branch_id' => $otra->branch->id])->assertNotFound();
});
