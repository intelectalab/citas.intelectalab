<?php

namespace App\Jobs;

use App\Http\Controllers\Api\PaymentController;
use App\Support\GatewayWebhooks;
use App\Support\Queues;
use App\Support\Rls;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class RetryPaymentWebhookJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 600;

    public function __construct(public string $webhookId)
    {
        $this->onQueue(Queues::HIGH);
    }

    public function uniqueId(): string
    {
        return $this->webhookId;
    }

    public function handle(): void
    {
        $row = Rls::bypass(fn () => DB::table('payment_webhooks')->where('id', $this->webhookId)->where('status', 'failed')->first());

        if ($row) {
            GatewayWebhooks::retry($row, fn (Request $request) => app(PaymentController::class)->processWebhook($request, $row->provider, $row->owner_key));
        }
    }
}
