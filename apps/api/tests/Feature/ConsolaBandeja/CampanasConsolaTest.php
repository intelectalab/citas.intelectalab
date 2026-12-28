<?php

use App\Support\PlatformGrowth\Audience;
use App\Support\PlatformGrowth\PlatformCampaigns;
use App\Support\PlatformGrowth\Sender;
use App\Support\PlatformInbox\Consents;
use App\Support\Rls;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/crecer.php';


it('quienes la reciben más quienes no suman el total, con un motivo por persona', function () {
    foreach (range(1, 5) as $n) {
        cgLead($n);
    }
    cgLead(6, false);
    cgLead(7, true, ['email' => null]);
    cgLead(8, true, ['email' => 'interesado1@correo.test']);
    Consents::set('email', 'interesado2@correo.test', false, 'baja');
    $out = cbAs($this, crmUser())->postJson(CG . '/audience', ['group' => 'leads', 'channel' => 'email'])->assertOk()->json();
    expect($out['total'])->toBe(8)->and($out['eligible'])->toBe(4)->and($out['excluded'])->toBe(4)
        ->and(array_sum(array_column($out['reasons'], 'total')))->toBe(4)->and($out['cost'])->not->toHaveKey('price');
});

it('los grupos separan interesados, pruebas, activos y quien no entra, y nunca llegan a clientes de un negocio', function () {
    $trial = $this->company(['trial' => true]);
    $active = $this->company();
    $this->customer($active->tenant);
    DB::table('subscriptions')->where('tenant_id', $active->tenant->id)->update(['status' => 'active', 'ends_at' => now()->addDays(20)]);
    DB::table('users')->where('id', $active->owner->id)->update(['last_login_at' => now()->subDays(9)]);
    DB::table('users')->where('id', $trial->owner->id)->update(['last_login_at' => now()]);
    cgLead(1);
    \App\Support\Subscriptions::forget($active->tenant->id);
    $ids = fn (string $group, array $conditions = []) => Audience::people($group, $conditions)->pluck('id')->all();
    expect($ids('trial'))->toBe([$trial->tenant->id])->and($ids('active'))->toBe([$active->tenant->id])->and($ids('idle'))->toBe([$active->tenant->id])->and($ids('leads'))->toHaveCount(1)
        ->and(Audience::people('active')->pluck('email')->all())->toBe([mb_strtolower($active->owner->email)])
        ->and($ids('idle', [['field' => 'days_away', 'op' => 'gte', 'value' => 15]]))->toBe([])
        ->and($ids('active', [['field' => 'cycle', 'op' => 'is', 'value' => 'monthly']]))->toBe([$active->tenant->id])
        ->and($ids('active', [['field' => 'unused', 'op' => 'is', 'value' => 'marketing']]))->toBe([$active->tenant->id]);
});

it('las condiciones raras, de más o de otro grupo no se guardan', function () {
    $ana = crmUser();
    $bad = fn (array $conditions) => cbAs($this, $ana)->postJson(CG . '/audience', ['group' => 'leads', 'channel' => 'email', 'conditions' => $conditions])->assertUnprocessable();
    $bad([['field' => 'plan', 'op' => 'is', 'value' => 'x']]);
    $bad([['field' => 'age_days', 'op' => 'gte', 'value' => 'mucho']]);
    $bad(array_fill(0, 6, ['field' => 'age_days', 'op' => 'gte', 'value' => 1]));
});

it('nace apagada: no deja enviar mientras los envíos estén apagados', function () {
    cgLead(1);
    $ana = crmUser();
    $id = cgCampaign($this, $ana);
    cgSend($this, $ana, $id)->assertUnprocessable();
    cgTick();
    expect(cgOutbox())->toBe([])->and(DB::table('platform_campaigns')->value('status'))->toBe('draft');
});

it('envía una vez a cada persona, con su nombre y el enlace para no recibir más', function () {
    cgOn();
    foreach (range(1, 3) as $n) {
        cgLead($n);
    }
    $ana = crmUser();
    $id = cgCampaign($this, $ana);
    cgSend($this, $ana, $id)->assertOk()->assertJsonPath('status', 'sending');
    cgSend($this, $ana, $id)->assertUnprocessable();
    cgTick();
    expect(cgOutbox())->toHaveCount(3);
    cgTick();
    expect(cgOutbox())->toBe([])->and(DB::table('platform_messages')->where('campaign_id', $id)->where('status', 'sent')->count())->toBe(3)->and(DB::table('platform_messages')->value('body'))->toContain('/promociones/baja/');
    $show = cbAs($this, $ana)->getJson(CG . "/{$id}")->assertOk();
    expect($show->json('status'))->toBe('sent')->and($show->json('results.sent'))->toBe(3);
    cbAs($this, $ana)->getJson(CG . "/{$id}/recipients?status=sent")->assertOk()->assertJsonCount(3, 'items');
});

it('si el costo cambió mientras se revisaba, no envía nada', function () {
    cgOn();
    cgLead(1);
    $ana = crmUser();
    $id = cgCampaign($this, $ana);
    cbAs($this, $ana)->postJson(CG . "/{$id}/send", ['expected_total' => '999'])->assertStatus(409)->assertJsonPath('code', 'QUOTE_CHANGED');
    expect(DB::table('platform_messages')->count())->toBe(0)->and(DB::table('platform_campaigns')->value('status'))->toBe('draft');
});

it('fuera del horario espera a las 9 de la mañana', function () {
    config(['promotions.from' => 9, 'promotions.until' => 20]);
    $this->travelTo(now('America/Lima')->setTime(22, 0));
    cgOn();
    cgLead(1);
    $ana = crmUser();
    cgSend($this, $ana, cgCampaign($this, $ana))->assertOk();
    cgTick();
    expect(cgOutbox())->toBe([]);
    $this->travelTo(now('America/Lima')->addDay()->setTime(9, 1));
    cgTick();
    expect(cgOutbox())->toHaveCount(1);
});

it('programada sale a su hora, cancelada no sale', function () {
    cgOn();
    cgLead(1);
    $ana = crmUser();
    $first = cgCampaign($this, $ana);
    cgSend($this, $ana, $first, ['scheduled_at' => now()->addHours(2)->toIso8601String()])->assertOk()->assertJsonPath('status', 'scheduled');
    cgTick();
    expect(cgOutbox())->toBe([]);
    cbAs($this, $ana)->postJson(CG . "/{$first}/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
    $this->travel(3)->hours();
    cgTick();
    expect(cgOutbox())->toBe([]);
    $second = cbAs($this, $ana)->postJson(CG . "/{$first}/duplicate")->assertCreated()->json('id');
    cgSend($this, $ana, $second)->assertOk();
    cgTick();
    expect(cgOutbox())->toHaveCount(1);
});

it('quien ya recibió una promoción esta semana queda fuera', function () {
    cgOn();
    cgLead(1);
    $ana = crmUser();
    cgSend($this, $ana, cgCampaign($this, $ana))->assertOk();
    cgTick();
    cbAs($this, $ana)->postJson(CG . '/audience', ['group' => 'leads', 'channel' => 'email'])->assertOk()->assertJsonPath('eligible', 0);
    $this->travel(8)->days();
    cbAs($this, $ana)->postJson(CG . '/audience', ['group' => 'leads', 'channel' => 'email'])->assertOk()->assertJsonPath('eligible', 1);
});

it('compara dos mensajes: con poca gente van mitades y con 200 primero va una prueba y a las 4 horas el mejor', function () {
    cgOn();
    $ana = crmUser();
    foreach (range(1, 10) as $n) {
        cgLead($n);
    }
    $id = cgCampaign($this, $ana, ['variant_b' => ['subject' => 'Otro asunto']]);
    cgSend($this, $ana, $id)->assertOk();
    expect(DB::table('platform_messages')->where('campaign_id', $id)->where('variant', 'a')->count())->toBe(5)->and(DB::table('platform_messages')->where('variant', 'b')->count())->toBe(5);

    DB::table('platform_messages')->delete();
    foreach (range(11, 200) as $n) {
        cgLead($n);
    }
    $id = cgCampaign($this, $ana, ['variant_b' => ['subject' => 'Otro asunto']]);
    cgSend($this, $ana, $id)->assertOk();
    $of = fn (?string $variant) => DB::table('platform_messages')->where('campaign_id', $id)->where('variant', $variant)->count();
    expect($of('a'))->toBe(40)->and($of('b'))->toBe(40)->and($of(null))->toBe(120);
    cgTick();
    expect(cgOutbox())->toHaveCount(80);
    DB::table('platform_messages')->where('campaign_id', $id)->where('variant', 'b')->limit(5)->pluck('id')->each(fn ($one) => Sender::opened($one));
    $this->travel(5)->hours();
    cgTick();
    expect(cgOutbox())->toHaveCount(120)->and($of('b'))->toBe(160)->and(DB::table('platform_campaigns')->where('id', $id)->value('ab_winner'))->toBe('b');
});

it('reenvía una sola vez, después de 2 días y solo a quien no la leyó', function () {
    cgOn();
    foreach (range(1, 3) as $n) {
        cgLead($n);
    }
    $ana = crmUser();
    $id = cgCampaign($this, $ana);
    cgSend($this, $ana, $id)->assertOk();
    cgTick();
    PlatformCampaigns::runDue();
    cbAs($this, $ana)->postJson(CG . "/{$id}/resend")->assertUnprocessable();
    Sender::opened((string) DB::table('platform_messages')->where('campaign_id', $id)->value('id'));
    $this->travel(49)->hours();
    cbAs($this, $ana)->postJson(CG . "/{$id}/resend")->assertCreated();
    cgTick();
    expect(cgOutbox())->toHaveCount(2);
    cbAs($this, $ana)->postJson(CG . "/{$id}/resend")->assertUnprocessable();
});

it('la baja se respeta en el mismo momento y se puede deshacer desde el mismo enlace', function () {
    cgOn();
    cgLead(1);
    $ana = crmUser();
    $id = cgCampaign($this, $ana);
    cgSend($this, $ana, $id, ['scheduled_at' => now()->addHour()->toIso8601String()])->assertOk();
    $this->travel(2)->hours();
    PlatformCampaigns::runDue();
    $message = DB::table('platform_messages')->where('campaign_id', $id)->value('id');
    app('auth')->forgetGuards();
    $this->getJson("/api/promotions/unsubscribe/{$message}")->assertOk()->assertJsonPath('unsubscribed', false)->assertJsonPath('name', 'Persona');
    $this->postJson("/api/promotions/unsubscribe/{$message}")->assertOk()->assertJsonPath('unsubscribed', true)->assertJsonPath('can_undo', true);
    Rls::platform();
    cgTick();
    expect(cgOutbox())->toBe([])->and(DB::table('platform_messages')->where('id', $message)->value('status'))->toBe('not_sent');
    app('auth')->forgetGuards();
    $this->postJson("/api/promotions/unsubscribe/{$message}/undo")->assertOk()->assertJsonPath('unsubscribed', false);
    expect(Consents::granted('email', 'interesado1@correo.test'))->toBeTrue();
});

it('por WhatsApp solo sale con una plantilla aprobada y no toca el saldo de nadie', function () {
    Http::preventStrayRequests();
    cbConnect(false);
    cbSimulate([cbTemplate('novedad', 'MARKETING')]);
    cgOn();
    crmLead(['phone' => '987000111', 'email' => null]);
    Consents::set('whatsapp', '987000111', true, 'test');
    $ana = crmUser();
    $bad = cgCampaign($this, $ana, ['channel' => 'whatsapp', 'whatsapp' => ['name' => 'inventada', 'language' => 'es', 'params' => ['Nombre']]]);
    cgSend($this, $ana, $bad)->assertUnprocessable();
    $id = cgCampaign($this, $ana, ['channel' => 'whatsapp', 'whatsapp' => ['name' => 'novedad', 'language' => 'es', 'params' => ['Nombre']]]);
    cgSend($this, $ana, $id)->assertOk();
    cgTick();
    $row = DB::table('platform_messages')->where('campaign_id', $id)->first();
    expect($row->status)->toBe('simulated')->and($row->body)->toBe('Hola Rosa, seguimos en contacto.')->and(DB::table('message_wallet_moves')->count())->toBe(0)->and(DB::table('message_charges')->count())->toBe(0);
});

it('cuenta respuestas y primeras ventas, y no cuenta una renovación', function () {
    cgOn();
    $co = $this->company(['trial' => true]);
    Consents::set('email', $co->owner->email, true, 'test');
    $ana = crmUser();
    $id = cgCampaign($this, $ana, ['group' => 'trial']);
    cgSend($this, $ana, $id)->assertOk();
    cgTick();
    $sub = \App\Support\Subscriptions::latest($co->tenant->id);
    $pay = fn ($at) => DB::table('plan_payments')->insert(['tenant_id' => $co->tenant->id, 'subscription_id' => $sub->id, 'plan_id' => $sub->plan_id, 'billing_cycle' => 'monthly', 'kind' => 'link', 'status' => 'paid', 'amount' => 100, 'currency' => 'PEN', 'provider' => 'simulated', 'paid_at' => $at]);
    $pay(now()->addDay());
    expect(PlatformCampaigns::results($id)['sales'])->toBe(1);
    $pay(now()->subDays(3));
    expect(PlatformCampaigns::results($id)['sales'])->toBe(0);
});

it('solo un administrador de la plataforma ve o envía campañas', function () {
    $support = crmUser('Sol', true);
    foreach ([CG, CG . '/options', '/api/admin/platform-automations', '/api/admin/platform-automations/options'] as $url) {
        cbAs($this, $support)->getJson($url)->assertForbidden();
        cbAs($this, $this->company()->owner)->getJson($url)->assertForbidden();
        cbAs($this, crmUser())->getJson($url)->assertOk();
    }
});

it('al crear la cuenta la casilla de promociones va aparte de los términos', function () {
    crmSignup($this, ['email' => 'uno@correo.test'])->assertSuccessful();
    Rls::platform();
    expect(DB::table('platform_contact_consents')->count())->toBe(0);
    crmSignup($this, ['email' => 'dos@correo.test', 'ruc' => '20123456794', 'phone' => '987654300', 'accept_promotions' => true])->assertSuccessful();
    Rls::platform();
    expect(Consents::granted('email', 'dos@correo.test'))->toBeTrue()->and(Consents::granted('whatsapp', '987654300'))->toBeTrue();
});
