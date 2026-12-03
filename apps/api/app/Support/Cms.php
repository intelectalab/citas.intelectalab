<?php

namespace App\Support;

use Illuminate\Support\Str;

class Cms
{
    public const TICKET_SECONDS = 60;

    public static function secret(): string
    {
        return (string) config('services.cms.secret', '');
    }

    public static function enabled(): bool
    {
        return strlen(self::secret()) >= 32;
    }

    public static function ticket(string $email, ?string $name): string
    {
        $body = rtrim(strtr(base64_encode(json_encode([
            'email' => mb_strtolower(trim($email)),
            'name'  => $name,
            'exp'   => time() + self::TICKET_SECONDS,
            'nonce' => Str::random(16),
        ], JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');

        $mac = rtrim(strtr(base64_encode(hash_hmac('sha256', $body, self::secret(), true)), '+/', '-_'), '=');

        return $body . '.' . $mac;
    }
}
