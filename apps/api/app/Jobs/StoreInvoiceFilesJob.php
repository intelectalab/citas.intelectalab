<?php

namespace App\Jobs;

use App\Jobs\Concerns\RetriesWithBackoff;
use App\Support\InvoiceFiles;
use App\Support\Queues;
use App\Support\Rls;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class StoreInvoiceFilesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RetriesWithBackoff, SerializesModels;

    public function __construct(public string $tenantId, public string $invoiceId, public string $table = InvoiceFiles::SALES)
    {
        $this->onQueue(Queues::HIGH);
    }

    public function handle(): void
    {
        Rls::asTenant($this->tenantId, fn () => InvoiceFiles::store($this->tenantId, $this->invoiceId, $this->table));
    }
}
