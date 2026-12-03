<?php

namespace App\Jobs;

use App\Jobs\Concerns\RetriesWithBackoff;
use App\Support\Messaging;
use App\Support\Rls;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessMessagesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RetriesWithBackoff, SerializesModels;

    public function __construct(public string $tenantId)
    {
        $this->onQueue('messages');
    }

    public function handle(): void
    {
        Rls::asTenant($this->tenantId, fn () => Messaging::process($this->tenantId));
    }
}
