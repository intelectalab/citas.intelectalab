<?php

use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/helpers.php';

function cbChat(object $test, array $extra = []): string
{
    app('auth')->forgetGuards();

    return $test->postJson('/api/web/chat', $extra + ['name' => 'Rosa', 'phone' => '999888777', 'person' => true, 'consent' => true, 'transcript' => [['from' => 'bot', 'text' => 'Hola, te ayudo'], ['from' => 'user', 'text' => '¿Emite boletas?']]])->assertCreated()->json('token');
}

it('el visitante y el equipo conversan en la misma bandeja', function () {
    $token = cbChat($this);
    $row = DB::table('platform_conversations')->first();
    expect($row->channel)->toBe('web')->and($row->status)->toBe('needs_human')->and($row->source)->toBe('web')->and($row->external_id)->not->toBe($token);

    $this->withHeader('X-Chat-Token', $token)->postJson('/api/web/chat/messages', ['text' => '¿Hola?'])->assertCreated();
    cbAs($this, crmUser('Ana', true))->postJson("/api/admin/inbox/{$row->id}/messages", ['body' => 'Hola Rosa, soy Ana'])->assertCreated();
    app('auth')->forgetGuards();
    $messages = $this->withHeader('X-Chat-Token', $token)->getJson('/api/web/chat/messages')->assertOk()->json('messages');
    expect(array_column($messages, 'from'))->toBe(['bot', 'me', 'me', 'me', 'team'])->and($messages[4]['name'])->toBe('Ana')->and($messages[4]['text'])->toBe('Hola Rosa, soy Ana');
});

it('sin su clave nadie lee el chat, y las notas internas no se le muestran', function () {
    $token = cbChat($this);
    $row = DB::table('platform_conversations')->first();
    cbAs($this, crmUser())->postJson("/api/admin/inbox/{$row->id}/notes", ['body' => 'Cliente difícil'])->assertCreated();
    app('auth')->forgetGuards();
    expect($this->withHeader('X-Chat-Token', $token)->getJson('/api/web/chat/messages')->getContent())->not->toContain('difícil');
    $this->withHeader('X-Chat-Token', str_repeat('a', 48))->getJson('/api/web/chat/messages')->assertNotFound();
    $this->withHeader('X-Chat-Token', $row->external_id)->getJson('/api/web/chat/messages')->assertNotFound();
    $this->flushHeaders()->getJson('/api/web/chat/messages')->assertNotFound();
});

it('pone un tope de mensajes por visitante', function () {
    config(['inbox.chat_messages' => 3]);
    $token = cbChat($this);
    $this->withHeader('X-Chat-Token', $token)->postJson('/api/web/chat/messages', ['text' => 'uno'])->assertCreated();
    $this->withHeader('X-Chat-Token', $token)->postJson('/api/web/chat/messages', ['text' => 'dos'])->assertStatus(429);
});

it('el chat vence y deja de abrirse', function () {
    $token = cbChat($this);
    $this->travel(31)->days();
    $this->withHeader('X-Chat-Token', $token)->getJson('/api/web/chat/messages')->assertNotFound();
});

it('no muestra al visitante que ya hay una empresa con ese teléfono y no la une sola', function () {
    $co = $this->company();
    $co->owner->forceFill(['phone' => '999888777'])->saveQuietly();
    cbChat($this);
    expect(DB::table('platform_conversations')->value('tenant_ref'))->toBeNull();
});
