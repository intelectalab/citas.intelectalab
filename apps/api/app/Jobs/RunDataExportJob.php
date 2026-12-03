<?php

namespace App\Jobs;

use App\Jobs\Concerns\RetriesWithBackoff;
use App\Support\DataExports;
use App\Support\Rls;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RunDataExportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RetriesWithBackoff, SerializesModels;

    public function __construct(public string $exportId, public ?string $tenantId = null)
    {
        $this->onQueue('reports');
    }

    public function handle(): void
    {
        $this->tenantId ? Rls::asTenant($this->tenantId, fn () => DataExports::run($this->exportId)) : DataExports::run($this->exportId);
    }
}
