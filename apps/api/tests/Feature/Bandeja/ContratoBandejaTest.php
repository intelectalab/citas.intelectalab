<?php

use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    $this->co = $this->company();
    $this->clienta = $this->customer($this->co->tenant);
});

it('la bandeja, la conversación, la configuración y los informes siguen el contrato', function () {
    bdWhatsApp($this);
    $row = bdConversation($this, ['customer_id' => $this->clienta->id, 'source' => 'ad', 'source_detail' => json_encode(['source_id' => '77', 'headline' => 'Promo uñas']), 'first_inbound_at' => now(), 'last_inbound_at' => now()]);
    $owner = $this->co->owner;

    $settings = $this->as($owner)->getJson('/api/inbox/settings')->assertOk()->json();
    $this->assertContrato($settings, 'mensajes', 'InboxSettings');
    $category = $settings['categories'][0];
    $saved = $this->as($owner)->putJson('/api/inbox/settings', [
        'categories'    => $settings['categories'],
        'quick_replies' => [['shortcut' => 'horario', 'body' => 'Atendemos de lunes a sábado.']],
        'rules'         => [['match_field' => 'source', 'match_value' => 'ad', 'assign_to' => $owner->id]],
        'share'         => 'turns',
    ])->assertOk()->json();
    $this->assertContrato($saved, 'mensajes', 'InboxSettings');

    $this->as($owner)->postJson("/api/whatsapp/conversations/{$row}/reply", ['body' => 'Hola, ¿para qué día?'])->assertOk();
    $note = $this->as($owner)->postJson("/api/whatsapp/conversations/{$row}/notes", ['body' => 'Prefiere la tarde'])->assertCreated()->json();
    $this->assertContrato($note, 'mensajes', 'ConversationNote');
    $thread = $this->as($owner)->putJson("/api/whatsapp/conversations/{$row}", ['category_id' => $category['id'], 'assigned_to' => $owner->id])->assertOk()->json();
    $this->assertContrato($thread, 'mensajes', 'WhatsAppThread');
    expect($thread['profile']['code'])->toBe(DB::table('customers')->where('id', $this->clienta->id)->value('code'))
        ->and($thread['conversation']['category']['name'])->toBe($category['name']);

    $list = $this->as($owner)->getJson('/api/whatsapp/conversations')->assertOk()->json();
    expect($list['conversations'])->toHaveCount(1);
    $this->assertContrato($list, 'mensajes', 'WhatsAppInbox');
    $this->as($owner)->putJson('/api/inbox/spend', ['source' => 'ad', 'month' => now($this->co->tenant->zone())->format('Y-m'), 'amount' => '50.00'])->assertOk();
    $this->assertContrato($this->as($owner)->getJson('/api/inbox/sources')->assertOk()->json(), 'mensajes', 'InboxSources');

    $this->assertContrato($this->as($owner)->getJson('/api/messaging/meta')->assertOk()->json(), 'mensajes', 'MetaInboxStatus');
    bdMetaConnect($this);
    $this->assertContrato($this->as($owner)->getJson('/api/messaging/meta')->assertOk()->json(), 'mensajes', 'MetaInboxStatus');
});

it('una conversación muy larga muestra sus últimos mensajes, no los primeros', function () {
    bdWhatsApp($this);
    $row = bdConversation($this, ['customer_id' => $this->clienta->id]);
    DB::table('whatsapp_messages')->insert(collect(range(1, 505))->map(fn ($n) => [
        'id' => (string) \Illuminate\Support\Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'conversation_id' => $row, 'direction' => 'in', 'type' => 'text',
        'body' => "Mensaje {$n}", 'status' => 'received', 'created_at' => now()->subMinutes(600 - $n), 'updated_at' => now(),
    ])->all());

    $bodies = collect($this->as($this->co->owner)->getJson("/api/whatsapp/conversations/{$row}")->assertOk()->json('messages'))->pluck('body');
    expect($bodies)->toHaveCount(500)->and($bodies->last())->toBe('Mensaje 505')->and($bodies->first())->toBe('Mensaje 6');
});
