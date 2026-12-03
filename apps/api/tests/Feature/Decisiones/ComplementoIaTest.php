<?php

use App\Models\Subscription;
use App\Models\Tenant;
use App\Support\Addons;
use App\Support\Assistant;
use App\Support\Subscriptions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

function ciaTenant(string $tenantId): Tenant
{
    Subscriptions::forget($tenantId);
    \Tests\TestCase::forgetCaches();

    return Tenant::find($tenantId);
}

function ciaAddon(string $tenantId, float $price = 99): string
{
    $addon = DB::table('saas_addons')->where('code', 'recepcionista-ia')->value('id');
    DB::table('saas_addons')->where('id', $addon)->update(['status' => 'active']);
    DB::table('tenant_addons')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'addon_id' => $addon, 'quantity' => 1,
        'monthly_price' => $price, 'status' => 'active', 'since' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $addon;
}

function ciaConversation(string $tenantId, ?string $phone = null): object
{
    $id = (string) Str::uuid();
    DB::table('whatsapp_conversations')->insert([
        'id' => $id, 'tenant_id' => $tenantId, 'phone' => $phone ?? '519' . random_int(10000000, 99999999) . Str::random(3),
        'status' => 'open', 'last_message_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    return DB::table('whatsapp_conversations')->where('id', $id)->first();
}

function ciaAnswered(string $tenantId, int $count): array
{
    $ids = [];

    for ($i = 0; $i < $count; $i++) {
        $ids[] = (string) Str::uuid();
    }

    foreach (array_chunk($ids, 250) as $chunk) {
        DB::table('whatsapp_conversations')->insert(array_map(fn ($id) => [
            'id' => $id, 'tenant_id' => $tenantId, 'phone' => 'p' . substr($id, 0, 18), 'status' => 'open',
            'last_message_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ], $chunk));
        DB::table('assistant_logs')->insert(array_map(fn ($id) => [
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'conversation_id' => $id,
            'provider' => 'anthropic', 'action' => 'reply', 'created_at' => now(),
        ], $chunk));
    }

    return $ids;
}

describe('tope de 500 conversaciones cuando la IA viene por el complemento', function () {
    it('en Esencial con el complemento el tope es de 500 conversaciones; en Empresarial no hay tope', function () {
        $esencial = $this->company(['plan' => self::PLAN_ESENCIAL]);
        ciaAddon($esencial->tenant->id);
        $empresarial = $this->company(['plan' => self::PLAN_EMPRESARIAL]);

        $conAddon = Assistant::quota(ciaTenant($esencial->tenant->id));
        $plan = Assistant::quota(ciaTenant($empresarial->tenant->id));

        expect($conAddon)->toMatchArray(['limit' => 500, 'used' => 0, 'reached' => false, 'unit' => 'conversations', 'source' => 'addon'])
            ->and($plan)->toMatchArray(['limit' => null, 'reached' => false, 'source' => 'plan']);
    });

    it('cuenta conversaciones, no respuestas: varias respuestas en la misma conversación cuentan una vez', function () {
        $co = $this->company(['plan' => self::PLAN_PROFESIONAL]);
        ciaAddon($co->tenant->id);
        $conversation = ciaConversation($co->tenant->id);

        foreach (range(1, 4) as $_) {
            DB::table('assistant_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $co->tenant->id, 'conversation_id' => $conversation->id, 'provider' => 'openai', 'action' => 'reply', 'created_at' => now()]);
        }

        expect(Assistant::quota(ciaTenant($co->tenant->id))['used'])->toBe(1);
    });

    it('al llegar a 500 una conversación nueva pasa a una persona, pero las ya empezadas se siguen atendiendo', function () {
        $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
        ciaAddon($co->tenant->id);
        $ids = ciaAnswered($co->tenant->id, 500);
        $tenant = ciaTenant($co->tenant->id);

        expect(Assistant::quota($tenant)['reached'])->toBeTrue()
            ->and(Assistant::quota($tenant, $ids[10])['reached'])->toBeFalse()
            ->and(Assistant::quota($tenant, (string) Str::uuid())['reached'])->toBeTrue();
    });

    it('con el tope alcanzado no llama a la IA y explica que se usaron las conversaciones del complemento', function () {
        Http::fake();
        $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
        ciaAddon($co->tenant->id);
        $this->setRules($co->tenant, ['assistant.enabled' => true]);
        DB::table('tenant_integrations')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $co->tenant->id, 'kind' => 'ai', 'provider' => 'anthropic', 'mode' => 'production', 'status' => 'active',
            'credentials' => Crypt::encryptString(json_encode(['api_key' => 'sk-ant-prueba'])), 'settings' => json_encode(['model' => null]),
        ]);
        ciaAnswered($co->tenant->id, 500);
        $conversation = ciaConversation($co->tenant->id);
        $inboundId = (string) Str::uuid();
        DB::table('whatsapp_messages')->insert(['id' => $inboundId, 'tenant_id' => $co->tenant->id, 'conversation_id' => $conversation->id, 'direction' => 'in', 'body' => 'Hola, quiero una cita', 'status' => 'received', 'created_at' => now(), 'updated_at' => now()]);

        $result = Assistant::handle(ciaTenant($co->tenant->id), $conversation, DB::table('whatsapp_messages')->where('id', $inboundId)->first());

        Http::assertNothingSent();
        expect($result)->toBe('handoff')
            ->and(DB::table('whatsapp_conversations')->where('id', $conversation->id)->value('handoff_reason'))->toContain('500 conversaciones')
            ->and(DB::table('assistant_logs')->where('conversation_id', $conversation->id)->value('reason'))->toBe('Tope del complemento alcanzado');
    });
});

describe('subir a Empresarial quita el complemento de IA', function () {
    it('la vista previa del cambio avisa que el complemento se quita solo', function () {
        $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
        ciaAddon($co->tenant->id);

        $preview = $this->as($co->owner)->postJson('/api/billing/plan/preview', ['plan_id' => self::PLAN_EMPRESARIAL, 'billing_cycle' => 'monthly'])->assertOk()->json();

        expect(implode(' ', $preview['warnings']))->toContain('ya incluye «Recepcionista con IA por WhatsApp»')
            ->and((float) ($preview['next_charge']['amount'] ?? 0))->toBe((float) Subscriptions::price(\App\Models\SaaSPlan::find(self::PLAN_EMPRESARIAL), 'monthly'));
    });

    it('al cambiar a Empresarial el complemento se quita, deja de cobrarse, se avisa y la IA sigue encendida por el plan', function () {
        $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
        $addon = ciaAddon($co->tenant->id);
        expect(Addons::total($co->tenant->id, 'monthly'))->toBe(99.0);

        Subscription::where('tenant_id', $co->tenant->id)->latest('starts_at')->first()->update(['plan_id' => self::PLAN_EMPRESARIAL]);

        $row = DB::table('tenant_addons')->where('tenant_id', $co->tenant->id)->where('addon_id', $addon)->first();
        expect($row->status)->toBe('removed')
            ->and($row->removed_reason)->toBe('included')
            ->and(Addons::total($co->tenant->id, 'monthly'))->toBe(0.0)
            ->and(ciaTenant($co->tenant->id)->hasModule('ai_assistant'))->toBeTrue()
            ->and(DB::table('user_notifications')->where('type', 'subscription.addon_included')->exists())->toBeTrue();

        $addons = $this->as($co->owner)->getJson('/api/billing')->assertOk()->json('billing.addons');
        expect($addons['mine'])->toBe([])
            ->and($addons['dropped'][0]['name'])->toBe('Recepcionista con IA por WhatsApp')
            ->and($addons['dropped'][0]['plan'])->toBe(\App\Models\SaaSPlan::find(self::PLAN_EMPRESARIAL)->name);
    });

    it('si el plan nuevo no incluye la IA, el complemento se queda', function () {
        $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
        $addon = ciaAddon($co->tenant->id);

        Subscription::where('tenant_id', $co->tenant->id)->latest('starts_at')->first()->update(['plan_id' => self::PLAN_PROFESIONAL]);

        expect(DB::table('tenant_addons')->where('tenant_id', $co->tenant->id)->where('addon_id', $addon)->value('status'))->toBe('active')
            ->and(Addons::total($co->tenant->id, 'monthly'))->toBe(99.0);
    });

    it('también se quita cuando la plataforma cambia el plan desde la consola', function () {
        $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
        $addon = ciaAddon($co->tenant->id);
        Subscription::where('tenant_id', $co->tenant->id)->latest('starts_at')->first()->update(['status' => 'active', 'trial_ends_at' => null, 'starts_at' => now()->subDays(5), 'ends_at' => now()->addDays(25)]);
        $admin = \App\Models\User::forceCreate([
            'id' => (string) Str::uuid(), 'first_name' => 'Ana', 'last_name' => 'Consola', 'email' => 'cia.' . Str::lower(Str::random(6)) . '@plataforma.test',
            'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
        ]);

        $this->as($admin)->putJson("/api/tenants/{$co->tenant->id}/plan", ['plan_id' => self::PLAN_EMPRESARIAL])->assertOk();

        Subscriptions::forget($co->tenant->id);
        expect(Subscriptions::latest($co->tenant->id)->plan_id)->toBe(self::PLAN_EMPRESARIAL)
            ->and(DB::table('tenant_addons')->where('tenant_id', $co->tenant->id)->where('addon_id', $addon)->value('status'))->toBe('removed');
    });
});
