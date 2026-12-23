<?php

use App\Support\Cash;
use App\Support\Invoicing;
use App\Support\Messaging;
use App\Support\PlatformReports;
use App\Support\Subscriptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company();
});

it('solo la administración dice si el dinero de una devolución salió', function () {
    $servicio = $this->servicePriced($this->co->tenant, 100, 'Masaje');
    $venta = $this->sell($this->co, [['type' => 'service', 'id' => $servicio->id]], ['customer_id' => $this->customer($this->co->tenant)->id]);
    $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => 100])->assertOk();
    DB::table('gateway_refunds')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'sale_id' => $venta['id'], 'operation_id' => (string) Str::uuid(),
        'payment_id' => DB::table('payments')->where('sale_id', $venta['id'])->value('id'), 'provider' => 'culqi', 'amount' => 10, 'status' => 'uncertain',
        'payload' => json_encode(['amount' => 10, 'method' => 'gateway', 'reason' => 'Prueba']), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $gerente = $this->staff($this->co, 'manager');

    $this->as($gerente)->getJson("/api/sales/{$venta['id']}")->assertOk()->assertJsonPath('refund_open.can_finish', true)->assertJsonPath('refund_open.can_confirm', false);
    $this->as($gerente)->postJson("/api/sales/{$venta['id']}/refunds/finish", ['gone' => true])->assertForbidden();
    expect(DB::table('gateway_refunds')->where('sale_id', $venta['id'])->value('status'))->toBe('uncertain');
    $this->as($this->co->owner)->getJson("/api/sales/{$venta['id']}")->assertOk()->assertJsonPath('refund_open.can_confirm', true);
});

it('un próximo número escrito de más se corrige mientras no se emita ninguno', function () {
    $id = $this->co->tenant->id;
    expect(Invoicing::startNumber($id, 'boleta', 'B001', 5000))->toBe(['before' => 1, 'after' => 5000])
        ->and(Invoicing::startNumber($id, 'boleta', 'B001', 500))->toBe(['before' => 5000, 'after' => 500]);
});

it('los mensajes que nombran el portal traen su enlace', function (string $kind) {
    $mensaje = Messaging::queue($this->co->tenant, $kind, $this->customer($this->co->tenant), ['Servicio' => 'Corte', 'Fecha' => 'hoy', 'Hora' => '10', 'Sede' => 'Centro', 'Detalle' => '', 'Control' => 'control'], ['force' => true]);

    expect(Messaging::KINDS[$kind]['body'])->toContain('[Portal]')
        ->and(Messaging::KINDS[$kind]['vars'])->not->toContain('Portal')
        ->and($mensaje->body)->toContain(Messaging::portalUrl())->not->toContain('[Portal]');
})->with(['appointment_released', 'class_cancelled', 'waitlist_slot', 'recall_due']);

it('al cobrar en efectivo se dice quién abrió la caja', function () {
    $this->openCash($this->co);

    expect(Cash::choices($this->co->tenant->id, $this->co->branch->id))->toHaveCount(1)
        ->and(Cash::choices($this->co->tenant->id, $this->co->branch->id)[0]['opened_by_name'])->toBe(\App\Support\Person::name($this->co->owner));
});

it('la dueña recibe un aviso cuando la plataforma le cambia el plan, y no si queda igual', function () {
    $admin = \App\Models\User::forceCreate([
        'id' => (string) Str::uuid(), 'first_name' => 'Ana', 'last_name' => 'Consola', 'email' => 'dec.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
    $avisos = fn () => DB::table('user_notifications')->where('user_id', $this->co->owner->id)->where('type', 'plan.changed_by_platform')->count();
    $actual = Subscriptions::latest($this->co->tenant->id)->plan_id;
    $this->as($admin)->putJson("/api/tenants/{$this->co->tenant->id}/plan", ['plan_id' => $actual])->assertOk();
    expect($avisos())->toBe(0);

    $otro = $actual === self::PLAN_EMPRESARIAL ? self::PLAN_PROFESIONAL : self::PLAN_EMPRESARIAL;
    $this->as($admin)->putJson("/api/tenants/{$this->co->tenant->id}/plan", ['plan_id' => $otro])->assertOk();
    expect($avisos())->toBe(1);
});

it('una prueba dada de baja sin pagar cuenta en la conversión', function () {
    $medir = fn () => (new ReflectionMethod(PlatformReports::class, 'conversions'))->invoke((new ReflectionClass(PlatformReports::class))->newInstanceWithoutConstructor(), now()->subDay(), now()->addDay())['ended'];
    $antes = $medir();
    Subscriptions::latest($this->co->tenant->id)->update(['status' => 'canceled', 'trial_ends_at' => now()->addDays(5), 'canceled_at' => now()->subHour()]);

    expect($medir())->toBe($antes + 1);
});
