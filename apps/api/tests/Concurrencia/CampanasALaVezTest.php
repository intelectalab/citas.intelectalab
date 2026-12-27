<?php

use App\Support\MessageWallet;
use Database\Seeders\EssentialDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/../Feature/CampanasPorPasos/helpers.php';

beforeEach(function () {
    if (!Schema::hasTable('business_types') || !DB::table('business_types')->exists()) {
        $this->artisan('migrate:fresh', ['--seed' => true, '--seeder' => EssentialDataSeeder::class, '--force' => true]);
    } else {
        $this->artisan('migrate', ['--force' => true]);
    }

    self::forgetCaches();
    saldoOn();
    $this->co = $this->company(['modules_off' => []]);
    $this->tenantId = $this->co->tenant->id;
    $this->emails = (int) (json_decode((string) DB::table('saas_plans')->where('id', self::PLAN_EMPRESARIAL)->value('limits'), true)['campaign_emails_platform_month'] ?? 0);
    saldoPlanEmails(self::PLAN_EMPRESARIAL, 0);
    campanaPlataforma($this->tenantId);
    self::forgetCaches();
    $this->unit = MessageWallet::quote(saldoFresh($this->tenantId), 'email', 'marketing', 1)['unit_price'];
    $this->campana = function (string $name): string {
        $id = (string) Str::uuid();
        DB::table('marketing_campaigns')->insert(['id' => $id, 'tenant_id' => $this->tenantId, 'name' => $name, 'channel' => 'email', 'subject' => 'Hola', 'body' => '<p>Te esperamos</p>', 'segment' => json_encode(['group' => 'all']), 'status' => 'scheduled', 'scheduled_at' => now()->subMinute()]);

        return $id;
    };
});

afterEach(function () {
    saldoOn(false);
    saldoPlanEmails(self::PLAN_EMPRESARIAL, $this->emails);
    DB::table('platform_integrations')->where('kind', 'email')->delete();
    RefreshDatabaseState::$migrated = false;
});

it('dos campañas a la vez con saldo para una: sale una completa y la otra no envía nada', function () {
    campanaGente($this->co, 4);
    saldoCredit($this->tenantId, bcmul($this->unit, '5', 4));
    $ids = [($this->campana)('Una'), ($this->campana)('Dos')];

    aLaVez(array_map(fn ($id) => ['tenant' => $this->tenantId, 'campaign' => $id], $ids), 'worker-campanas.php');
    $mensajes = DB::table('messages')->where('tenant_id', $this->tenantId)->whereIn('entity_id', $ids)->selectRaw('entity_id, count(*) as total')->groupBy('entity_id')->pluck('total');

    expect($mensajes->all())->toHaveCount(1)->and((int) $mensajes->first())->toBe(4)
        ->and(DB::table('marketing_campaigns')->whereIn('id', $ids)->where('status', 'blocked')->count())->toBe(1)
        ->and(MessageWallet::available($this->tenantId))->toBe(bcadd($this->unit, '0', 4));
    saldoCuadra($this->tenantId);
});

it('la misma campaña enviada dos veces a la vez se aparta y se manda una sola vez', function () {
    campanaGente($this->co, 4);
    saldoCredit($this->tenantId, bcmul($this->unit, '20', 4));
    $id = ($this->campana)('Repetida');

    aLaVez(array_fill(0, 3, ['tenant' => $this->tenantId, 'campaign' => $id]), 'worker-campanas.php');

    expect(DB::table('messages')->where('entity_id', $id)->count())->toBe(4)
        ->and(DB::table('message_charges')->where('campaign_id', $id)->count())->toBe(4)
        ->and(MessageWallet::available($this->tenantId))->toBe(bcmul($this->unit, '16', 4));
    saldoCuadra($this->tenantId);
});
