<?php

use App\Support\Assistant\FakeProvider;
use App\Support\Meta\GraphClient;
use App\Support\Meta\MetaInbox;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    Http::preventStrayRequests();
    \Illuminate\Support\Facades\Storage::fake(\App\Support\Files::name());
    $this->co = $this->company();
    bdMetaConnect($this);
    Http::fake([
        'https://graph.facebook.com/*/messages' => fn () => Http::response(['recipient_id' => '555001', 'message_id' => 'm_out_' . uniqid()]),
        'https://graph.facebook.com/*/subscribed_apps' => Http::response(['success' => true]),
        'https://graph.facebook.com/*' => fn (HttpRequest $r) => Http::response(str_contains($r->url(), '/' . BD_PAGE . '?') ? ['name' => 'Bella Estética', 'instagram_business_account' => ['id' => BD_IG]] : ['first_name' => 'Zoe', 'last_name' => 'Ramos', 'name' => 'Zoe Ramos']),
        'https://scontent.fbcdn.net/*' => Http::response('imagen', 200, ['Content-Type' => 'image/jpeg']),
    ]);
});

afterEach(function () {
    FakeProvider::$answers = [];
    FakeProvider::$category = '';
});

it('una firma mala, vacía o de otra clave da 403 y no guarda nada', function () {
    $count = fn () => [DB::table('whatsapp_conversations')->count(), DB::table('whatsapp_messages')->count(), DB::table('integration_logs')->count(), DB::table('user_notifications')->count()];
    $before = $count();
    bdMeta($this, ['text' => 'Hola'], secret: 'otra-clave')->assertForbidden();
    bdMeta($this, ['text' => 'Hola'], secret: null)->assertForbidden();
    expect($count())->toBe($before);
    DB::table('tenant_integrations')->where('kind', 'meta')->update(['credentials' => null]);
    bdMeta($this, ['text' => 'Hola'], secret: '')->assertForbidden();
    expect($count())->toBe($before);
});

it('guarda Instagram y Messenger en la misma bandeja y un aviso repetido deja un solo mensaje', function () {
    bdMeta($this, ['text' => 'Hola', 'mid' => 'm_uno'])->assertOk()->assertJsonPath('messages', 1);
    bdMeta($this, ['text' => 'Hola', 'mid' => 'm_uno'])->assertOk()->assertJsonPath('messages', 0);
    bdMeta($this, ['text' => 'Buenas'], 'instagram', '777')->assertOk();
    $list = collect(bdAs($this, $this->co->owner)->getJson('/api/whatsapp/conversations')->assertOk()->json('conversations'))->keyBy('channel');
    expect(DB::table('whatsapp_messages')->count())->toBe(2)
        ->and($list['messenger']['contact_name'])->toBe('Zoe Ramos')->and($list['messenger']['channel_label'])->toBe('Messenger')
        ->and($list['instagram']['phone'])->toBe('')->and($list['instagram']['source_label'])->toBe('Escribió directo');
});

it('ignora ecos, lo enviado por la propia página y avisos de otra página', function () {
    bdMeta($this, ['text' => 'Eco', 'is_echo' => true])->assertOk();
    bdMeta($this, ['text' => 'Propio'], 'messenger', BD_PAGE)->assertOk();
    bdSign($this, "/api/webhooks/meta/{$this->co->tenant->id}", ['object' => 'page', 'entry' => [['id' => '999', 'messaging' => [['sender' => ['id' => '1'], 'message' => ['mid' => 'x', 'text' => 'Ajeno']]]]]])->assertOk();
    expect(DB::table('whatsapp_conversations')->count())->toBe(0);
});

it('un anuncio de Meta deja su origen', function () {
    bdMeta($this, ['text' => 'Info', 'referral' => ['source' => 'ADS', 'type' => 'OPEN_THREAD', 'ad_id' => '88', 'ads_context_data' => ['ad_title' => 'Láser 2x1']]])->assertOk();
    $row = DB::table('whatsapp_conversations')->first();
    expect($row->source)->toBe('ad')->and(json_decode($row->source_detail, true)['headline'])->toBe('Láser 2x1');
});

it('responde solo dentro de 24 horas y en partes de 950', function () {
    bdMeta($this, ['text' => 'Hola'])->assertOk();
    $id = DB::table('whatsapp_conversations')->value('id');
    bdAs($this, $this->co->owner)->postJson("/api/whatsapp/conversations/{$id}/reply", ['body' => trim(str_repeat('palabra ', 250))])->assertOk();
    $texts = bdGraphPosts()->filter(fn ($r) => str_ends_with($r->url(), '/messages'))->map(fn ($r) => $r['message']['text']);
    expect($texts)->toHaveCount(3)->and($texts->max(fn ($t) => mb_strlen($t)))->toBeLessThanOrEqual(950)
        ->and(preg_replace('/\s+/', ' ', $texts->implode(' ')))->toBe(trim(str_repeat('palabra ', 250)))
        ->and(bdRow($id)->assigned_to)->toBe($this->co->owner->id);
    DB::table('whatsapp_conversations')->update(['last_inbound_at' => now()->subHours(25)]);
    bdAs($this, $this->co->owner)->postJson("/api/whatsapp/conversations/{$id}/reply", ['body' => 'Tarde'])->assertUnprocessable();
    expect(bdGraphPosts()->filter(fn ($r) => str_ends_with($r->url(), '/messages')))->toHaveCount(3)
        ->and(MetaInbox::parts(str_repeat('a', 2000)))->toHaveCount(3);
});

it('la IA responde textos; una imagen queda para el equipo', function () {
    config(['services.assistant.provider' => 'fake']);
    $this->setRules($this->co->tenant, ['assistant.enabled' => true]);
    FakeProvider::$answers = [['action' => 'reply', 'text' => 'Hola, ¿qué servicio buscas?']];
    bdMeta($this, ['text' => 'Hola'])->assertOk();
    expect(DB::table('whatsapp_messages')->where('by_assistant', true)->value('body'))->toBe('Hola, ¿qué servicio buscas?');
    bdMeta($this, ['attachments' => [['type' => 'image', 'payload' => ['url' => 'https://scontent.fbcdn.net/a.jpg']]]])->assertOk();
    $row = DB::table('whatsapp_conversations')->first();
    expect($row->status)->toBe('needs_human')->and(DB::table('whatsapp_messages')->where('body', '[Imagen]')->value('media_path'))->not->toBeNull();
});

it('la conexión se guarda cifrada, muestra solo los últimos 4 y conserva el secreto si va vacío', function () {
    $saved = bdAs($this, $this->co->owner)->putJson('/api/messaging/meta', ['page_id' => BD_PAGE, 'instagram_id' => null, 'token' => '', 'app_secret' => ''])->assertOk()->json();
    $row = DB::table('tenant_integrations')->where('kind', 'meta')->first();
    expect($saved['connected'])->toBeTrue()->and($saved['token_saved'])->toEndWith('9876')->and(json_encode($saved))->not->toContain('EAAB')
        ->and($row->credentials)->not->toContain('EAAB')
        ->and(DB::table('audit_events')->where('action', 'like', 'inbox.meta%')->get()->toJson())->not->toContain('EAAB');
    bdAs($this, $this->co->owner)->postJson('/api/messaging/meta/test')->assertOk()->assertJsonPath('test_ok', true)->assertJsonPath('page_name', 'Bella Estética');
    expect(bdGraphPosts()->contains(fn ($r) => str_ends_with($r->url(), '/subscribed_apps') && $r['subscribed_fields'] === 'messages'))->toBeTrue();
    $token = MetaInbox::config($this->co->tenant->id)['verify_token'];
    $this->get("/api/webhooks/meta/{$this->co->tenant->id}?hub.mode=subscribe&hub.verify_token={$token}&hub.challenge=abc")->assertOk()->assertSee('abc');
    $this->get("/api/webhooks/meta/{$this->co->tenant->id}?hub.mode=subscribe&hub.verify_token=malo&hub.challenge=abc")->assertForbidden();
    bdAs($this, $this->staff($this->co, 'reception'))->getJson('/api/messaging/meta')->assertForbidden();
    bdMeta($this, ['text' => 'Hola'])->assertOk();
    bdAs($this, $this->co->owner)->deleteJson('/api/messaging/meta')->assertNoContent();
    expect(DB::table('whatsapp_conversations')->count())->toBe(1);
});

it('solo descarga archivos de Meta y por https', function () {
    expect(GraphClient::safeMediaUrl('https://scontent.fbcdn.net/a.jpg'))->toBeTrue()
        ->and(GraphClient::safeMediaUrl('http://scontent.fbcdn.net/a.jpg'))->toBeFalse()
        ->and(GraphClient::safeMediaUrl('https://fbcdn.net.malo.test/a'))->toBeFalse()
        ->and(GraphClient::safeMediaUrl('https://127.0.0.1/a'))->toBeFalse()
        ->and(GraphClient::safeMediaUrl('https://x@fbcdn.net/a'))->toBeFalse();
});
