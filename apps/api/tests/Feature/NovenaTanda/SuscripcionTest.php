<?php

use App\Models\Subscription;
use App\Models\User;
use App\Support\Addons;
use App\Support\EmailBounces;
use App\Support\PlanBilling;
use App\Support\PlatformMail;
use App\Support\Subscriptions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

function novSub(string $tenantId): Subscription
{
    Subscriptions::forget($tenantId);

    return Subscriptions::latest($tenantId);
}

function novConnect(string $provider): void
{
    $keys = $provider === 'culqi'
        ? ['public_key' => 'pk_test_plataforma', 'secret_key' => 'sk_test_plataforma']
        : ['public_key' => 'TEST-public', 'secret_key' => 'TEST-token-plataforma'];

    DB::table('platform_integrations')->insert([
        'id' => (string) Str::uuid(), 'kind' => 'payments', 'provider' => $provider, 'mode' => 'sandbox',
        'credentials' => Crypt::encryptString(json_encode($keys)), 'settings' => json_encode(['currency' => 'PEN']),
        'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    Tests\TestCase::forgetCaches();
}

function novAddon(string $code): object
{
    DB::table('saas_addons')->where('code', $code)->update(['status' => 'active']);

    return DB::table('saas_addons')->where('code', $code)->first();
}

function novCard(Subscription $subscription, string $provider, string $id, string $last4 = '4242'): void
{
    $subscription->update([
        'external_provider' => $provider, 'external_subscription_id' => $id,
        'card_status' => 'authorized', 'card_brand' => 'visa', 'card_last4' => $last4, 'card_authorized_at' => now(),
    ]);
    Subscriptions::forget($subscription->tenant_id);
}

function novAdmin(): User
{
    return User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Ana', 'last_name' => 'Plataforma', 'email' => 'nov.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

function novNotice(string $tenantId, string $type): ?object
{
    return DB::table('user_notifications')->where('tenant_id', $tenantId)->where('type', $type)->orderByDesc('created_at')->first();
}

describe('Mercado Pago y los complementos', function () {
    beforeEach(function () {
        $this->mp = ['puts' => [], 'orders' => [], 'estado' => 'action_required'];
        $mp = &$this->mp;
        Http::fake(function (HttpRequest $request) use (&$mp) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if (str_contains($request->url(), 'mercadopago')) {
                if ($request->method() === 'PUT' && str_starts_with($path, '/preapproval/')) {
                    $mp['puts'][] = $request->data();

                    return Http::response(['id' => substr($path, 13), 'status' => 'authorized']);
                }

                if ($request->method() === 'POST' && $path === '/v1/orders') {
                    $mp['orders'][] = $request->data();

                    return Http::response(['id' => 'ORD-COMPLEMENTO', 'checkout_url' => 'https://www.mercadopago.test/checkout/ORD-COMPLEMENTO'], 201);
                }

                if ($request->method() === 'GET' && $path === '/v1/orders/ORD-COMPLEMENTO') {
                    $total = (float) ($mp['orders'][0]['total_amount'] ?? 0);

                    return Http::response(['id' => 'ORD-COMPLEMENTO', 'status' => $mp['estado'], 'total_amount' => $total, 'total_paid_amount' => $mp['estado'] === 'processed' ? $total : 0, 'external_reference' => $mp['orders'][0]['external_reference'] ?? '']);
                }

                if ($request->method() === 'GET' && str_starts_with($path, '/preapproval/')) {
                    return Http::response(['id' => substr($path, 13), 'status' => 'authorized']);
                }

                if ($request->method() === 'GET' && $path === '/authorized_payments/search') {
                    return Http::response(['results' => []]);
                }
            }

            return Http::response(['message' => 'no esperado'], 500);
        });
        novConnect('mercadopago');
    });

    it('al sumar y quitar un complemento, el cobro automático de Mercado Pago cambia de monto', function () {
        $wa = novAddon('whatsapp-500');
        $co = $this->company(['plan' => self::PLAN_ESENCIAL, 'trial' => true]);
        novCard(novSub($co->tenant->id), 'mercadopago', 'PRE-123');

        $this->as($co->owner)->postJson('/api/billing/addons', ['addon_id' => $wa->id])->assertOk();

        expect($this->mp['puts'])->toHaveCount(1)
            ->and((float) $this->mp['puts'][0]['auto_recurring']['transaction_amount'])->toBe(149.0 + 29.0)
            ->and($this->mp['puts'][0]['auto_recurring']['currency_id'])->toBe('PEN');

        $this->as($co->owner)->deleteJson("/api/billing/addons/{$wa->id}")->assertOk();

        expect($this->mp['puts'])->toHaveCount(2)
            ->and((float) $this->mp['puts'][1]['auto_recurring']['transaction_amount'])->toBe(149.0)
            ->and(DB::table('platform_integration_logs')->where('action', 'recurring')->where('ok', true)->count())->toBe(2);
    });

    it('al programar o anular un cambio de plan, el cobro automático de Mercado Pago cambia de monto', function () {
        $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
        novSub($co->tenant->id)->update(['status' => 'active', 'starts_at' => now()->subDays(20), 'ends_at' => now()->addDays(10)]);
        novCard(novSub($co->tenant->id), 'mercadopago', 'PRE-789');
        $profesional = \App\Models\SaaSPlan::find(self::PLAN_PROFESIONAL);

        novSub($co->tenant->id)->update(['pending_plan_id' => self::PLAN_PROFESIONAL, 'pending_billing_cycle' => 'monthly']);

        expect($this->mp['puts'])->toHaveCount(1)
            ->and((float) $this->mp['puts'][0]['auto_recurring']['transaction_amount'])->toBe((float) $profesional->price_monthly);

        $this->as($co->owner)->postJson('/api/billing/plan/cancel')->assertOk();

        expect($this->mp['puts'])->toHaveCount(2)
            ->and((float) $this->mp['puts'][1]['auto_recurring']['transaction_amount'])->toBe(149.0);
    });

    it('con el plan pagado por Mercado Pago, el complemento se paga en Mercado Pago y se suma al confirmarse', function () {
        $sede = novAddon('sede-adicional');
        $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
        novSub($co->tenant->id)->update(['status' => 'active', 'starts_at' => now()->subDays(20), 'ends_at' => now()->addDays(10)]);
        novCard(novSub($co->tenant->id), 'mercadopago', 'PRE-456');

        $preview = $this->as($co->owner)->postJson('/api/billing/addons/preview', ['addon_id' => $sede->id])->assertOk()->json();
        expect($preview['blocked'])->toBeFalse()->and($preview['checkout'])->toBeTrue()->and($preview['message'])->toContain('Mercado Pago');

        $this->as($co->owner)->postJson('/api/billing/addons', ['addon_id' => $sede->id])->assertOk()
            ->assertJsonPath('checkout_url', 'https://www.mercadopago.test/checkout/ORD-COMPLEMENTO');

        expect(Addons::active($co->tenant->id))->toHaveCount(0)
            ->and((float) $this->mp['orders'][0]['total_amount'])->toBe((float) $preview['today']);

        $this->as($co->owner)->getJson('/api/billing?sync=1')->assertOk();
        expect(Addons::active($co->tenant->id))->toHaveCount(0);

        $this->mp['estado'] = 'processed';
        $this->as($co->owner)->getJson('/api/billing?sync=1')->assertOk();
        $this->as($co->owner)->getJson('/api/billing?sync=1')->assertOk();

        expect(Addons::active($co->tenant->id))->toHaveCount(1)
            ->and(Addons::active($co->tenant->id)->first()->quantity)->toBe(1)
            ->and(DB::table('subscription_invoices')->where('tenant_id', $co->tenant->id)->where('billing_reason', 'addon')->count())->toBe(1)
            ->and(novNotice($co->tenant->id, 'subscription.addon')->body)->toContain('Sede adicional')
            ->and((float) end($this->mp['puts'])['auto_recurring']['transaction_amount'])->toBe(149.0 + 39.0);
    });
});

describe('cobro fallido de un complemento', function () {
    it('el aviso dice qué complemento falló y no marca el plan como impago', function () {
        $wa = novAddon('whatsapp-500');
        $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
        novSub($co->tenant->id)->update(['status' => 'active', 'starts_at' => now()->subDays(20), 'ends_at' => now()->addDays(10)]);
        novCard(novSub($co->tenant->id), 'simulated', 'sim_card', PlanBilling::SIMULATED_NO_FUNDS);

        $this->as($co->owner)->postJson('/api/billing/addons', ['addon_id' => $wa->id])->assertStatus(422);

        $notice = novNotice($co->tenant->id, 'subscription.charge_failed');
        expect($notice->title)->toBe("No se pudo cobrar el complemento «{$wa->name}»")
            ->and($notice->body)->toContain('El complemento no se sumó')
            ->and($notice->body)->not->toContain('solo lectura')
            ->and(novSub($co->tenant->id)->last_charge_failed_at)->toBeNull()
            ->and(Subscriptions::state($co->tenant->id)['state'])->toBe('active')
            ->and(Addons::active($co->tenant->id))->toHaveCount(0);
    });
});

describe('aviso de Culqi para el cobro del plan', function () {
    beforeEach(function () {
        $this->culqi = ['caido' => true, 'cargos' => []];
        $estado = &$this->culqi;
        Http::fake(function (HttpRequest $request) use (&$estado) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if (str_contains($request->url(), 'culqi.com')) {
                if ($request->method() === 'POST' && $path === '/v2/charges') {
                    $id = 'chr_test_' . (count($estado['cargos']) + 1);
                    $estado['cargos'][$id] = ['object' => 'charge', 'id' => $id, 'amount' => $request['amount'], 'outcome' => ['type' => 'venta_exitosa'], 'metadata' => $request['metadata'] ?? []];

                    return $estado['caido'] ? Http::response(['object' => 'error'], 503) : Http::response($estado['cargos'][$id], 201);
                }

                if ($request->method() === 'GET' && str_starts_with($path, '/v2/charges/')) {
                    $id = substr($path, strlen('/v2/charges/'));

                    return isset($estado['cargos'][$id]) ? Http::response($estado['cargos'][$id]) : Http::response(['object' => 'error'], 404);
                }
            }

            return Http::response(['message' => 'no esperado'], 500);
        });
        novConnect('culqi');
    });

    it('un cobro que quedó sin respuesta y sí pasó se concilia con el aviso, una sola vez', function () {
        $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
        $sub = novSub($co->tenant->id);
        $sub->update(['status' => 'active', 'starts_at' => now()->subMonth(), 'ends_at' => now()->subHour()]);
        novCard(novSub($co->tenant->id), 'culqi', 'crd_test_guardada');

        $result = PlanBilling::chargeSaved(novSub($co->tenant->id));
        expect($result['ok'])->toBeFalse()
            ->and(DB::table('plan_payments')->where('id', $result['payment_id'])->value('status'))->toBe('failed');

        $aviso = ['object' => 'event', 'id' => 'evt_conc_1', 'type' => 'charge.creation.succeeded', 'data' => json_encode(['id' => 'chr_test_1'])];
        $this->postJson('/api/webhooks/payments/culqi/platform', $aviso)->assertOk()->assertJsonPath('status', 'reconciled');

        $aviso['id'] = 'evt_conc_2';
        $this->postJson('/api/webhooks/payments/culqi/platform', $aviso)->assertOk()->assertJsonPath('status', 'already_paid');

        expect(DB::table('plan_payments')->where('id', $result['payment_id'])->value('status'))->toBe('paid')
            ->and(DB::table('subscription_invoices')->where('tenant_id', $co->tenant->id)->whereIn('billing_reason', ['subscription_cycle', 'online'])->count())->toBe(1)
            ->and(Subscriptions::state($co->tenant->id)['state'])->toBe('active')
            ->and(novSub($co->tenant->id)->last_charge_failed_at)->toBeNull();
    });

    it('un complemento cobrado sin respuesta se suma cuando llega el aviso', function () {
        $wa = novAddon('whatsapp-500');
        $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
        novSub($co->tenant->id)->update(['status' => 'active', 'starts_at' => now()->subDays(20), 'ends_at' => now()->addDays(10)]);
        novCard(novSub($co->tenant->id), 'culqi', 'crd_test_guardada');

        $this->as($co->owner)->postJson('/api/billing/addons', ['addon_id' => $wa->id])->assertStatus(422);
        expect(Addons::active($co->tenant->id))->toHaveCount(0);

        $this->postJson('/api/webhooks/payments/culqi/platform', ['object' => 'event', 'id' => 'evt_add_1', 'type' => 'charge.creation.succeeded', 'data' => json_encode(['id' => 'chr_test_1'])])
            ->assertOk()->assertJsonPath('status', 'reconciled');

        expect(Addons::active($co->tenant->id))->toHaveCount(1)
            ->and(DB::table('subscription_invoices')->where('tenant_id', $co->tenant->id)->where('billing_reason', 'addon')->count())->toBe(1);
    });
});

describe('API para otros sistemas con el precio de la sede', function () {
    it('devuelve el precio de la sede pedida y los precios por sede', function () {
        $co = $this->company(['modules_off' => []]);
        $service = $this->servicePriced($co->tenant, 80, 'Corte de prueba');
        DB::table('service_branch_prices')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $co->tenant->id, 'service_id' => $service->id, 'branch_id' => $co->branch->id, 'price' => 65, 'created_at' => now(), 'updated_at' => now()]);
        $key = $this->as($co->owner)->postJson('/api/integrations/api/keys', ['name' => 'Página web', 'scopes' => ['services' => 'read']])->assertCreated()->json('plain');

        $base = $this->withHeader('Authorization', 'Bearer ' . $key)->getJson('/api/v1/services')->assertOk()->json('data');
        $row = collect($base)->firstWhere('id', $service->id);
        expect((float) $row['price'])->toBe(80.0)
            ->and($row['branch_prices'][0]['branch_id'])->toBe($co->branch->id)
            ->and((float) $row['branch_prices'][0]['price'])->toBe(65.0);

        $branch = $this->withHeader('Authorization', 'Bearer ' . $key)->getJson('/api/v1/services?branch_id=' . $co->branch->id)->assertOk()->json('data');
        expect((float) collect($branch)->firstWhere('id', $service->id)['price'])->toBe(65.0)
            ->and((float) collect($branch)->firstWhere('id', $service->id)['base_price'])->toBe(80.0);

        $this->withHeader('Authorization', 'Bearer ' . $key)->getJson('/api/v1/services?branch_id=' . Str::uuid())->assertStatus(422);
    });
});

describe('rebotes del correo de la plataforma', function () {
    it('anota el rebote, ya no escribe a esa dirección y la plataforma puede quitarla de la lista', function () {
        $url = '/api/webhooks/email/platform/' . EmailBounces::token(null);
        $this->postJson('/api/webhooks/email/platform/clave-falsa', ['type' => 'email.bounced', 'data' => ['to' => ['x@correo.test']]])->assertNotFound();

        $this->postJson($url, ['type' => 'email.bounced', 'data' => ['to' => ['Duenia@Correo.test'], 'bounce' => ['message' => 'No existe']]])->assertOk()->assertJsonPath('saved', 1);
        $this->postJson($url, ['event' => 'spam', 'email' => 'otra@correo.test'])->assertOk()->assertJsonPath('saved', 1);

        expect(EmailBounces::suppressed(null, 'duenia@correo.test'))->toBeTrue()
            ->and(DB::table('platform_email_suppressions')->count())->toBe(2);

        PlatformMail::$outbox = [];
        expect(PlatformMail::trySend('duenia@correo.test', 'Tu plan vence', '<p>Hola</p>'))->toBeFalse()
            ->and(PlatformMail::trySend('sana@correo.test', 'Tu plan vence', '<p>Hola</p>'))->toBeTrue()
            ->and(collect(PlatformMail::$outbox)->pluck('to')->all())->toBe(['sana@correo.test']);

        $co = $this->company();
        $this->as($co->owner)->getJson('/api/admin/platform-mail/bounces')->assertForbidden();

        $admin = novAdmin();
        $list = $this->as($admin)->getJson('/api/admin/platform-mail/bounces')->assertOk()->assertJsonPath('ready', true)->json();
        expect($list['url'])->toEndWith('/api/webhooks/email/platform/' . EmailBounces::token(null))->and($list['items'])->toHaveCount(2);
        $this->as($admin)->getJson('/api/admin/platform-mail')->assertOk()->assertJsonPath('bounces.url', $list['url']);

        $id = collect($list['items'])->firstWhere('email', 'duenia@correo.test')['id'];
        $this->as($admin)->deleteJson("/api/admin/platform-mail/bounces/{$id}")->assertOk()->assertJsonCount(1, 'items');
        $this->as($admin)->deleteJson("/api/admin/platform-mail/bounces/{$id}")->assertNotFound();

        expect(EmailBounces::suppressed(null, 'duenia@correo.test'))->toBeFalse()
            ->and(EmailBounces::suppressed($co->tenant->id, 'otra@correo.test'))->toBeFalse();
    });
});
