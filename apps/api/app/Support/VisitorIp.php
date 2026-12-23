<?php

namespace App\Support;

use Illuminate\Http\Request;

class VisitorIp
{
    public const HEADER = 'X-Visitor-Ip';

    public static function of(Request $request): string
    {
        $ip = (string) $request->ip();
        $claimed = trim((string) $request->headers->get(self::HEADER));

        return self::fromOwnServer($request) && filter_var($claimed, FILTER_VALIDATE_IP) ? $claimed : $ip;
    }

    private static function fromOwnServer(Request $request): bool
    {
        $remote = @inet_pton((string) $request->server('REMOTE_ADDR'));
        $server = @inet_pton((string) $request->server('SERVER_ADDR'));

        return $remote !== false && $remote === $server && !$request->headers->has('X-Forwarded-For');
    }
}
