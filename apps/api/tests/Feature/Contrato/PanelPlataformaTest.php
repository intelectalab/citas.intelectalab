<?php

use App\Support\EmailBounces;
use App\Support\PlanTransfers;
use App\Support\Subscriptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__ . '/plataforma-helpers.php';

beforeEach(function () {
    $this->co = $this->company(['plan' => self::PLAN_ESENCIAL]);
    $this->admin = ctAdminPlataforma();
    $this->as($this->admin);
});

it('el cobro de los planes, sus reglas, la oferta de baja y los medios de pago siguen el contrato', function () {
    $this->assertContrato($this->getJson('/api/admin/billing')->assertOk()->json(), 'plataforma', 'PlatformBilling');
    $this->assertContrato($this->putJson('/api/admin/billing', ['primary' => 'mercadopago'])->assertOk()->json(), 'plataforma', 'PlatformBilling');
    $this->assertContrato($this->postJson('/api/admin/billing/test', ['provider' => 'culqi'])->assertOk()->json(), 'plataforma', 'OkMessage');
    $this->assertContrato($this->putJson('/api/admin/billing/dunning', ['retry_days' => [0, 2], 'remind_days' => [1, 5], 'readonly_day' => 10, 'cancel_day' => 30])->assertOk()->json(), 'plataforma', 'PlatformBilling');
    $this->assertContrato($this->putJson('/api/admin/billing/cancel-offer', ['enabled' => true, 'percent' => 30, 'months' => 2, 'reasons' => ['price']])->assertOk()->json(), 'plataforma', 'PlatformBilling');

    $medios = $this->putJson('/api/admin/billing/methods', ['mercadopago' => true, 'transfer' => true, 'review_text' => '1 día hábil', 'accounts' => [['id' => 'bcp', 'type' => 'bank', 'bank' => 'BCP', 'holder' => 'Plataforma', 'account_number' => '123', 'currency' => 'PEN']]])->assertOk()->json();
    expect($medios['methods']['transfer']['accounts'])->not->toBeEmpty();
    $this->assertContrato($medios, 'plataforma', 'PlatformBilling');
});

it('las transferencias por revisar, confirmar y rechazar siguen el contrato', function () {
    PlanTransfers::save(['enabled' => true, 'review_text' => '1 día hábil', 'accounts' => [['id' => 'bcp', 'type' => 'bank', 'bank' => 'BCP', 'holder' => 'Plataforma', 'account_number' => '123', 'currency' => 'PEN']]]);
    $voucher = 'data:image/png;base64,' . base64_encode("\x89PNG\r\n\x1a\n" . 'imagen');
    $enviar = fn ($co) => $this->as($co->owner)->postJson('/api/billing/transfer', ['plan_id' => self::PLAN_ESENCIAL, 'billing_cycle' => 'yearly', 'method_id' => 'bcp', 'operation_number' => (string) random_int(1000, 9999), 'paid_on' => now()->toDateString(), 'voucher' => $voucher])->assertOk();
    $enviar($this->co);
    $otra = $this->company(['plan' => self::PLAN_ESENCIAL]);
    $enviar($otra);

    $lista = $this->as($this->admin)->getJson('/api/admin/billing/transfers')->assertOk()->json();
    expect($lista['transfers'])->toHaveCount(2);
    $this->assertContrato($lista, 'plataforma', 'TransferList');

    $this->assertContrato($this->postJson("/api/admin/billing/transfers/{$lista['transfers'][0]['id']}/approve")->assertOk()->json(), 'plataforma', 'TransferReviewed');
    $this->assertContrato($this->postJson("/api/admin/billing/transfers/{$lista['transfers'][1]['id']}/reject", ['reason' => 'No llegó el dinero'])->assertOk()->json(), 'plataforma', 'TransferReviewed');
    $this->assertContrato($this->getJson('/api/admin/billing/transfers?status=all')->assertOk()->json(), 'plataforma', 'TransferList');
});

it('los pagos vencidos y sus acciones siguen el contrato', function () {
    Subscriptions::latest($this->co->tenant->id)->update(['status' => 'active', 'trial_ends_at' => null, 'starts_at' => now()->subMonth()->subDays(4), 'ends_at' => now()->subDays(4)]);
    Subscriptions::forget($this->co->tenant->id);

    $lista = $this->getJson('/api/admin/billing/overdue')->assertOk()->json();
    expect($lista['overdue'])->not->toBeEmpty();
    $this->assertContrato($lista, 'plataforma', 'OverdueList');

    $id = $lista['overdue'][0]['subscription_id'];
    $recordar = $this->postJson("/api/admin/billing/overdue/{$id}/remind");
    $this->assertContrato($recordar->json(), 'plataforma', 'OverdueActionResult');
    $prorroga = $this->postJson("/api/admin/billing/overdue/{$id}/extend");
    $this->assertContrato($prorroga->json(), 'plataforma', 'OverdueActionResult');
    $this->assertContrato($this->getJson('/api/admin/billing/overdue')->assertOk()->json(), 'plataforma', 'OverdueList');
});

it('las bajas, el borrado de datos y el WhatsApp de los avisos siguen el contrato', function () {
    Subscriptions::latest($this->co->tenant->id)->update(['status' => 'active', 'trial_ends_at' => null, 'starts_at' => now()->subDays(10), 'ends_at' => now()->addDays(20)]);
    Subscriptions::forget($this->co->tenant->id);
    $this->as($this->co->owner)->postJson('/api/billing/cancel', ['reason' => 'price', 'details' => 'Está caro', 'confirm' => true])->assertOk();

    $bajas = $this->as($this->admin)->getJson('/api/admin/billing/cancellations')->assertOk()->json();
    expect($bajas['cancellations'])->not->toBeEmpty();
    $this->assertContrato($bajas, 'plataforma', 'CancellationList');

    $cancelada = $this->company(['plan' => self::PLAN_ESENCIAL]);
    Subscriptions::latest($cancelada->tenant->id)->update(['status' => 'canceled', 'canceled_at' => now()->subDays(80)]);
    Subscriptions::forget($cancelada->tenant->id);
    $borrado = $this->putJson('/api/admin/billing/retention', ['enabled' => true, 'days' => 90, 'warn_days' => [15, 7]])->assertOk()->json();
    $this->assertContrato($borrado, 'plataforma', 'DataRetention');
    $this->assertContrato($this->getJson('/api/admin/billing/retention')->assertOk()->json(), 'plataforma', 'DataRetention');

    $this->assertContrato($this->getJson('/api/admin/billing/whatsapp')->assertOk()->json(), 'plataforma', 'PlatformWhatsApp');
    $guardado = $this->putJson('/api/admin/billing/whatsapp', ['provider' => 'simulated', 'language' => 'es', 'templates' => ['overdue' => 'plan_vencido'], 'active' => true])->assertOk()->json();
    expect($guardado['saved'])->toBeTrue();
    $this->assertContrato($guardado, 'plataforma', 'PlatformWhatsApp');
    $this->assertContrato($this->postJson('/api/admin/billing/whatsapp/test')->assertOk()->json(), 'plataforma', 'OkMessage');
    $this->assertContrato($this->postJson('/api/admin/billing/whatsapp/templates/sync')->json(), 'plataforma', 'WhatsAppSyncResult');
    $this->assertContrato($this->deleteJson('/api/admin/billing/whatsapp')->assertOk()->json(), 'plataforma', 'PlatformWhatsApp');
});

it('los comprobantes de los planes y las monedas siguen el contrato', function () {
    $this->assertContrato($this->getJson('/api/admin/billing/invoicing')->assertOk()->json(), 'plataforma', 'PlanInvoicingConfig');
    $this->assertContrato($this->putJson('/api/admin/billing/invoicing', ['mode' => 'simulated', 'ruc' => '20601234567', 'legal_name' => 'Plataforma SAC', 'address' => 'Av. Larco 100', 'series' => ['boleta' => 'B001', 'factura' => 'F001']])->assertOk()->json(), 'plataforma', 'PlanInvoicingConfig');

    $this->assertContrato($this->getJson('/api/admin/currencies')->assertOk()->json(), 'plataforma', 'CurrencyList');
    $this->assertContrato($this->putJson('/api/admin/currencies/USD', ['is_active' => false])->assertOk()->json(), 'plataforma', 'CurrencyList');
    $this->assertContrato($this->putJson('/api/admin/currencies/USD', ['is_active' => true])->assertOk()->json(), 'plataforma', 'CurrencyList');
});

it('la salud de las empresas y los reportes de cada pestaña siguen el contrato', function () {
    $this->company(['plan' => self::PLAN_ESENCIAL, 'trial' => true]);

    $salud = $this->getJson('/api/admin/health')->assertOk()->json();
    expect($salud['rows'])->not->toBeEmpty();
    $this->assertContrato($salud, 'plataforma', 'HealthReport');

    $this->assertContrato($this->getJson('/api/admin/reports/summary')->assertOk()->json(), 'plataforma', 'ReportSummary');
    $esquemas = ['income' => 'ReportIncome', 'tenants' => 'ReportTenants', 'usage' => 'ReportUsage', 'metrics' => 'ReportMetrics'];
    foreach ($esquemas as $pestana => $esquema) {
        $reporte = $this->getJson("/api/admin/reports?tab={$pestana}&period=90")->assertOk()->json();
        expect($reporte['tab'])->toBe($pestana);
        $this->assertContrato($reporte, 'plataforma', 'PlatformReport');
        $this->assertContrato($reporte['data'], 'plataforma', $esquema);
    }
});

it('el correo de la plataforma y sus rebotes siguen el contrato', function () {
    $this->assertContrato($this->getJson('/api/admin/platform-mail')->assertOk()->json(), 'plataforma', 'PlatformMail');
    $guardado = $this->putJson('/api/admin/platform-mail', ['transport' => 'smtp', 'host' => 'mail.plataforma.test', 'port' => 465, 'security' => 'ssl', 'username' => 'avisos@plataforma.test', 'password' => 'clave-secreta', 'from_address' => 'avisos@plataforma.test', 'from_name' => 'Plataforma'])->assertOk()->json();
    expect($guardado['configured'])->toBeTrue();
    $this->assertContrato($guardado, 'plataforma', 'PlatformMail');

    EmailBounces::suppress(null, 'rebota@cliente.test', 'bounce', 'ses', 'Buzón lleno');
    $rebotes = $this->getJson('/api/admin/platform-mail/bounces')->assertOk()->json();
    expect($rebotes['items'])->not->toBeEmpty();
    $this->assertContrato($rebotes, 'plataforma', 'BounceList');
    $this->assertContrato($this->deleteJson("/api/admin/platform-mail/bounces/{$rebotes['items'][0]['id']}")->assertOk()->json(), 'plataforma', 'BounceList');

    $this->assertContrato($this->deleteJson('/api/admin/platform-mail')->assertOk()->json(), 'plataforma', 'PlatformMail');
});

it('Recomienda y gana, la personalización y los ajustes generales siguen el contrato', function () {
    $otra = $this->company(['plan' => self::PLAN_ESENCIAL]);
    DB::table('saas_referrals')->insert(['id' => (string) Str::uuid(), 'referrer_tenant_id' => $this->co->tenant->id, 'referred_tenant_id' => $otra->tenant->id, 'code' => 'ABC123', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);

    $referidos = $this->getJson('/api/admin/referrals')->assertOk()->json();
    expect($referidos['rows'])->not->toBeEmpty();
    $this->assertContrato($referidos, 'plataforma', 'ReferralsPayload');
    $this->assertContrato($this->putJson('/api/admin/referrals', ['enabled' => true, 'kind' => 'discount', 'days' => 30, 'percent' => 50, 'referred_percent' => 10, 'referred_months' => 2])->assertOk()->json(), 'plataforma', 'ReferralsPayload');

    $this->assertContrato($this->getJson('/api/admin/personalization')->assertOk()->json(), 'plataforma', 'LookPayload');
    $this->assertContrato($this->getJson('/api/platform')->assertOk()->json(), 'plataforma', 'PlatformPublic');
    $this->assertContrato($this->putJson('/api/admin/personalization/maintenance', ['message' => 'Mantenimiento programado', 'starts_at' => now()->addDay()->toIso8601String(), 'ends_at' => now()->addDay()->addHours(2)->toIso8601String()])->assertOk()->json(), 'plataforma', 'LookPayload');
    $this->assertContrato($this->postJson('/api/admin/personalization/maintenance/reset')->assertOk()->json(), 'plataforma', 'LookPayload');

    $this->assertContrato($this->getJson('/api/admin/platform-settings')->assertOk()->json(), 'plataforma', 'PlatformSettingsData');
    $this->assertContrato($this->putJson('/api/admin/platform-settings', ['product_name' => 'CitasPro360', 'support_email' => 'ayuda@plataforma.test', 'impersonation_hours' => 3])->assertOk()->json(), 'plataforma', 'PlatformSettingsData');
});

it('el contrato de la plataforma está completo y sus rutas existen', function () {
    ctRutasDelContrato('plataforma');
});
