<?php

use App\Models\PlatformSetting;
use App\Support\Campaigns;
use App\Support\MessageCharges;
use App\Support\MessageWallet;
use App\Support\Messaging;
use App\Support\WhatsApp;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->tenantId = $this->co->tenant->id;
    $this->travelTo(Carbon::parse('2027-01-20 10:30', 'America/Lima'));
    campanaPlataforma($this->tenantId);
    saldoPlanEmails($this->co->tenant->activeSubscription->plan_id, 0);
    saldoFresh($this->tenantId);
    saldoOn();
    $this->respuesta = 201;
    $this->enviados = 0;
    $test = $this;
    Http::fake(['https://graph.facebook.com/*' => function () use ($test) {
        return Http::response(['messages' => [['id' => 'wamid.' . ++$test->enviados]]]);
    }, '*' => function () use ($test) {
        $test->enviados++;

        return Http::response(['messageId' => 'correo-' . $test->enviados], $test->respuesta);
    }]);
});

afterEach(fn () => \App\Support\PlatformMail::forget());

function cobroSaldo(object $test, int $emails): string
{
    $unit = campanaPrecio();
    saldoCredit($test->tenantId, bcmul($unit, (string) $emails, 4));

    return $unit;
}

it('muestra el costo antes de enviar y cobra cada correo una sola vez aunque se procese dos veces', function () {
    campanaGente($this->co, 3);
    $unit = cobroSaldo($this, 5);
    $total = bcmul($unit, '3', 4);
    $this->as($this->co->owner)->postJson('/api/campaigns/audience', ['group' => 'all', 'channel' => 'email'])->assertOk()
        ->assertJsonPath('quotes.email.total', $total)->assertJsonPath('quotes.email.after', bcmul($unit, '2', 4))->assertJsonPath('quotes.whatsapp', null);

    $id = $this->as($this->co->owner)->postJson('/api/campaigns', campanaDatos(['expected_total' => $total]))->assertCreated()->json('id');
    expect(DB::table('message_charges')->where('campaign_id', $id)->whereIn('status', ['reserved', 'charged'])->whereNotNull('message_id')->count())->toBe(3);
    Messaging::process($this->tenantId);
    Messaging::process($this->tenantId);
    MessageCharges::sweep();

    foreach (DB::table('messages')->where('entity_id', $id)->pluck('id') as $mensaje) {
        MessageCharges::sent($mensaje, 'email');
    }

    expect($this->enviados)->toBe(3)->and(DB::table('message_wallet_moves')->where('tenant_id', $this->tenantId)->where('kind', 'charge')->count())->toBe(3)
        ->and((string) saldoWallet($this->tenantId)->balance)->toBe(bcmul($unit, '2', 4));
    saldoCuadra($this->tenantId);
    $this->as($this->co->owner)->getJson("/api/campaigns/{$id}")->assertJsonPath('results.cost.email', $total);
});

it('si el correo falla del todo después de apartar, el saldo se libera', function () {
    campanaGente($this->co, 1);
    $unit = cobroSaldo($this, 1);
    $this->respuesta = 500;
    $this->as($this->co->owner)->postJson('/api/campaigns', campanaDatos())->assertCreated();

    for ($i = 0; $i < 4; $i++) {
        Messaging::process($this->tenantId);
        $this->travel(30)->minutes();
    }

    expect(DB::table('messages')->value('status'))->toBe('failed')->and(DB::table('message_charges')->value('status'))->toBe('released')
        ->and(MessageWallet::available($this->tenantId))->toBe(bcadd($unit, '0', 4));
    saldoCuadra($this->tenantId);
});

it('sin saldo suficiente no sale nada y dice cuánto falta', function () {
    campanaGente($this->co, 3);
    $unit = cobroSaldo($this, 2);
    $this->as($this->co->owner)->postJson('/api/campaigns', campanaDatos())->assertUnprocessable()->assertJsonPath('code', 'WALLET_SHORT')->assertJsonPath('quote.missing', bcadd($unit, '0', 4));
    expect(DB::table('messages')->count())->toBe(0)->and(DB::table('marketing_campaigns')->count())->toBe(0);

    $id = $this->as($this->co->owner)->postJson('/api/campaigns', campanaDatos(['send' => 'scheduled', 'scheduled_at' => '2027-01-21T11:00']))->assertCreated()->json('id');
    $this->travelTo(Carbon::parse('2027-01-21 11:01', 'America/Lima'));
    Campaigns::dispatchDue();
    $this->as($this->co->owner)->getJson("/api/campaigns/{$id}")->assertJsonPath('status', 'blocked');
    expect(DB::table('messages')->count())->toBe(0);
    saldoCuadra($this->tenantId);
});

it('si la tarifa cambió entre la vista previa y la confirmación responde 409 y no envía nada; lo ya apartado conserva su precio', function () {
    campanaGente($this->co, 2);
    $unit = cobroSaldo($this, 50);
    $total = bcmul($unit, '2', 4);
    $this->as($this->co->owner)->postJson('/api/campaigns', campanaDatos(['expected_total' => $total]))->assertCreated();
    $caro = bcmul($unit, '2', 4);
    DB::table('platform_message_rates')->where('channel', 'email')->update(['price' => $caro]);

    $this->as($this->co->owner)->postJson('/api/campaigns', campanaDatos(['name' => 'Otra', 'expected_total' => $total]))->assertStatus(409)->assertJsonPath('code', 'QUOTE_CHANGED')->assertJsonPath('quote.total', bcmul($caro, '2', 4));
    expect(DB::table('messages')->count())->toBe(2)->and(DB::table('marketing_campaigns')->count())->toBe(1);

    Messaging::process($this->tenantId);
    expect(DB::table('message_charges')->where('status', 'charged')->pluck('unit_price')->map(fn ($p) => bcadd((string) $p, '0', 4))->unique()->all())->toBe([bcadd($unit, '0', 4)]);
    saldoCuadra($this->tenantId);
});

it('una campaña por WhatsApp sale con saldo cero y sin movimientos; si Meta no la cobra queda gratis', function () {
    DB::table('tenant_integrations')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'kind' => 'whatsapp', 'provider' => 'cloud', 'mode' => 'production', 'status' => 'active',
        'settings' => json_encode(['phone_number_id' => '123', 'business_account_id' => '555', 'test_ok' => true]), 'credentials' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode(['token' => 'EAA-prueba', 'app_secret' => 's'])), 'created_at' => now(), 'updated_at' => now()]);
    campanaGente($this->co, 2, false, true);
    $datos = ['channel' => 'whatsapp', 'wa_template' => 'promo_noviembre', 'wa_params' => ['Nombre']];
    $this->as($this->co->owner)->postJson('/api/campaigns/audience', ['group' => 'all'] + $datos)->assertOk()->assertJsonPath('eligible', 2)->assertJsonPath('quotes.whatsapp.billing', 'meta')->assertJsonPath('quotes.email', null);

    $id = $this->as($this->co->owner)->postJson('/api/campaigns', campanaDatos($datos))->assertCreated()->json('id');
    Messaging::process($this->tenantId);
    expect(DB::table('messages')->where('entity_id', $id)->pluck('status')->unique()->all())->toBe(['sent'])->and(DB::table('message_wallet_moves')->count())->toBe(0);

    $envio = DB::table('message_charges')->where('campaign_id', $id)->pluck('provider_message_id')->all();
    WhatsApp::updateStatus($this->co->tenant, $envio[0], 'delivered', null, null, ['billable' => false, 'category' => 'marketing']);
    WhatsApp::updateStatus($this->co->tenant, $envio[1], 'delivered', null, null, ['billable' => true, 'category' => 'marketing']);
    WhatsApp::updateStatus($this->co->tenant, $envio[1], 'delivered', null, null, ['billable' => true, 'category' => 'marketing']);
    expect(DB::table('message_charges')->where('provider_message_id', $envio[0])->value('status'))->toBe('free')
        ->and(DB::table('message_charges')->where('provider_message_id', $envio[1])->value('status'))->toBe('external')
        ->and(DB::table('message_wallet_moves')->count())->toBe(0);
});

it('si a la cuenta de Meta le falta la tarjeta, la campaña por WhatsApp no crea ningún mensaje y dice por qué', function () {
    DB::table('tenant_integrations')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'kind' => 'whatsapp', 'provider' => 'cloud', 'mode' => 'production', 'status' => 'active',
        'settings' => json_encode(['phone_number_id' => '123', 'business_account_id' => '555', 'test_ok' => true, 'payment_state' => 'missing']), 'credentials' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode(['token' => 'EAA-prueba', 'app_secret' => 's'])), 'created_at' => now(), 'updated_at' => now()]);
    campanaGente($this->co, 2, false, true);
    $id = (string) Str::uuid();
    DB::table('marketing_campaigns')->insert(['id' => $id, 'tenant_id' => $this->tenantId, 'name' => 'Vuelve', 'channel' => 'whatsapp', 'segment' => json_encode(['group' => 'all']), 'whatsapp' => json_encode(['template' => 'promo_noviembre', 'language' => 'es', 'params' => []]), 'status' => 'scheduled', 'scheduled_at' => now()->subMinute()]);
    Campaigns::dispatchDue();
    $fila = DB::table('marketing_campaigns')->where('id', $id)->first();

    expect($fila->status)->toBe('blocked')->and(json_decode($fila->stats, true)['blocked'])->toBe(\App\Support\WhatsApp\Account::NO_CARD)
        ->and(DB::table('messages')->count())->toBe(0);
});

it('«los dos» manda WhatsApp y solo por correo a quien no tiene: nunca los dos a la misma persona', function () {
    DB::table('tenant_integrations')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'kind' => 'whatsapp', 'provider' => 'simulated', 'mode' => 'simulated', 'status' => 'active', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    [$ambos] = campanaGente($this->co, 1, true, true);
    [$correo] = campanaGente($this->co, 1, true, false);
    $unit = cobroSaldo($this, 1);
    $datos = campanaDatos(['channel' => 'both', 'wa_template' => 'promo_noviembre', 'wa_params' => ['Nombre']]);
    $this->as($this->co->owner)->postJson('/api/campaigns/audience', ['group' => 'all', 'channel' => 'both'])->assertJsonPath('channels.whatsapp.eligible', 1)->assertJsonPath('channels.email.eligible', 1)->assertJsonPath('eligible', 2)->assertJsonPath('quotes.email.total', bcadd($unit, '0', 4));
    $id = $this->as($this->co->owner)->postJson('/api/campaigns', $datos)->assertCreated()->json('id');
    expect(DB::table('messages')->where('entity_id', $id)->pluck('channel', 'customer_id')->all())->toEqualCanonicalizing([$ambos => 'whatsapp', $correo => 'email']);
});

it('en la prueba A/B se aparta el costo de todos y lo que falta sale con su precio', function () {
    campanaGente($this->co, 210);
    $unit = cobroSaldo($this, 210);
    $id = $this->as($this->co->owner)->postJson('/api/campaigns', campanaDatos(['variant_b' => ['subject' => 'B']]))->assertCreated()->assertJsonPath('status', 'sending')->json('id');
    $apartado = fn () => bcadd((string) DB::table('message_charges')->where('campaign_id', $id)->whereIn('status', ['reserved', 'charged'])->sum('unit_price'), '0', 4);
    expect($apartado())->toBe(bcmul($unit, '210', 4))->and(MessageWallet::available($this->tenantId))->toBe('0.0000');

    $this->as($this->co->owner)->postJson("/api/campaigns/{$id}/cancel")->assertOk()->assertJsonPath('status', 'sent');
    expect($apartado())->toBe(bcmul($unit, '84', 4))->and(MessageWallet::available($this->tenantId))->toBe(bcmul($unit, '126', 4))->and(DB::table('messages')->where('entity_id', $id)->count())->toBe(84);
    saldoCuadra($this->tenantId);
});

it('una automatización sin saldo se anota como «Sin saldo» y sigue encendida; los avisos salen gratis', function () {
    pasosOn();
    $cliente = (object) ['id' => campanaGente($this->co, 1)[0]];
    $promo = pasosRegla($this, $this->co, 'appointment_done', [pasoEnvio('promo')]);
    $aviso = pasosRegla($this, $this->co, 'appointment_done', [pasoEnvio('notice')], ['name' => 'Aviso']);
    pasosAtendida($this->co, $cliente);
    pasosCorre($this->co);
    $log = DB::table('automation_logs')->where('automation_rule_id', $promo)->first();

    expect($log->result)->toBe('skipped')->and($log->reason)->toBe('Sin saldo')
        ->and((bool) DB::table('automation_rules')->where('id', $promo)->value('is_active'))->toBeTrue()
        ->and(DB::table('automation_logs')->where('automation_rule_id', $aviso)->value('result'))->toBe('sent')
        ->and(DB::table('message_charges')->where('automation_rule_id', $aviso)->value('status'))->toBe('free');
});

it('en modo sombra anota lo que habría cobrado sin tocar el saldo ni detener envíos', function () {
    saldoOn(false);
    PlatformSetting::put([MessageCharges::SHADOW => true]);
    campanaGente($this->co, 2);
    $this->as($this->co->owner)->postJson('/api/campaigns', campanaDatos())->assertCreated();
    Messaging::process($this->tenantId);
    $reporte = MessageCharges::shadowReport(Carbon::parse('2026-01-01'), Carbon::parse('2028-01-01'));

    expect($this->enviados)->toBe(2)->and(DB::table('message_charges')->where('shadow', true)->where('status', 'charged')->count())->toBe(2)
        ->and(DB::table('message_wallet_moves')->count())->toBe(0)->and($reporte['charges'])->toBe(2)->and($reporte['sent'])->toBe(2)
        ->and(bccomp($reporte['price'], bcmul(campanaPrecio(), '2', 4), 4))->toBe(0);
    $this->artisan('wallet:shadow')->assertSuccessful();
});

it('con todo apagado no se anota ningún cargo', function () {
    saldoOn(false);
    campanaGente($this->co, 1);
    $this->as($this->co->owner)->postJson('/api/campaigns', campanaDatos())->assertCreated();
    Messaging::process($this->tenantId);
    expect($this->enviados)->toBe(1)->and(DB::table('message_charges')->count())->toBe(0);
});
