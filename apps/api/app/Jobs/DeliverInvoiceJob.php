<?php

namespace App\Jobs;

use App\Jobs\Concerns\RetriesWithBackoff;
use App\Models\Tenant;
use App\Support\Invoicing;
use App\Support\Queues;
use App\Support\Rls;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class DeliverInvoiceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RetriesWithBackoff, SerializesModels;

    public function __construct(public string $tenantId, public string $invoiceId)
    {
        $this->onQueue(Queues::HIGH);
    }

    public function handle(): void
    {
        Rls::asTenant($this->tenantId, function () {
            $tenant = Tenant::with('settings')->find($this->tenantId);

            if ($tenant) {
                Invoicing::deliver($tenant, $this->invoiceId);
            }
        });
    }
}
