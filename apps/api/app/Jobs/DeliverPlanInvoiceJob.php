<?php

namespace App\Jobs;

use App\Jobs\Concerns\RetriesWithBackoff;
use App\Models\SubscriptionInvoice;
use App\Support\PlanInvoices;
use App\Support\Queues;
use App\Support\Rls;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class DeliverPlanInvoiceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RetriesWithBackoff, SerializesModels;

    public function __construct(public string $invoiceId)
    {
        $this->onQueue(Queues::HIGH);
    }

    public function handle(): void
    {
        Rls::bypass(function () {
            $invoice = SubscriptionInvoice::find($this->invoiceId);

            if ($invoice) {
                PlanInvoices::deliver($invoice);
            }
        });
    }
}
