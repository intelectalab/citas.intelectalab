<?php

use App\Models\Tenant;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

const BD_SECRET = 'secreto-de-prueba-bandeja';
const BD_PAGE = '100200300400';
const BD_IG = '178400500600';

function bdAs(object $test, object $user): object
{
    \Tests\TestCase::forgetCaches();
    $user->unsetRelations();
    \Laravel\Sanctum\Sanctum::actingAs($user, ['*']);

    return $test;
}

function bdWhatsApp(object $test, bool $simulated = true): void
{
    bdAs($test, $test->co->owner)->putJson('/api/messaging/whatsapp', $simulated ? ['provider' => 'simulated'] : [
        'provider' => 'cloud', 'phone_number_id' => '1234567890', 'business_account_id' => '555', 'token' => 'EAA-prueba', 'app_secret' => BD_SECRET, 'verify_token' => 'verifica-prueba',
    ])->assertOk();
}

function bdSign(object $test, string $url, array $payload, ?string $secret = BD_SECRET): \Illuminate\Testing\TestResponse
{
    $raw = json_encode($payload);
    $fake = [\App\Support\Assistant\FakeProvider::$answers, \App\Support\Assistant\FakeProvider::$category, \App\Support\Assistant\FakeProvider::$received, \App\Support\Assistant\FakeProvider::$classified];
    \Tests\TestCase::forgetCaches();
    [\App\Support\Assistant\FakeProvider::$answers, \App\Support\Assistant\FakeProvider::$category, \App\Support\Assistant\FakeProvider::$received, \App\Support\Assistant\FakeProvider::$classified] = $fake;

    return $test->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json'] + ($secret ? ['HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $raw, $secret)] : []), $raw);
}

function bdInbound(object $test, string $text, array $extra = [], string $from = '51987654321', ?string $id = null): object
{
    $test->travel(2)->seconds();
    $message = $extra + ['from' => $from, 'id' => $id ?? 'wamid.' . Str::random(14), 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]];
    bdSign($test, "/api/webhooks/whatsapp/{$test->co->tenant->id}", ['entry' => [['changes' => [['value' => ['contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Persona ' . substr($from, -3)]]], 'messages' => [$message]]]]]]])->assertOk();

    return DB::table('whatsapp_conversations')->where('tenant_id', $test->co->tenant->id)->where('phone', $from)->first();
}

function bdMetaConnect(object $test): void
{
    bdAs($test, $test->co->owner)->putJson('/api/messaging/meta', ['page_id' => BD_PAGE, 'instagram_id' => BD_IG, 'token' => 'EAAB-token-pagina-9876', 'app_secret' => BD_SECRET])->assertOk();
}

function bdMeta(object $test, array $message, string $channel = 'messenger', string $sender = '555001', ?string $secret = BD_SECRET): \Illuminate\Testing\TestResponse
{
    $own = $channel === 'instagram' ? BD_IG : BD_PAGE;

    return bdSign($test, "/api/webhooks/meta/{$test->co->tenant->id}", ['object' => $channel === 'instagram' ? 'instagram' : 'page', 'entry' => [['id' => $own, 'time' => now()->getTimestampMs(), 'messaging' => [[
        'sender' => ['id' => $sender], 'recipient' => ['id' => $own], 'timestamp' => now()->getTimestampMs(), 'message' => $message + ['mid' => 'm_' . Str::random(20)],
    ]]]]], $secret);
}

function bdConversation(object $test, array $values = []): string
{
    $id = (string) Str::uuid();
    DB::table('whatsapp_conversations')->insert($values + ['id' => $id, 'tenant_id' => $test->co->tenant->id, 'phone' => '519' . random_int(10000000, 99999999), 'status' => 'open', 'last_message_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

    return $values['id'] ?? $id;
}

function bdShare(object $test, string $share = 'turns', array $rules = []): void
{
    $current = bdAs($test, $test->co->owner)->getJson('/api/inbox/settings')->assertOk()->json();
    bdAs($test, $test->co->owner)->putJson('/api/inbox/settings', ['categories' => $current['categories'], 'quick_replies' => $current['quick_replies'], 'rules' => $rules, 'share' => $share])->assertOk();
}

function bdCategory(object $test, string $name): string
{
    \App\Support\Inbox\Categories::ensure($test->co->tenant->id);

    return DB::table('conversation_categories')->where('tenant_id', $test->co->tenant->id)->where('name', $name)->value('id');
}

function bdGraphPosts(): \Illuminate\Support\Collection
{
    return Http::recorded(fn (HttpRequest $r) => $r->method() === 'POST' && str_contains($r->url(), 'graph.facebook.com'))->map(fn ($pair) => $pair[0]);
}

function bdRow(string $id): object
{
    return DB::table('whatsapp_conversations')->where('id', $id)->first();
}
