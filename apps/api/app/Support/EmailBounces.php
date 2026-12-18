<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class EmailBounces
{
    public const NOT_SENT = 'No enviado: un correo anterior a esta dirección rebotó o el cliente lo marcó como spam. Corrige el correo del cliente o quítalo de la lista de rebotes (Mensajes → Correo de tu empresa).';

    public const REASONS = ['bounce' => 'Rebotó', 'complaint' => 'Marcado como spam'];

    public const PLATFORM = 'platform';

    private static function table(?string $tenantId)
    {
        return $tenantId === null ? DB::table('platform_email_suppressions') : DB::table('email_suppressions')->where('tenant_id', $tenantId);
    }

    public static function token(?string $tenantId): string
    {
        return substr(hash_hmac('sha256', 'email-bounces|' . ($tenantId ?? self::PLATFORM), (string) config('app.key')), 0, 40);
    }

    public static function url(?string $tenantId): string
    {
        return rtrim((string) config('app.url'), '/') . '/api/webhooks/email/' . ($tenantId ?? self::PLATFORM) . '/' . self::token($tenantId);
    }

    public static function valid(?string $tenantId, string $token): bool
    {
        return hash_equals(self::token($tenantId), $token);
    }

    public static function suppressed(?string $tenantId, string $email): bool
    {
        if (trim($email) === '') {
            return false;
        }

        return self::table($tenantId)->where('email', mb_strtolower(trim($email)))->exists();
    }

    public const ELASTIC_HARD = ['nomailbox', 'accountproblem', 'dnsproblem', 'notdelivered'];

    public static function parse(array $payload, ?string $snsType = null): array
    {
        if ($snsType || isset($payload['Type'], $payload['TopicArn'])) {
            $type = $snsType ?: (string) $payload['Type'];

            if ($type === 'SubscriptionConfirmation') {
                return ['provider' => 'ses', 'confirm' => (string) ($payload['SubscribeURL'] ?? ''), 'events' => []];
            }

            $message = json_decode((string) ($payload['Message'] ?? ''), true) ?: [];
            $kind = $message['notificationType'] ?? $message['eventType'] ?? null;
            $events = [];

            if ($kind === 'Bounce' && ($message['bounce']['bounceType'] ?? '') === 'Permanent') {
                foreach ($message['bounce']['bouncedRecipients'] ?? [] as $r) {
                    $events[] = ['email' => (string) ($r['emailAddress'] ?? ''), 'reason' => 'bounce', 'detail' => (string) ($r['diagnosticCode'] ?? $message['bounce']['bounceSubType'] ?? '')];
                }
            }

            if ($kind === 'Complaint') {
                foreach ($message['complaint']['complainedRecipients'] ?? [] as $r) {
                    $events[] = ['email' => (string) ($r['emailAddress'] ?? ''), 'reason' => 'complaint', 'detail' => (string) ($message['complaint']['complaintFeedbackType'] ?? '')];
                }
            }

            return ['provider' => 'ses', 'confirm' => null, 'events' => $events];
        }

        if (isset($payload['type'], $payload['data']) && str_starts_with((string) $payload['type'], 'email.')) {
            $reason = match ($payload['type']) { 'email.bounced' => 'bounce', 'email.complained' => 'complaint', default => null };
            $to = (array) ($payload['data']['to'] ?? []);

            return ['provider' => 'resend', 'confirm' => null, 'events' => $reason ? array_map(fn ($email) => ['email' => (string) $email, 'reason' => $reason, 'detail' => (string) ($payload['data']['bounce']['message'] ?? '')], $to) : []];
        }

        if (isset($payload['event'], $payload['email'])) {
            $reason = match ((string) $payload['event']) { 'hard_bounce', 'invalid_email' => 'bounce', 'spam', 'complaint' => 'complaint', default => null };

            return ['provider' => 'brevo', 'confirm' => null, 'events' => $reason ? [['email' => (string) $payload['email'], 'reason' => $reason, 'detail' => (string) ($payload['reason'] ?? '')]] : []];
        }

        $lower = array_change_key_case($payload, CASE_LOWER);

        if (isset($lower['status'], $lower['to']) && (isset($lower['transaction']) || isset($lower['category']) || isset($lower['messageid']))) {
            $status = mb_strtolower((string) $lower['status']);
            $category = (string) ($lower['category'] ?? '');
            $reason = match (true) {
                in_array($status, ['abusereport', 'complaint'], true) => 'complaint',
                in_array($status, ['error', 'bounce', 'bounced'], true) && in_array(mb_strtolower($category), self::ELASTIC_HARD, true) => 'bounce',
                default => null,
            };

            return ['provider' => 'elasticemail', 'confirm' => null, 'events' => $reason ? [['email' => (string) $lower['to'], 'reason' => $reason, 'detail' => $category]] : []];
        }

        return ['provider' => 'unknown', 'confirm' => null, 'events' => []];
    }

    public static function confirmable(string $url): bool
    {
        $parts = parse_url($url);

        return ($parts['scheme'] ?? '') === 'https' && (bool) preg_match('/^sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?$/', (string) ($parts['host'] ?? ''));
    }

    public static function handle(?string $tenantId, array $payload, ?string $snsType = null): array
    {
        $parsed = self::parse($payload, $snsType);

        if ($parsed['confirm']) {
            if (!self::confirmable($parsed['confirm'])) {
                IntegrationLog::write($tenantId, 'email', 'ses', 'bounce', false, 'Aviso de suscripción con una dirección que no es de Amazon: no se confirmó.');

                return ['confirmed' => false, 'saved' => 0];
            }

            $ok = Http::timeout(15)->get($parsed['confirm'])->successful();
            IntegrationLog::write($tenantId, 'email', 'ses', 'bounce', $ok, $ok ? 'Amazon SNS quedó suscrito: los rebotes llegarán solos.' : 'No se pudo confirmar la suscripción de Amazon SNS.');

            return ['confirmed' => $ok, 'saved' => 0];
        }

        $saved = 0;

        foreach ($parsed['events'] as $event) {
            $email = mb_strtolower(trim($event['email']));

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            self::suppress($tenantId, $email, $event['reason'], $parsed['provider'], $event['detail'] ?: null);
            $saved++;
        }

        if ($saved) {
            IntegrationLog::write($tenantId, 'email', $parsed['provider'], 'bounce', true, $saved === 1 ? 'Se anotó 1 correo que rebotó o fue marcado como spam.' : "Se anotaron {$saved} correos que rebotaron o fueron marcados como spam.");
        }

        return ['confirmed' => false, 'saved' => $saved];
    }

    public static function suppress(?string $tenantId, string $email, string $reason, string $provider, ?string $detail): void
    {
        $existing = self::table($tenantId)->where('email', $email)->first();

        if ($existing) {
            self::table($tenantId)->where('id', $existing->id)->update([
                'reason' => $reason === 'complaint' ? 'complaint' : $existing->reason, 'hits' => $existing->hits + 1,
                'detail' => $detail ? mb_substr($detail, 0, 300) : $existing->detail, 'updated_at' => now(),
            ]);

            return;
        }

        DB::table($tenantId === null ? 'platform_email_suppressions' : 'email_suppressions')->insert([
            'id' => (string) Str::uuid(), 'email' => $email, 'reason' => $reason,
            'provider' => mb_substr($provider, 0, 20), 'detail' => $detail ? mb_substr($detail, 0, 300) : null,
            'created_at' => now(), 'updated_at' => now(),
        ] + ($tenantId === null ? [] : ['tenant_id' => $tenantId]));
    }

    public static function release(?string $tenantId, string $id): bool
    {
        return Str::isUuid($id) && self::table($tenantId)->where('id', $id)->delete() > 0;
    }

    public static function list(?string $tenantId): array
    {
        return self::table($tenantId)->orderByDesc('updated_at')->limit(300)->get()
            ->map(fn ($row) => [
                'id' => $row->id, 'email' => $row->email, 'reason' => $row->reason, 'reason_label' => self::REASONS[$row->reason] ?? $row->reason,
                'provider' => $row->provider, 'hits' => (int) $row->hits, 'at' => \Illuminate\Support\Carbon::parse($row->updated_at)->toIso8601String(),
            ])->all();
    }
}
