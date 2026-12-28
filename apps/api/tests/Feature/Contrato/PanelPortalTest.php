<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->servicio = $this->servicePriced($this->co->tenant, 60, 'Pedicure');
    DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 60, 'online_booking' => true, 'requires_deposit' => false]);
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    $this->dia = $this->workday($this->co->tenant)->format('Y-m-d');
    $this->contrato = fn ($respuesta, string $esquema) => $this->assertContrato($respuesta->json(), 'portal', $esquema);
});

it('el inicio, el catálogo, los horarios y una cita reservada, confirmada, movida y cancelada siguen el contrato', function () {
    $this->setRules($this->co->tenant, ['booking.auto_confirm' => false]);
    $this->as($this->clienta);
    $consulta = ['service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id];

    $catalogo = $this->getJson('/api/portal/catalog')->assertOk();
    expect($catalogo->json('services'))->not->toBeEmpty()->and($catalogo->json('professionals'))->not->toBeEmpty();
    ($this->contrato)($catalogo, 'PortalCatalog');
    ($this->contrato)($this->getJson('/api/portal/availability?' . http_build_query($consulta + ['date' => $this->dia, 'professional_id' => $this->ana->id]))->assertOk(), 'PortalAvailability');
    ($this->contrato)($this->getJson('/api/portal/availability/days?' . http_build_query($consulta + ['from' => $this->dia]))->assertOk(), 'PortalDaysData');

    $cita = $this->postJson('/api/portal/appointments', $consulta + ['professional_id' => $this->ana->id, 'starts_at' => "{$this->dia}T10:00"])->assertCreated();
    ($this->contrato)($cita, 'PortalAppointment');
    $id = $cita->json('id');
    ($this->contrato)($this->postJson("/api/portal/appointments/{$id}/confirm")->assertOk(), 'PortalAppointment');
    ($this->contrato)($this->postJson("/api/portal/appointments/{$id}/reschedule", ['starts_at' => "{$this->dia}T15:00"])->assertOk(), 'PortalAppointment');

    $inicio = $this->getJson('/api/portal/overview')->assertOk();
    expect($inicio->json('appointments'))->toHaveCount(1);
    ($this->contrato)($inicio, 'PortalOverview');

    ($this->contrato)($this->postJson("/api/portal/appointments/{$id}/cancel", ['reason' => 'Me surgió un viaje'])->assertOk(), 'PortalAppointment');
});

it('el adelanto, los links de pago y la lista de espera siguen el contrato', function () {
    $this->setRules($this->co->tenant, ['booking.require_deposit' => true]);
    DB::table('services')->where('id', $this->servicio->id)->update(['requires_deposit' => true, 'deposit_type' => 'percent', 'deposit_value' => 30]);
    $this->as($this->clienta);

    $reserva = $this->postJson('/api/portal/appointments', ['service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'professional_id' => $this->ana->id, 'starts_at' => "{$this->dia}T10:00"])->assertStatus(202);
    ($this->contrato)($reserva, 'PortalDepositHold');

    $links = $this->getJson('/api/portal/payment-links')->assertOk();
    expect($links->json('links'))->toHaveCount(1);
    ($this->contrato)($links, 'PortalPaymentLinksData');
    ($this->contrato)($this->postJson("/api/portal/payment-links/{$reserva->json('deposit.id')}/cancel")->assertOk(), 'PortalPaymentLinksData');

    $entrada = $this->postJson('/api/portal/waitlist', ['service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'time_of_day' => 'morning', 'within_days' => 7])->assertCreated();
    ($this->contrato)($entrada, 'PortalWaitlistEntry');
    $lista = $this->getJson('/api/portal/waitlist')->assertOk()->json();
    expect($lista)->toHaveCount(1);
    foreach ($lista as $fila) {
        $this->assertContrato($fila, 'portal', 'PortalWaitlistEntry');
    }
    ($this->contrato)($this->deleteJson("/api/portal/waitlist/{$entrada->json('id')}")->assertOk(), 'PortalOk');
});

it('perfil, permisos, contraseña, privacidad, ayuda y dependientes siguen el contrato', function () {
    $this->setRules($this->co->tenant, ['dependents.enabled' => true]);
    $this->as($this->clienta);

    ($this->contrato)($this->putJson('/api/portal/profile', ['phone' => '987654321', 'birth_date' => '1990-05-04', 'district' => 'Miraflores'])->assertOk(), 'PortalProfileData');
    ($this->contrato)($this->putJson('/api/portal/consents', ['email' => true, 'whatsapp' => false])->assertOk(), 'PortalConsentsData');
    ($this->contrato)($this->getJson('/api/portal/privacy')->assertOk(), 'PortalPrivacyData');
    ($this->contrato)($this->postJson('/api/portal/privacy/accept')->assertOk(), 'PortalPrivacyAccepted');
    ($this->contrato)($this->getJson('/api/portal/help')->assertOk(), 'PortalHelpData');

    $mascota = $this->postJson('/api/portal/dependents', ['name' => 'Coco', 'species' => 'Perro'])->assertCreated();
    ($this->contrato)($mascota, 'PortalDependent');
    $dependientes = $this->getJson('/api/portal/dependents')->assertOk();
    expect($dependientes->json('items'))->toHaveCount(1);
    ($this->contrato)($dependientes, 'PortalDependentsData');
    ($this->contrato)($this->getJson('/api/portal/overview')->assertOk(), 'PortalOverview');

    ($this->contrato)($this->putJson('/api/portal/password', ['current_password' => 'clave-de-prueba-123', 'password' => 'Otra-Clave-Segura-2026', 'password_confirmation' => 'Otra-Clave-Segura-2026'])->assertOk(), 'PortalMessage');
});

it('paquetes, membresías, beneficios y la tienda siguen el contrato', function () {
    $paquete = $this->as($this->co->owner)->postJson('/api/package-plans', [
        'name' => 'Cuatro pedicures', 'price' => 200, 'validity_days' => 90,
        'booking_mode' => 'free', 'frequency' => 'weekly', 'professional_mode' => 'any',
        'late_policy' => 'lose', 'refund_policy' => 'unused_normal', 'sell_online' => true,
        'items' => [['service_id' => $this->servicio->id, 'sessions' => 4]],
    ])->assertCreated()->json();
    $plan = $this->postJson('/api/membership-plans', [
        'name' => 'Plan Bienestar', 'price' => 100, 'billing_period' => 'monthly',
        'discount_percent' => 10, 'discount_scope' => 'services',
        'items' => [['service_id' => $this->servicio->id, 'sessions' => 2]],
    ])->assertCreated()->json();
    foreach ([['type' => 'package', 'id' => $paquete['id']], ['type' => 'membership', 'id' => $plan['id']]] as $item) {
        $venta = $this->sell($this->co, [$item], ['customer_id' => $this->clienta->id]);
        $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => $venta['total']])->assertOk();
    }
    $this->postJson('/api/loyalty/points/adjust', ['customer_id' => $this->clienta->id, 'type' => 'earn', 'points' => 40, 'reason' => 'Bienvenida'])->assertOk();
    $this->postJson('/api/loyalty/gift-cards', ['reason' => 'Motivo de prueba', 'initial_amount' => 50, 'recipient_customer_id' => $this->clienta->id])->assertOk();

    $this->as($this->clienta);
    $paquetes = $this->getJson('/api/portal/packages')->assertOk();
    expect($paquetes->json('packages'))->toHaveCount(1);
    ($this->contrato)($paquetes, 'PortalPackagesData');
    $membresias = $this->getJson('/api/portal/memberships')->assertOk();
    expect($membresias->json('memberships'))->toHaveCount(1);
    ($this->contrato)($membresias, 'PortalMembershipsData');
    $beneficios = $this->getJson('/api/portal/benefits')->assertOk();
    expect($beneficios->json('purchases'))->toHaveCount(2)->and($beneficios->json('points'))->not->toBeNull()->and($beneficios->json('gift_cards'))->toHaveCount(1);
    ($this->contrato)($beneficios, 'PortalBenefitsData');

    $tienda = $this->getJson('/api/portal/shop')->assertOk();
    expect($tienda->json('packages'))->toHaveCount(1);
    ($this->contrato)($tienda, 'ShopData');
    ($this->contrato)($this->postJson("/api/portal/shop/packages/{$paquete['id']}", ['branch_id' => $this->co->branch->id])->assertCreated(), 'ShopPurchase');
    ($this->contrato)($this->postJson("/api/portal/shop/packages/{$paquete['id']}", ['branch_id' => $this->co->branch->id])->assertOk(), 'ShopPurchase');
});

it('presupuestos y clases del portal siguen el contrato', function () {
    $crear = function () {
        $this->as($this->co->owner)->postJson('/api/quotes', [
            'customer_id' => $this->clienta->id, 'branch_id' => $this->co->branch->id, 'title' => 'Plan de pies', 'status' => 'sent',
            'items' => [['item_type' => 'service', 'reference_id' => $this->servicio->id, 'description' => 'Pedicure', 'quantity' => 2, 'unit_price' => 60]],
        ])->assertOk();

        return DB::table('quotes')->where('tenant_id', $this->co->tenant->id)->orderByDesc('code')->value('id');
    };
    $uno = $crear();
    $dos = $crear();

    $yoga = $this->servicePriced($this->co->tenant, 35, 'Yoga');
    DB::table('services')->where('id', $yoga->id)->update(['kind' => 'group', 'capacity' => 3, 'duration_minutes' => 60, 'online_booking' => true]);
    $sala = (string) Str::uuid();
    DB::table('rooms')->insert(['id' => $sala, 'tenant_id' => $this->co->tenant->id, 'branch_id' => $this->co->branch->id, 'name' => 'Sala principal', 'kind' => 'room', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $clase = $this->as($this->co->owner)->postJson('/api/classes', [
        'service_id' => $yoga->id, 'professional_id' => $this->ana->id, 'branch_id' => $this->co->branch->id,
        'room_id' => $sala, 'date' => $this->workday($this->co->tenant)->addDay()->format('Y-m-d'), 'time' => '18:00',
    ])->assertCreated()->json('class');

    $this->as($this->clienta);
    $presupuestos = $this->getJson('/api/portal/quotes')->assertOk();
    expect($presupuestos->json('quotes'))->toHaveCount(2);
    ($this->contrato)($presupuestos, 'PortalQuotesData');
    ($this->contrato)($this->postJson("/api/portal/quotes/{$uno}/accept")->assertOk(), 'PortalQuotesData');
    ($this->contrato)($this->postJson("/api/portal/quotes/{$dos}/reject", ['reason' => 'Por ahora no'])->assertOk(), 'PortalQuotesData');

    ($this->contrato)($this->getJson('/api/portal/classes')->assertOk(), 'PortalClassesData');
    ($this->contrato)($this->postJson("/api/portal/classes/{$clase['id']}/enroll")->assertCreated(), 'PortalClassEnrolled');
    $clases = $this->getJson('/api/portal/classes')->assertOk();
    expect($clases->json('mine'))->toHaveCount(1);
    ($this->contrato)($clases, 'PortalClassesData');
    ($this->contrato)($this->postJson("/api/portal/classes/{$clase['id']}/leave")->assertOk(), 'PortalMessage');
});

it('el contrato del portal está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/portal.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
