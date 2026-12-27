<?php

use App\Support\Inbox\InboxSettings;
use Database\Seeders\EssentialDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    if (!Schema::hasTable('business_types') || !DB::table('business_types')->exists()) {
        $this->artisan('migrate:fresh', ['--seed' => true, '--seeder' => EssentialDataSeeder::class, '--force' => true]);
    } else {
        $this->artisan('migrate', ['--force' => true]);
    }

    self::forgetCaches();
    $this->co = $this->company();
    $this->tenantId = $this->co->tenant->id;
    InboxSettings::put($this->tenantId, ['inbox.share' => 'turns']);
});

afterEach(function () {
    RefreshDatabaseState::$migrated = false;
});

it('cincuenta conversaciones a la vez entre cinco personas: diez cada una', function () {
    foreach (range(1, 4) as $i) {
        $this->staff($this->co, 'reception', null, "Persona {$i}");
    }

    $ids = array_map(fn () => (string) Str::uuid(), range(1, 50));
    DB::table('whatsapp_conversations')->insert(array_map(fn ($id, $i) => ['id' => $id, 'tenant_id' => $this->tenantId, 'phone' => '5190000' . str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'status' => 'open', 'created_at' => now(), 'updated_at' => now()], $ids, array_keys($ids)));

    aLaVez([...array_map(fn ($chunk) => ['tenant' => $this->tenantId, 'conversations' => $chunk], array_chunk($ids, 5)), ['tenant' => $this->tenantId, 'conversations' => array_slice($ids, 0, 10)]], 'worker-reparto.php');

    $each = DB::table('whatsapp_conversations')->where('tenant_id', $this->tenantId)->groupBy('assigned_to')->selectRaw('assigned_to, count(*) AS total')->pluck('total', 'assigned_to')->all();
    expect($each)->toHaveCount(5)->and(array_values(array_map('intval', $each)))->toBe([10, 10, 10, 10, 10])
        ->and(DB::table('conversation_notes')->where('tenant_id', $this->tenantId)->where('kind', 'event')->count())->toBe(50);
});

it('el mismo aviso repetido a la vez deja un solo mensaje y un solo responsable', function () {
    $message = ['from' => '51955555555', 'id' => 'wamid.' . Str::random(12)];
    $results = aLaVez(array_fill(0, 6, ['tenant' => $this->tenantId, 'messages' => [$message]]), 'worker-reparto.php');

    expect(collect($results)->pluck('body')->flatten()->filter()->count())->toBe(1)
        ->and(DB::table('whatsapp_messages')->where('tenant_id', $this->tenantId)->count())->toBe(1)
        ->and(DB::table('whatsapp_conversations')->where('tenant_id', $this->tenantId)->count())->toBe(1)
        ->and(DB::table('conversation_notes')->where('tenant_id', $this->tenantId)->count())->toBe(1);
});
