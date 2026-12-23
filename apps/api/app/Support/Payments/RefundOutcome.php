<?php

namespace App\Support\Payments;

use Illuminate\Http\Client\ConnectionException;

final class RefundOutcome
{
    private const NEVER_SENT = '/cURL error (5|6|7|35|60|77)\b/';

    public static function sent(ConnectionException $e): bool
    {
        return preg_match(self::NEVER_SENT, $e->getMessage()) !== 1;
    }

    public static function uncertain(array $result): bool
    {
        if ($result['ok']) {
            return false;
        }

        $status = (int) ($result['status'] ?? 0);

        if ($status === 0) {
            return (bool) ($result['sent'] ?? true);
        }

        return ($result['sent'] ?? true) && ($status >= 500 || $status === 408 || ($status < 300 && empty($result['data'])));
    }
}
