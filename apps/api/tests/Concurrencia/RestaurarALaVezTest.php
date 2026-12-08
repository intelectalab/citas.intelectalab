<?php

use App\Models\Backup;
use App\Support\Backups\Restorer;
use App\Support\Backups\Snapshot;
use Database\Seeders\EssentialDataSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    if (!Schema::hasTable('business_types') || !DB::table('business_types')->exists()) {
        $this->artisan('migrate:fresh', ['--seed' => true, '--seeder' => EssentialDataSeeder::class, '--force' => true]);
    } else {
        $this->artisan('migrate', ['--force' => true]);
    }

    Storage::fake('local');
    self::forgetCaches();
    $this->co = $this->company();
    config(['database.connections.otra' => config('database.connections.' . config('database.default'))]);
});

afterEach(function () {
    DB::purge('otra');
    RefreshDatabaseState::$migrated = false;
});

function alaVezRespaldo(object $co): Backup
{
    $backup = Backup::create(['scope' => 'tenant', 'tenant_id' => $co->tenant->id, 'kind' => 'manual', 'status' => 'queued']);
    Snapshot::capture($backup);
    DB::table('backups')->where('id', $backup->id)->update(['status' => 'restoring', 'created_at' => now()->subMinutes(5), 'updated_at' => now()]);

    return Backup::withoutGlobalScopes()->find($backup->id);
}

function alaVezLink(string $tenantId, string $status, $expira): string
{
    $id = (string) Str::uuid();
    DB::table('payment_links')->insert([
        'id' => $id, 'tenant_id' => $tenantId, 'token' => Str::random(24), 'purpose' => 'deposit', 'status' => $status,
        'amount' => 25, 'currency' => 'PEN', 'description' => 'Adelanto a la vez', 'provider' => 'mercadopago', 'external_id' => 'ext-' . Str::random(8),
        'expires_at' => $expira, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

it('fuera de una transacción de prueba, la restauración corre con lectura repetible y termina bien', function () {
    $marisol = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $marisol, 'tenant_id' => $this->co->tenant->id, 'code' => 'CLI-' . Str::upper(Str::random(6)), 'first_name' => 'Marisol', 'last_name' => 'A la vez']);
    $backup = alaVezRespaldo($this->co);
    DB::table('customers')->where('id', $marisol)->delete();

    $niveles = [];
    DB::listen(function (QueryExecuted $query) use (&$niveles) {
        if (str_contains($query->sql, 'isolation level')) {
            $niveles[] = $query->sql;
        }
    });

    $resultado = Restorer::restore($backup, $this->co->owner);

    expect(DB::transactionLevel())->toBe(0)
        ->and($niveles)->toBe(['set transaction isolation level repeatable read'])
        ->and($resultado['restored'])->toBeTrue()
        ->and(DB::table('customers')->where('id', $marisol)->exists())->toBeTrue();
});

it('un link que se paga mientras se restaura hace fallar la restauración y el pago no se pierde', function () {
    $backup = alaVezRespaldo($this->co);
    $link = alaVezLink($this->co->tenant->id, 'expired', now()->subHour());
    $hecho = false;
    $adentro = false;

    DB::listen(function (QueryExecuted $query) use (&$hecho, &$adentro, $link) {
        if (str_contains($query->sql, 'isolation level repeatable read')) {
            $adentro = true;

            return;
        }

        if ($adentro && !$hecho && $query->connectionName !== 'otra' && str_contains($query->sql, 'for update') && str_contains($query->sql, '"tenants"')) {
            $hecho = true;
            DB::connection('otra')->table('payment_links')->where('id', $link)->update(['status' => 'paid', 'paid_at' => now(), 'updated_at' => now()]);
        }
    });

    $resultado = Restorer::restore($backup, $this->co->owner);

    expect($hecho)->toBeTrue()
        ->and($resultado['restored'])->toBeFalse()
        ->and($resultado['error'])->toBe(Restorer::FAILED)
        ->and(DB::table('payment_links')->where('id', $link)->value('status'))->toBe('paid')
        ->and(DB::table('tenants')->where('id', $this->co->tenant->id)->value('restoring_since'))->toBeNull()
        ->and(DB::table('backups')->where('id', $backup->id)->value('status'))->toBe('ready');
});
