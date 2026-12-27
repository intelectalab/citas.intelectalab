<?php

use App\Http\Controllers\Api\MessageController;
use App\Models\PlatformSetting;
use App\Support\Flows\FlowEngine;
use App\Support\Rls;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function pasosOn(bool $on = true): void
{
    PlatformSetting::put(['growth.flows' => $on]);
}

function pasosCorreo(string $tenantId): void
{
    DB::table('tenant_integrations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'kind' => 'email', 'provider' => 'simulated', 'mode' => 'simulated',
        'settings' => json_encode(['from_address' => 'hola@empresa.test', 'from_name' => 'Empresa']), 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function pasosPermiso(object $customer, bool $email = true, bool $whatsapp = true): void
{
    MessageController::saveConsents($customer->tenant_id, $customer->id, ['email' => $email, 'marketing' => $whatsapp], 'staff');
}

function pasoEnvio(string $purpose = 'promo', string $subject = 'Hola [Nombre]', array $extra = []): array
{
    return $extra + ['type' => 'send', 'channel' => 'email', 'purpose' => $purpose, 'subject' => $subject, 'body' => '<p>Mensaje para [Nombre]</p>'];
}

function pasoEspera(int $minutes, string $mode = 'for', string $direction = 'before'): array
{
    return ['type' => 'wait', 'mode' => $mode, 'minutes' => $minutes] + ($mode === 'appointment' ? ['direction' => $direction] : []);
}

function pasosRegla(object $test, object $co, string $trigger, array $steps, array $extra = [], bool $on = true): string
{
    $as = fn () => (fn () => $this->as($co->owner))->call($test);
    $id = $as()->postJson('/api/automations', $extra + ['name' => 'Regla ' . $trigger, 'trigger_event' => $trigger, 'steps' => $steps])->assertCreated()->json('id');

    if ($on) {
        $as()->putJson("/api/automations/{$id}/steps", ['active' => true])->assertOk();
    }

    return $id;
}

function pasosCorre(object $co): array
{
    return Rls::asTenant($co->tenant->id, fn () => FlowEngine::run($co->tenant->fresh()));
}

function pasosCita(object $co, object $customer, array $values = []): string
{
    $id = (string) Str::uuid();
    $professional = (string) Str::uuid();
    DB::table('professionals')->insert(['id' => $professional, 'tenant_id' => $co->tenant->id, 'display_name' => 'Equipo ' . Str::random(4), 'created_at' => now(), 'updated_at' => now()]);
    $service = DB::table('services')->where('tenant_id', $co->tenant->id)->value('id');
    $starts = $values['starts_at'] ?? now()->addDays(3);
    DB::table('appointments')->insert(array_merge([
        'id' => $id, 'tenant_id' => $co->tenant->id, 'branch_id' => $co->branch->id, 'customer_id' => $customer->id, 'service_id' => $service, 'professional_id' => $professional,
        'code' => 'C-' . Str::upper(Str::random(6)), 'status' => 'pending', 'starts_at' => $starts, 'ends_at' => $starts->copy()->addHour(), 'created_at' => now(), 'updated_at' => now(),
    ], $values));

    return $id;
}

function pasosAtendida(object $co, object $customer, ?\Illuminate\Support\Carbon $at = null, array $values = []): string
{
    $at ??= now();

    return pasosCita($co, $customer, $values + ['status' => 'completed', 'starts_at' => $at->copy()->subHour(), 'completed_at' => $at, 'created_at' => $at->copy()->subDays(2)]);
}

function pasosMensajes(object $co, ?object $customer = null): \Illuminate\Support\Collection
{
    return DB::table('messages')->where('tenant_id', $co->tenant->id)->whereIn('kind', ['automation', 'automation_notice'])
        ->when($customer, fn ($q) => $q->where('customer_id', $customer->id))->orderBy('created_at')->get();
}

function pasosDentro(string $ruleId): object
{
    return DB::table('automation_runs')->where('automation_rule_id', $ruleId)->orderByDesc('entered_at')->first();
}
