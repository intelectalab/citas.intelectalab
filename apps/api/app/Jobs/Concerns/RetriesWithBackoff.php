<?php

namespace App\Jobs\Concerns;

use App\Support\Queues;

trait RetriesWithBackoff
{
    public int $tries = 5;

    public int $timeout = 120;

    public function backoff(): array
    {
        return Queues::BACKOFF;
    }
}
