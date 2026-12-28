<?php

use App\Models\User;
use App\Support\PlatformGrowth\PlatformCampaigns;
use App\Support\PlatformGrowth\PlatformFlows;
use App\Support\PlatformGrowth\Sender;
use App\Support\PlatformInbox\Consents;
use App\Support\PlatformInbox\Settings;
use App\Models\PlatformSetting;
use App\Support\PlatformMail;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/helpers.php';

const CG = '/api/admin/platform-campaigns';

function cgOn(bool $on = true): void
{
    PlatformSetting::put([Settings::SENDING => $on]);
}

function cgLead(int $n, bool $accepts = true, array $values = []): string
{
    $email = "interesado{$n}@correo.test";
    $id = crmLead($values + ['name' => "Persona {$n}", 'phone' => '9' . str_pad((string) $n, 8, '0', STR_PAD_LEFT), 'email' => $email]);

    if ($accepts) {
        Consents::set('email', $email, true, 'test');
    }

    return $id;
}

function cgDraft(array $change = []): array
{
    return $change + ['name' => 'Novedad', 'goal' => 'custom', 'channel' => 'email', 'group' => 'leads', 'conditions' => [], 'recent_days' => 7, 'subject' => 'Hola [Nombre]', 'body' => 'Mira lo nuevo de [Producto] para [Negocio].'];
}

function cgCampaign(object $test, User $user, array $change = []): string
{
    return cbAs($test, $user)->postJson('/api/admin/platform-campaigns', cgDraft($change))->assertCreated()->json('id');
}

function cgSend(object $test, User $user, string $id, array $extra = []): \Illuminate\Testing\TestResponse
{
    $total = PlatformCampaigns::estimate(PlatformCampaigns::find($id))['cost']['total'];

    return cbAs($test, $user)->postJson("/api/admin/platform-campaigns/{$id}/send", $extra + ['expected_total' => $total]);
}

function cgTick(): void
{
    PlatformMail::$outbox = [];
    PlatformCampaigns::runDue();
    PlatformFlows::runDue();
    Sender::process();
}

function cgOutbox(): array
{
    return PlatformMail::$outbox ?? [];
}

function cgFlow(object $test, User $user, string $recipe, bool $on = true): string
{
    $id = cbAs($test, $user)->postJson('/api/admin/platform-automations', ['recipe' => $recipe])->assertCreated()->json('id');

    if ($on) {
        cbAs($test, $user)->putJson("/api/admin/platform-automations/{$id}", ['active' => true])->assertOk()->assertJsonPath('active', true);
    }

    return $id;
}

function cgRuns(string $automation): \Illuminate\Support\Collection
{
    return DB::table('platform_automation_runs')->where('automation_id', $automation)->orderBy('entered_at')->get();
}
