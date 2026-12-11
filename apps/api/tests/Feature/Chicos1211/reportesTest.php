<?php

use App\Http\Controllers\Api\MessageController;
use App\Models\User;
use App\Support\Memberships;
use App\Support\PlanTransfers;
use App\Support\SignupGuard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

function chicosPlataforma(): User
{
    return User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Ana', 'last_name' => 'Consola', 'email' => 'chicos.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

describe('la tabla medical_records ya no existe', function () {
    it('se quitó de la base porque nada la usaba', function () {
        expect(Schema::hasTable('medical_records'))->toBeFalse();
    });
});

describe('deshacer la baja de promociones desde el enlace', function () {
    beforeEach(function () {
        $this->co = $this->company(['modules_off' => []]);
        $this->travelTo(Carbon::parse('2026-11-20 10:30', 'America/Lima'));
        DB::table('tenant_integrations')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'kind' => 'email', 'provider' => 'simulated', 'mode' => 'simulated',
            'settings' => json_encode(['from_address' => 'hola@empresa.test', 'from_name' => 'Empresa']), 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Prueba');
        DB::table('customers')->where('id', $this->clienta->id)->update(['email' => 'lucia@cliente.test']);
        MessageController::saveConsents($this->co->tenant->id, $this->clienta->id, ['email' => true], 'staff');
        $campana = $this->as($this->co->owner)->postJson('/api/campaigns', ['name' => 'Promo', 'group' => 'all', 'subject' => 'Promo', 'body' => 'Hola', 'send' => 'now'])->assertCreated()->json();
        $this->destinatario = DB::table('marketing_campaign_recipients')->where('marketing_campaign_id', $campana['id'])->where('customer_id', $this->clienta->id)->value('id');
        $this->consent = fn () => DB::table('customer_consents')->where('customer_id', $this->clienta->id)->where('channel', 'email')->first();
    });

    it('quien se dio de baja por error vuelve a recibir promociones desde el mismo enlace', function () {
        expect($this->getJson("/api/promotions/unsubscribe/{$this->destinatario}")->assertOk()->json('can_undo'))->toBeFalse();

        $baja = $this->postJson("/api/promotions/unsubscribe/{$this->destinatario}")->assertOk()->json();
        expect($baja['unsubscribed'])->toBeTrue()->and($baja['can_undo'])->toBeTrue()
            ->and(($this->consent)()->granted)->toBeFalse();

        $vuelta = $this->postJson("/api/promotions/unsubscribe/{$this->destinatario}/undo")->assertOk()->json();
        $this->assertContrato($vuelta, 'campanas', 'UnsubscribeState');
        expect($vuelta['unsubscribed'])->toBeFalse()->and($vuelta['can_undo'])->toBeFalse()
            ->and(($this->consent)()->granted)->toBeTrue()
            ->and(DB::table('customer_consent_events')->where('customer_id', $this->clienta->id)->where('granted', true)->where('source', 'unsubscribe')->exists())->toBeTrue();
    });

    it('no deja deshacer si la baja la puso la sede', function () {
        MessageController::saveConsents($this->co->tenant->id, $this->clienta->id, ['email' => false], 'staff');

        expect($this->getJson("/api/promotions/unsubscribe/{$this->destinatario}")->assertOk()->json('can_undo'))->toBeFalse();
        $this->postJson("/api/promotions/unsubscribe/{$this->destinatario}/undo")->assertStatus(422);
        expect(($this->consent)()->granted)->toBeFalse();
    });

    it('un enlace inventado no sirve', function () {
        $this->postJson('/api/promotions/unsubscribe/' . Str::uuid() . '/undo')->assertNotFound();
    });
});

describe('metas y comisiones', function () {
    beforeEach(function () {
        $this->co = $this->company(['modules_off' => []]);
        $this->svc = $this->service($this->co->tenant);
        $this->cli = $this->customer($this->co->tenant, 'Rosa', 'Quispe');
        $this->pro = $this->professional($this->co, 'Pía Profesional');
        $this->otra = $this->professional($this->co, 'Sara Sin Meta');
        $this->travelTo(now('America/Lima')->startOfMonth()->addDays(14)->setTime(12, 0));
        foreach ([[$this->pro->id, 200], [$this->otra->id, 100]] as [$pro, $precio]) {
            $start = now('America/Lima')->subDay()->setTime(10, 0);
            DB::table('appointments')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'code' => 'C-' . Str::upper(Str::random(6)),
                'branch_id' => $this->co->branch->id, 'customer_id' => $this->cli->id, 'service_id' => $this->svc->id,
                'professional_id' => $pro, 'starts_at' => $start->copy()->utc(), 'ends_at' => $start->copy()->addMinutes(30)->utc(),
                'status' => 'completed', 'source' => 'online', 'price' => $precio, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('professionals')->where('id', $this->pro->id)->update(['goal_month' => 1000]);
    });

    it('Reportes muestra la meta del mes y cuánto lleva cada profesional', function () {
        $filas = collect($this->as($this->co->owner)->getJson('/api/reports?tab=pros&period=month')->assertOk()->json('data.rows'))->keyBy('id');

        expect($filas[$this->pro->id]['goal'])->toEqual(1000)
            ->and($filas[$this->pro->id]['goal_progress'])->toBe(20)
            ->and($filas[$this->otra->id]['goal'])->toBeNull()
            ->and($filas[$this->otra->id]['goal_progress'])->toBeNull();
        $this->assertContrato($filas[$this->pro->id], 'reportes', 'ReportProRow');
    });

    it('con un periodo que no es un mes no muestra la meta', function () {
        $filas = collect($this->as($this->co->owner)->getJson('/api/reports?tab=pros&period=30')->assertOk()->json('data.rows'))->keyBy('id');

        expect($filas[$this->pro->id])->not->toHaveKey('goal');
    });

    it('Mi día muestra las comisiones del mes del profesional', function () {
        DB::table('commission_entries')->insert([
            ['tenant_id' => $this->co->tenant->id, 'professional_id' => $this->pro->id, 'source' => 'sale', 'description' => 'Corte', 'amount' => 25.5, 'period' => now()->format('Y-m'), 'status' => 'calculated', 'earned_at' => now()->subDay()],
            ['tenant_id' => $this->co->tenant->id, 'professional_id' => $this->pro->id, 'source' => 'sale', 'description' => 'Mes pasado', 'amount' => 90, 'period' => now()->subMonth()->format('Y-m'), 'status' => 'calculated', 'earned_at' => now()->subMonth()->startOfMonth()],
            ['tenant_id' => $this->co->tenant->id, 'professional_id' => $this->otra->id, 'source' => 'sale', 'description' => 'De otra', 'amount' => 40, 'period' => now()->format('Y-m'), 'status' => 'calculated', 'earned_at' => now()->subDay()],
        ]);

        $produccion = $this->as($this->pro->user)->getJson('/api/dashboard')->assertOk()->json('my_day.production');

        expect($produccion['commissions'])->toEqual(25.5)
            ->and($produccion['goal'])->toEqual(1000);
    });

    it('sin el módulo de comisiones no las muestra en Mi día', function () {
        DB::table('tenant_settings')->where('tenant_id', $this->co->tenant->id)->update(['modules_off' => json_encode(['commissions'])]);
        TestCase::forgetCaches();

        expect($this->as($this->pro->user)->getJson('/api/dashboard')->assertOk()->json('my_day.production.commissions'))->toBeNull();
    });
});

describe('transferencias del plan', function () {
    beforeEach(function () {
        PlanTransfers::save(['enabled' => true, 'review_text' => '1 día hábil', 'accounts' => [['id' => 'bcp', 'type' => 'bank', 'bank' => 'BCP', 'holder' => 'Plataforma', 'account_number' => '123', 'currency' => 'PEN']]]);
        $this->co = $this->company();
        $this->voucher = 'data:image/png;base64,' . base64_encode("\x89PNG\r\n\x1a\n" . 'imagen');
        $this->enviar = fn (array $extra = [], $co = null) => $this->as(($co ?? $this->co)->owner)->postJson('/api/billing/transfer', $extra + ['billing_cycle' => 'yearly', 'method_id' => 'bcp', 'operation_number' => '999', 'paid_on' => now()->toDateString(), 'voucher' => $this->voucher]);
        $this->ultima = fn () => DB::table('plan_payments')->where('tenant_id', $this->co->tenant->id)->where('kind', 'transfer')->orderByDesc('created_at')->first();
    });

    it('no deja mandar otro comprobante mientras uno está en revisión', function () {
        ($this->enviar)()->assertOk();
        ($this->enviar)(['operation_number' => '1000'])->assertStatus(422)->assertJsonValidationErrors('voucher');

        expect(DB::table('plan_payments')->where('tenant_id', $this->co->tenant->id)->where('kind', 'transfer')->count())->toBe(1);
    });

    it('rechaza una cuenta que no existe o un archivo que no es imagen ni PDF', function () {
        ($this->enviar)(['method_id' => 'otro-banco'])->assertStatus(422)->assertJsonValidationErrors('method_id');
        ($this->enviar)(['voucher' => 'data:text/plain;base64,' . base64_encode('hola')])->assertStatus(422)->assertJsonValidationErrors('voucher');
    });

    it('con la transferencia apagada no se ofrece ni se acepta', function () {
        PlanTransfers::save(['enabled' => false, 'accounts' => []]);
        TestCase::forgetCaches();

        $this->as($this->co->owner)->getJson('/api/billing/transfer')->assertNotFound();
        ($this->enviar)()->assertStatus(422);
    });

    it('rechazada queda con el motivo, avisa a la empresa y se puede volver a mandar', function () {
        ($this->enviar)()->assertOk();
        $fila = ($this->ultima)();

        PlanTransfers::reject($fila->id, chicosPlataforma(), 'El monto no coincide.');

        $fila = DB::table('plan_payments')->where('id', $fila->id)->first();
        $sub = DB::table('subscriptions')->where('id', $fila->subscription_id)->first();
        expect($fila->status)->toBe('rejected')
            ->and($fila->message)->toBe('El monto no coincide.')
            ->and(PlanTransfers::pendingFor($sub->id))->toBeNull()
            ->and(PlanTransfers::lastRejected($sub->id)->id)->toBe($fila->id)
            ->and(DB::table('user_notifications')->where('user_id', $this->co->owner->id)->where('dedupe_key', "transfer-no:{$fila->id}")->exists())->toBeTrue();

        expect(fn () => PlanTransfers::reject($fila->id, chicosPlataforma(), 'Otra vez'))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);

        ($this->enviar)(['operation_number' => '1001'])->assertOk();
        expect(PlanTransfers::lastRejected($sub->id))->toBeNull();
    });

    it('aprobada registra el pago una sola vez', function () {
        ($this->enviar)()->assertOk();
        $fila = ($this->ultima)();

        $aprobada = PlanTransfers::approve($fila->id, chicosPlataforma());
        expect($aprobada->status)->toBe('paid')->and($aprobada->invoice_id)->not->toBeNull();

        expect(fn () => PlanTransfers::approve($fila->id, chicosPlataforma()))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        expect(DB::table('plan_payments')->where('id', $fila->id)->value('invoice_id'))->toBe($aprobada->invoice_id);
    });

    it('otra empresa no puede ver el comprobante', function () {
        ($this->enviar)()->assertOk();
        $fila = ($this->ultima)();
        $otra = $this->company();

        $this->as($otra->owner)->get("/api/billing/transfers/{$fila->id}/voucher")->assertNotFound();
        $this->as($this->co->owner)->get("/api/billing/transfers/{$fila->id}/voucher")->assertOk();
    });

    it('no deja encender la transferencia sin cuentas ni guardar una cuenta incompleta', function () {
        expect(fn () => PlanTransfers::save(['enabled' => true, 'accounts' => []]))->toThrow(\Illuminate\Validation\ValidationException::class)
            ->and(fn () => PlanTransfers::save(['enabled' => true, 'accounts' => [['type' => 'bank', 'bank' => 'BCP', 'holder' => 'Plataforma']]]))->toThrow(\Illuminate\Validation\ValidationException::class)
            ->and(fn () => PlanTransfers::save(['enabled' => true, 'accounts' => [['type' => 'yape', 'holder' => 'Plataforma']]]))->toThrow(\Illuminate\Validation\ValidationException::class);
    });
});

describe('registro de empresa con la cabecera para no repetir', function () {
    beforeEach(function () {
        config([
            'services.turnstile.site_key' => null, 'services.turnstile.secret_key' => null,
            'services.signup.min_seconds' => 4, 'services.signup.max_hours' => 12,
            'services.signup.per_minute_ip' => 5, 'services.signup.per_hour_ip' => 20, 'services.signup.per_hour_email' => 5,
        ]);
        TestCase::forgetCaches();
        $this->datos = [
            'ruc' => '20123456786', 'company_name' => 'Spa Doble Clic', 'department' => 'Lima',
            'first_name' => 'Lucía', 'last_name' => 'Flores', 'email' => 'lucia.doble@correo.test',
            'password' => 'Clave-segura-123', 'accept_terms' => true, 'plan_id' => TestCase::PLAN_PROFESIONAL,
            'form_token' => SignupGuard::token(now()->subMinute()),
        ];
        $this->registrar = fn (array $datos, string $clave) => $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])
            ->withHeaders(['Idempotency-Key' => $clave])->postJson('/api/register-tenant', $datos);
    });

    it('un doble clic con la misma clave crea una sola empresa y devuelve la misma respuesta', function () {
        $clave = (string) Str::uuid();
        $primera = ($this->registrar)($this->datos, $clave)->assertCreated();
        $segunda = ($this->registrar)($this->datos, $clave)->assertCreated();

        expect($segunda->headers->get('Idempotent-Replayed'))->toBe('true')
            ->and($segunda->json('access_token'))->toBe($primera->json('access_token'))
            ->and(User::where('email', 'lucia.doble@correo.test')->count())->toBe(1)
            ->and(DB::table('tenants')->where('name', 'Spa Doble Clic')->count())->toBe(1)
            ->and(DB::table('idempotency_keys')->where('key', $clave)->value('scope'))->toBe('guest');
    });

    it('la misma clave con otros datos no crea otra empresa', function () {
        $clave = (string) Str::uuid();
        ($this->registrar)($this->datos, $clave)->assertCreated();
        ($this->registrar)(['email' => 'otra.persona@correo.test', 'company_name' => 'Otro Spa'] + $this->datos, $clave)
            ->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_MISMATCH');

        expect(User::where('email', 'otra.persona@correo.test')->exists())->toBeFalse();
    });
});

describe('aviso de membresías por vencer', function () {
    beforeEach(function () {
        $this->co = $this->company();
        $this->servicio = $this->servicePriced($this->co->tenant, 50, 'Masaje de prueba');
        $plan = $this->as($this->co->owner)->postJson('/api/membership-plans', [
            'name' => 'Plan Bienestar', 'price' => 100, 'billing_period' => 'monthly',
            'discount_percent' => 10, 'discount_scope' => 'services',
            'items' => [['service_id' => $this->servicio->id, 'sessions' => 1]],
        ])->assertCreated()->json();
        $clienta = $this->customer($this->co->tenant, 'Clienta', 'Uno');
        $venta = $this->sell($this->co, [['type' => 'membership', 'id' => $plan['id']]], ['customer_id' => $clienta->id]);
        $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => $venta['total']])->assertOk();
        $this->base = DB::table('memberships')->where('sale_id', $venta['id'])->first();
        $this->copiar = function (int $cuantas) {
            foreach (range(2, $cuantas + 1) as $n) {
                $otra = $this->customer($this->co->tenant, 'Clienta', "Número {$n}");
                DB::table('memberships')->insert(array_merge((array) $this->base, ['id' => (string) Str::uuid(), 'customer_id' => $otra->id, 'sale_id' => null, 'code' => 'MEM-X' . $n]));
            }
        };
        $this->avisos = fn () => DB::table('user_notifications')->where('user_id', $this->co->owner->id)->where('type', 'membership.due')->get();
    });

    it('con pocas por vencer manda un aviso por cada una', function () {
        ($this->copiar)(Memberships::DIGEST_FROM - 2);
        $this->travelTo(Carbon::parse($this->base->ends_at)->subDays(3)->setTime(12, 0));
        \App\Support\DueNotices::run($this->co->tenant->fresh(), true);

        expect(($this->avisos)())->toHaveCount(Memberships::DIGEST_FROM - 1)
            ->and(($this->avisos)()->pluck('link')->every(fn ($link) => str_starts_with($link, '/memberships/')))->toBeTrue();
    });

    it('con muchas por vencer manda un solo resumen al día', function () {
        ($this->copiar)(Memberships::DIGEST_FROM + 3);
        $this->travelTo(Carbon::parse($this->base->ends_at)->subDays(3)->setTime(12, 0));
        \App\Support\DueNotices::run($this->co->tenant->fresh(), true);
        \App\Support\DueNotices::run($this->co->tenant->fresh(), true);

        $avisos = ($this->avisos)();
        expect($avisos)->toHaveCount(1)
            ->and($avisos[0]->link)->toBe('/memberships')
            ->and($avisos[0]->title)->toBe((Memberships::DIGEST_FROM + 4) . ' membresías por vencer o vencidas')
            ->and($avisos[0]->body)->toContain('y ' . (Memberships::DIGEST_FROM - 1) . ' más');

        $this->travelTo(now()->addDay());
        \App\Support\DueNotices::run($this->co->tenant->fresh(), true);
        expect(($this->avisos)())->toHaveCount(2);
    });
});

describe('tipos de las pantallas de la consola', function () {
    it('las integraciones de la plataforma, su estado, la lista de empresas y el cupón siguen el contrato', function () {
        require_once __DIR__ . '/../Contrato/plataforma-helpers.php';
        $co = $this->company();
        $this->as(ctAdminPlataforma());

        $this->assertContrato($this->getJson('/api/admin/integrations')->assertOk()->json(), 'plataforma', 'PlatformIntegrations');
        $this->assertContrato($this->getJson('/api/admin/integrations/status')->assertOk()->json(), 'plataforma', 'PlatformIntegrationStatus');
        $empresas = $this->getJson('/api/tenants')->assertOk()->json();
        expect(collect($empresas)->pluck('id'))->toContain($co->tenant->id);
        $this->assertContrato($empresas[0], 'empresas-consola', 'TenantListed');
    });
});
