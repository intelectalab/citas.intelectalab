<?php

use App\Models\Backup;
use App\Support\Backups\Restorer;
use App\Support\Backups\Snapshot;
use App\Support\MessageWallet;
use App\Support\Rls;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__ . '/helpers.php';
require_once dirname(__DIR__) . '/Rls/helpers.php';

afterEach(function () {
    if (!empty($this->carpeta)) {
        \Illuminate\Support\Facades\File::deleteDirectory($this->carpeta);
    }

    superRole();
    Rls::clear();
});

it('una empresa no lee, cambia ni crea saldo, mensajes ni movimientos de otra', function () {
    saldoOn();
    $a = $this->company();
    $b = $this->company();

    foreach ([$a, $b] as $co) {
        saldoCredit($co->tenant->id, '5');
        MessageWallet::reserve(saldoFresh($co->tenant->id), 'email', 'marketing', 1);
    }

    appRole();
    Rls::tenant($b->tenant->id);

    foreach (['message_wallets', 'message_charges', 'message_wallet_moves'] as $table) {
        expect(visible($table))->toBe(1)->and(visible($table, $a->tenant->id))->toBe(0)
            ->and(DB::table($table)->where('tenant_id', $a->tenant->id)->delete())->toBe(0);
    }

    expect(DB::table('message_wallets')->where('tenant_id', $a->tenant->id)->update(['balance' => 999]))->toBe(0)
        ->and(failsInsert(fn () => DB::table('message_wallet_moves')->insert(['tenant_id' => $a->tenant->id, 'kind' => 'topup', 'amount' => 1, 'balance_after' => 1])))->toBeTrue()
        ->and(failsInsert(fn () => DB::table('message_charges')->insert(['tenant_id' => $a->tenant->id, 'channel' => 'email', 'category' => 'marketing', 'status' => 'free'])))->toBeTrue();
    superRole();
    Rls::clear();

    $this->as($b->owner)->getJson('/api/wallet/moves')->assertOk()->assertJsonCount(1, 'items');
    saldoCuadra($a->tenant->id);
});

it('restaurar un respaldo no cambia el saldo, los mensajes ni los movimientos', function () {
    $this->carpeta = storage_path('framework/testing/saldo-' . Str::random(8));
    Storage::set('local', Storage::build(['driver' => 'local', 'root' => $this->carpeta]));
    saldoOn();
    $co = $this->company();
    $id = $co->tenant->id;
    saldoCredit($id, '5');
    $campaign = (string) Str::uuid();
    DB::table('marketing_campaigns')->insert(['id' => $campaign, 'tenant_id' => $id, 'name' => 'Vuelve', 'channel' => 'email', 'status' => 'draft', 'reserved_amount' => 3]);
    $backup = Backup::create(['scope' => 'tenant', 'tenant_id' => $id, 'kind' => 'manual', 'status' => 'queued']);
    Snapshot::capture($backup);
    DB::table('backups')->where('id', $backup->id)->update(['status' => 'restoring', 'created_at' => now()->subMinutes(5), 'updated_at' => now()]);

    saldoCredit($id, '7');
    MessageWallet::settle(MessageWallet::reserve(saldoFresh($id), 'email', 'marketing', 2, ['campaign_id' => $campaign])['charges'][0]);
    DB::table('marketing_campaigns')->where('id', $campaign)->update(['reserved_amount' => 0]);
    $foto = fn () => [DB::table('message_wallets')->where('tenant_id', $id)->get()->all(), DB::table('message_wallet_moves')->where('tenant_id', $id)->orderBy('seq')->get()->all(), DB::table('message_charges')->where('tenant_id', $id)->orderBy('id')->get()->all()];
    $antes = $foto();

    $result = Restorer::restore(Backup::withoutGlobalScopes()->find($backup->id), $co->owner);

    expect($result['error'])->toBeNull()->and($result['restored'])->toBeTrue()->and($foto())->toEqual($antes)
        ->and((float) DB::table('marketing_campaigns')->where('id', $campaign)->value('reserved_amount'))->toBe(0.0);
    saldoCuadra($id);
});
