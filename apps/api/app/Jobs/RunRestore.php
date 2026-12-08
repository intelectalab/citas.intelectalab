<?php

namespace App\Jobs;

use App\Models\Backup;
use App\Support\Backups\PlatformBackups;
use App\Support\Backups\Restorer;
use App\Support\Rls;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RunRestore implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public string $backupId, public ?string $tenantId, public string $userId)
    {
        $this->onQueue('reports');
    }

    public function handle(): void
    {
        Restorer::restoreFor($this->backupId, $this->userId);
    }

    public function failed(\Throwable $e): void
    {
        report($e);

        if ($this->tenantId === null) {
            Rls::within(null, true, fn () => PlatformBackups::release($this->backupId, PlatformBackups::INTERRUPTED));

            return;
        }

        Rls::asTenant($this->tenantId, function () {
            Restorer::release($this->tenantId, $this->backupId, Restorer::INTERRUPTED);
        });
    }
}
