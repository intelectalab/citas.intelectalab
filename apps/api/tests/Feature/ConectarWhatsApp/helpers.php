<?php

use App\Support\MetaApp;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/../Contrato/plataforma-helpers.php';

const CW_APP = '100200300';
const CW_SECRET = 'secreto-de-plataforma-xyz';
const CW_TOKEN = 'token-de-negocio-abc';
const CW_WABA = '777000111';
const CW_PHONE = '888000222';

function cwApp(array $extra = []): void
{
    MetaApp::save($extra + ['app_id' => CW_APP, 'config_id' => '400500600', 'active' => true, 'coexistence' => false, 'weekly_limit' => 10], CW_SECRET);
}

function cwFake(object $test, array $options = []): void
{
    $test->calls = [];
    $test->meta = (object) ($options + [
        'numbers' => [['id' => CW_PHONE, 'display_phone_number' => '+51 987 111 222', 'verified_name' => 'Salón', 'status' => 'PENDING']],
        'pin' => null, 'subscribe' => true, 'exchange' => true, 'send' => null, 'templates' => [], 'template' => true,
    ]);

    Http::fake(['https://graph.facebook.com/*' => function (HttpRequest $request) use ($test) {
        $path = preg_replace('#^/v[\d.]+/#', '', (string) parse_url($request->url(), PHP_URL_PATH));
        $method = $request->method();
        $test->calls[] = ['method' => $method, 'path' => $path, 'data' => $request->data(), 'auth' => $request->header('Authorization')[0] ?? null];
        $meta = $test->meta;
        $error = fn (string $code, int $status = 400) => Http::response(['error' => ['code' => (int) $code, 'message' => 'Error ' . $code . ' con ' . CW_TOKEN]], $status);

        return match (true) {
            $path === 'oauth/access_token'            => $meta->exchange ? Http::response(['access_token' => CW_TOKEN, 'token_type' => 'bearer']) : $error('100'),
            str_ends_with($path, '/phone_numbers')    => $path === CW_WABA . '/phone_numbers' ? Http::response(['data' => $meta->numbers]) : $error('100', 403),
            str_ends_with($path, '/register')         => $meta->pin !== null && $request['pin'] !== $meta->pin ? $error('133005') : Http::response(['success' => true]),
            str_ends_with($path, '/subscribed_apps')  => $meta->subscribe ? Http::response(['success' => true]) : $error('200', 403),
            str_ends_with($path, '/smb_app_data')     => Http::response(['success' => true]),
            str_ends_with($path, '/message_templates') => $method === 'GET' ? Http::response(['data' => $meta->templates]) : ($meta->template ? Http::response(['id' => '55', 'status' => 'PENDING']) : $error('100')),
            str_ends_with($path, '/messages')         => $meta->send ? $error($meta->send) : Http::response(['messages' => [['id' => 'wamid.' . count($test->calls)]]]),
            $path === CW_APP                          => ($request->header('Authorization')[0] ?? '') === 'Bearer ' . CW_APP . '|' . CW_SECRET ? Http::response(['id' => CW_APP, 'name' => 'CitasPro']) : $error('190', 401),
            default                                   => Http::response(['id' => $path, 'display_phone_number' => '+51 987 111 222', 'verified_name' => 'Salón']),
        };
    }]);
}

function cwState(object $test, object $co): string
{
    return cwAs($test, $co->owner)->getJson('/api/integrations/whatsapp/signup')->assertOk()->json('state');
}

function cwFinish(object $test, object $co, array $extra = []): \Illuminate\Testing\TestResponse
{
    $state = $extra['state'] ?? cwState($test, $co);

    return cwAs($test, $co->owner)->postJson('/api/integrations/whatsapp/signup', $extra + [
        'code' => 'codigo-de-meta', 'waba_id' => CW_WABA, 'phone_number_id' => CW_PHONE, 'state' => $state,
    ]);
}

function cwHook(object $test, string $url, array $entry, string $secret = CW_SECRET): \Illuminate\Testing\TestResponse
{
    \Tests\TestCase::forgetCaches();
    $raw = json_encode(['object' => 'whatsapp_business_account', 'entry' => [$entry]]);

    return $test->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $raw, $secret)], $raw);
}

function cwEvent(object $test, array $value, string $field = 'account_update', string $waba = CW_WABA): \Illuminate\Testing\TestResponse
{
    return cwHook($test, '/api/webhooks/platform/whatsapp', ['id' => $waba, 'time' => now()->addSecond()->timestamp, 'changes' => [['field' => $field, 'value' => $value]]]);
}

function cwTenantHook(object $test, object $co, array $value, string $waba = CW_WABA, string $secret = CW_SECRET, string $phone = CW_PHONE): \Illuminate\Testing\TestResponse
{
    return cwHook($test, "/api/webhooks/whatsapp/{$co->tenant->id}", ['id' => $waba, 'changes' => [['field' => 'messages', 'value' => $value + ['metadata' => ['phone_number_id' => $phone]]]]], $secret);
}

function cwText(string $text): array
{
    return ['contacts' => [['wa_id' => '51987654321', 'profile' => ['name' => 'Lucía']]], 'messages' => [['from' => '51987654321', 'id' => 'wamid.IN' . uniqid(), 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]]]];
}

function cwManual(object $test, object $co, array $extra = []): \Illuminate\Testing\TestResponse
{
    return cwAs($test, $co->owner)->putJson('/api/messaging/whatsapp', $extra + [
        'provider' => 'cloud', 'phone_number_id' => '1234567890', 'business_account_id' => '555',
        'token' => 'token-manual', 'app_secret' => 'secreto-manual', 'verify_token' => 'verificar-manual',
    ]);
}

function cwSettings(object $co): array
{
    return json_decode((string) DB::table('tenant_integrations')->where('tenant_id', $co->tenant->id)->where('kind', 'whatsapp')->value('settings'), true) ?: [];
}

function cwRow(object $co): ?object
{
    return DB::table('tenant_integrations')->where('tenant_id', $co->tenant->id)->where('kind', 'whatsapp')->first();
}

function cwAs(object $test, object $user): object
{
    \Tests\TestCase::forgetCaches();
    $user->unsetRelations();
    \Laravel\Sanctum\Sanctum::actingAs($user, ['*']);

    return $test;
}
