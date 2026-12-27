<?php

namespace App\Jobs;

use App\Support\Flows\FlowTest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class TestAutomationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public string $tenantId, public string $userId, public string $ruleId, public array $steps, public int $from = 0)
    {
        $this->onQueue('messages');
    }

    public function handle(): void
    {
        $next = FlowTest::step($this->tenantId, $this->userId, $this->ruleId, $this->steps, $this->from);

        if ($next !== null) {
            self::dispatch($this->tenantId, $this->userId, $this->ruleId, $this->steps, $next)->delay(now()->addSeconds(FlowTest::WAIT_SECONDS));
        }
    }
}
