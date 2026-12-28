<?php

use App\Support\PlatformGrowth\Recipes;

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/crecer.php';

it('las respuestas de la bandeja y del chat siguen el contrato', function () {
    cbConnect();
    $ana = crmUser();
    $row = cbWrites($this, 'Hola, ¿cuánto cuesta?');
    $get = fn (string $url) => cbAs($this, $ana)->getJson("/api/admin/inbox{$url}")->assertOk()->json();

    $this->assertContrato($get(''), 'consola-bandeja', 'PlatformInbox');
    $this->assertContrato($get("/{$row->id}"), 'consola-bandeja', 'PlatformThread');
    $this->assertContrato($get('/settings'), 'consola-bandeja', 'PlatformInboxSettings');
    $this->assertContrato($get('/options'), 'consola-bandeja', 'PlatformInboxOptions');
    $this->assertContrato($get('/channels'), 'consola-bandeja', 'PlatformChannels');
    $this->assertContrato($get('/waiting'), 'consola-bandeja', 'WaitingConversations');

    $token = $this->postJson('/api/web/chat', ['name' => 'Rosa', 'phone' => '999888777', 'person' => true, 'consent' => true, 'transcript' => [['from' => 'bot', 'text' => 'Hola']]])->assertCreated()->json('token');
    $this->assertContrato($this->withHeader('X-Chat-Token', $token)->getJson('/api/web/chat/messages')->assertOk()->json(), 'consola-bandeja', 'SiteChatMessages');
});

it('las respuestas de campañas y automatizaciones siguen el contrato', function () {
    cgOn();
    cgLead(1);
    $ana = crmUser();
    $id = cgCampaign($this, $ana);
    $get = fn (string $url) => cbAs($this, $ana)->getJson($url)->assertOk()->json();

    $this->assertContrato($get(CG . '/options'), 'consola-bandeja', 'PlatformCampaignOptions');
    $this->assertContrato($get(CG), 'consola-bandeja', 'PlatformCampaigns');
    $this->assertContrato($get(CG . "/{$id}"), 'consola-bandeja', 'PlatformCampaign');
    $this->assertContrato(cbAs($this, $ana)->postJson(CG . '/audience', ['group' => 'leads', 'channel' => 'email'])->assertOk()->json(), 'consola-bandeja', 'PlatformAudience');
    cgSend($this, $ana, $id)->assertOk();
    cgTick();
    $this->assertContrato($get(CG . "/{$id}/recipients"), 'consola-bandeja', 'CampaignRecipients');

    $flows = '/api/admin/platform-automations';
    $flow = cbAs($this, $ana)->postJson($flows, ['recipe' => Recipes::keys()[0]])->assertCreated()->json();
    $this->assertContrato($flow, 'consola-bandeja', 'PlatformAutomation');
    $this->assertContrato($get($flows), 'consola-bandeja', 'PlatformAutomations');
    $this->assertContrato($get("{$flows}/options"), 'consola-bandeja', 'PlatformAutomationOptions');
    $this->assertContrato(cbAs($this, $ana)->postJson("{$flows}/estimate", ['trigger_event' => $flow['trigger_event'], 'steps' => $flow['steps']])->assertOk()->json(), 'consola-bandeja', 'AutomationEstimate');
});
