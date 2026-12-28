<?php

namespace App\Jobs;

use App\Jobs\Concerns\RetriesWithBackoff;
use App\Support\PlatformInbox\Inbound;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class SortPlatformConversationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RetriesWithBackoff;

    public function __construct(public string $conversationId)
    {
        $this->onQueue('messages');
    }

    public function handle(): void
    {
        Inbound::sort($this->conversationId);
    }
}
