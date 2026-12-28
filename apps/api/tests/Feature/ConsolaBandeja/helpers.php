<?php

use App\Models\User;
use App\Support\MetaApp;
use App\Support\PlatformInbox\MetaPage;
use App\Support\PlatformWhatsApp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

require_once __DIR__ . '/../Crm/helpers.php';

const CB_SECRET = 'secreto-de-prueba-consola';
const CB_WABA = '700700700';
const CB_NUMBER = '800800800';
const CB_PAGE = '910910910';
const CB_IG = '920920920';

function cbAs(object $test, User $user): object
{
    TestCase::forgetCaches();
    $user->unsetRelations();
    \Laravel\Sanctum\Sanctum::actingAs($user, ['*']);

    return $test;
}

function cbConnect(bool $cloud = true): void
{
    MetaApp::save(['app_id' => '1', 'config_id' => '2', 'active' => true, 'coexistence' => false, 'weekly_limit' => 10], CB_SECRET);
    PlatformWhatsApp::save(['provider' => 'simulated', 'templates' => []]);

    if ($cloud) {
        DB::table('platform_integrations')->where('kind', 'whatsapp')->update(['provider' => 'cloud', 'settings' => json_encode(['phone_number_id' => CB_NUMBER, 'business_account_id' => CB_WABA, 'active' => true])]);
    }

    PlatformWhatsApp::forget();
}

function cbSimulate(array $catalog = []): void
{
    $settings = json_decode((string) DB::table('platform_integrations')->where('kind', 'whatsapp')->value('settings'), true) ?: [];
    DB::table('platform_integrations')->where('kind', 'whatsapp')->update(['provider' => 'simulated', 'settings' => json_encode(['catalog' => $catalog] + $settings)]);
    PlatformWhatsApp::forget();
}

function cbPost(object $test, string $url, array $payload, ?string $secret = CB_SECRET): TestResponse
{
    $raw = json_encode($payload);
    app('auth')->forgetGuards();

    return $test->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json'] + ($secret ? ['HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $raw, $secret)] : []), $raw);
}

function cbHook(object $test, array $value, string $waba = CB_WABA, string $number = CB_NUMBER, ?string $secret = CB_SECRET): TestResponse
{
    return cbPost($test, '/api/webhooks/platform/whatsapp', ['entry' => [['id' => $waba, 'changes' => [['field' => 'messages', 'value' => $value + ['metadata' => ['phone_number_id' => $number]]]]]]], $secret);
}

function cbWrites(object $test, string $text, string $from = '51987654321', array $extra = []): object
{
    $test->travel(2)->seconds();
    cbHook($test, ['contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Persona ' . substr($from, -3)]]], 'messages' => [$extra + ['from' => $from, 'id' => 'wamid.' . Str::random(14), 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]]]])->assertOk();

    return DB::table('platform_conversations')->where('channel', 'whatsapp')->where('external_id', $from)->first();
}

function cbMeta(object $test, array $message, string $channel = 'messenger', string $sender = '555001', ?string $secret = CB_SECRET): TestResponse
{
    $own = $channel === 'instagram' ? CB_IG : CB_PAGE;

    return cbPost($test, '/api/webhooks/platform/meta', ['object' => $channel === 'instagram' ? 'instagram' : 'page', 'entry' => [['id' => $own, 'messaging' => [[
        'sender' => ['id' => $sender], 'recipient' => ['id' => $own], 'timestamp' => now()->getTimestampMs(), 'message' => $message + ['mid' => 'm_' . Str::random(20)],
    ]]]]], $secret);
}

function cbPage(): void
{
    MetaPage::save(['page_id' => CB_PAGE, 'instagram_id' => CB_IG, 'token' => 'EAAB-prueba', 'app_secret' => CB_SECRET]);
}

function cbTemplate(string $name = 'seguimiento', string $category = 'UTILITY', int $params = 1): array
{
    return ['name' => $name, 'language' => 'es', 'status' => 'APPROVED', 'category' => $category, 'body' => 'Hola {{1}}, seguimos en contacto.', 'params' => $params];
}
