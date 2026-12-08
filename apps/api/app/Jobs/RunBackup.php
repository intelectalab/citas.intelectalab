<?php

namespace App\Jobs;

use App\Models\Backup;
use App\Support\Backups\PlatformBackups;
use App\Support\Backups\Snapshot;
use App\Support\Backups\TenantBackups;
use App\Support\Queues;
use App\Support\Rls;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RunBackup implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 900;

    public function __construct(public string $backupId, public ?string $tenantId = null)
    {
        $this->onQueue('reports');
    }

    public function backoff(): array
    {
        return Queues::BACKOFF;
    }

    public function handle(): void
    {
        if ($this->tenantId === null) {
            Rls::within(null, true, fn () => PlatformBackups::execute($this->backupId));

            return;
        }

        Rls::asTenant($this->tenantId, fn () => TenantBackups::execute($this->backupId));
    }

    public function failed(\Throwable $e): void
    {
        report($e);

        $mark = fn () => Backup::where('id', $this->backupId)->whereIn('status', [Backup::QUEUED, Backup::RUNNING])
            ->update(['status' => Backup::FAILED, 'error' => Snapshot::FAILED_MESSAGE, 'finished_at' => now()]);

        $this->tenantId === null ? Rls::within(null, true, $mark) : Rls::asTenant($this->tenantId, $mark);
    }
}
