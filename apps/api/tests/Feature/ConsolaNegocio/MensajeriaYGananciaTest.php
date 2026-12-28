<?php

use App\Models\PlatformSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Saldo/helpers.php';
require_once __DIR__ . '/../Contrato/plataforma-helpers.php';

function gananciaCargo(string $tenantId, string $status, string $price, string $cost, array $extra = []): void
{
    DB::table('message_charges')->insert($extra + [
        'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'channel' => 'email', 'category' => 'marketing', 'status' => $status,
        'unit_price' => $price, 'unit_cost' => $cost, 'created_at' => now(), 'settled_at' => now(),
    ]);
}

beforeEach(function () {
    $this->a = $this->company(['name' => 'Alma Spa']);
    $this->b = $this->company(['name' => 'Barbería Norte']);
});

it('lo cobrado, el costo y la ganancia suman igual que los cargos', function () {
    for ($i = 0; $i < 7; $i++) {
        gananciaCargo($this->a->tenant->id, 'charged', '0.0500', '0.003700');
    }
    gananciaCargo($this->b->tenant->id, 'charged', '0.0700', '0.003700');
    gananciaCargo($this->b->tenant->id, 'included', '0', '0.003700');
    gananciaCargo($this->b->tenant->id, 'reserved', '0.0700', '0.003700', ['settled_at' => null]);
    gananciaCargo($this->b->tenant->id, 'released', '0.0700', '0.003700');
    gananciaCargo($this->b->tenant->id, 'external', '0', '0.003700');
    gananciaCargo($this->b->tenant->id, 'charged', '0.0700', '0.003700', ['shadow' => true]);
    gananciaCargo($this->a->tenant->id, 'charged', '9.0000', '1.000000', ['settled_at' => now()->subYears(2)]);
    gananciaCargo($this->a->tenant->id, 'external', '0', '0.250000', ['channel' => 'whatsapp']);
    saldoCredit($this->a->tenant->id, '30');

    $this->as(ctAdminPlataforma());
    $data = $this->getJson('/api/admin/message-margin')->assertOk()->json();
    $this->assertContrato($data, 'saldo', 'MessageMargin');
    $real = DB::table('message_charges')->where('status', 'charged')->where('shadow', false)->where('channel', 'email')->where('settled_at', '>=', now()->subMonth())->selectRaw('sum(unit_price) as price, sum(unit_cost) as cost')->first();

    expect(bccomp($data['charged'], (string) $real->price, 6))->toBe(0)
        ->and(bccomp($data['cost'], (string) $real->cost, 6))->toBe(0)
        ->and(round((float) $data['margin_net'], 5))->toBe(round((float) $real->price / 1.18 - (float) $real->cost, 5))
        ->and($data['sent'])->toBe(8)
        ->and($data['included'])->toBe(1)
        ->and(bccomp($data['included_cost'], '0.0037', 6))->toBe(0)
        ->and(bccomp($data['liability'], '30', 4))->toBe(0)
        ->and(array_sum(array_map(floatval(...), array_column($data['by_tenant'], 'charged'))))->toEqualWithDelta((float) $data['charged'], 0.000001)
        ->and(end($data['by_month'])['charged'])->toBe($data['charged'])
        ->and($data['whatsapp']['sent'])->toBe(1)
        ->and(bccomp($data['whatsapp']['approx_cost'], '0.25', 6))->toBe(0);

    $this->get('/api/admin/message-margin/export')->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
});

it('el complemento de campañas muestra quién lo tiene y a quién ofrecerlo', function () {
    PlatformSetting::put(['addon_offer' => ['min_inactive' => 1]]);
    $addon = DB::table('saas_addons')->where('code', 'crece')->first();
    DB::table('tenant_addons')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->a->tenant->id, 'addon_id' => $addon->id, 'quantity' => 1, 'monthly_price' => 29, 'status' => 'active', 'since' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $this->as(ctAdminPlataforma());
    $data = $this->getJson('/api/admin/message-margin')->assertOk()->json('addon');
    expect($data['items'])->toHaveCount(1)->and($data['items'][0]['name'])->toBe('Alma Spa')->and($data['monthly'])->toBe('29.00')->and($data['joined'])->toBe(1)->and($data['left'])->toBe(0);
});

it('solo la administración ve la ganancia', function () {
    $this->as(ctAdminPlataforma('soporte'));
    $this->getJson('/api/admin/message-margin')->assertForbidden();
    $this->as($this->a->owner);
    $this->getJson('/api/admin/message-margin')->assertForbidden();
    $this->as(ctAdminPlataforma());
    $this->getJson('/api/admin/message-margin?from=2026-05-02&to=2026-05-01')->assertStatus(422);
});
