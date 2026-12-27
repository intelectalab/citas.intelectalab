<?php

namespace App\Support;

use Illuminate\Support\Carbon;

class SitePreview
{
    public const MINUTES = 60;

    private static function sign(string $payload): string
    {
        return hash_hmac('sha256', 'vista-previa|' . $payload, (string) config('app.key'));
    }

    public static function token(string $kind, ?string $id = null): string
    {
        $payload = rtrim(strtr(base64_encode((string) json_encode(['k' => $kind, 'i' => $id, 'e' => Carbon::now()->addMinutes(self::MINUTES)->timestamp])), '+/', '-_'), '=');

        return $payload . '.' . self::sign($payload);
    }

    public static function read(string $token): ?array
    {
        [$payload, $signature] = array_pad(explode('.', $token, 2), 2, '');

        if ($payload === '' || !hash_equals(self::sign($payload), $signature)) {
            return null;
        }

        $data = json_decode((string) base64_decode(strtr($payload, '-_', '+/')), true);

        return is_array($data) && (int) ($data['e'] ?? 0) >= Carbon::now()->timestamp ? ['kind' => (string) ($data['k'] ?? ''), 'id' => $data['i'] ?? null] : null;
    }
}
