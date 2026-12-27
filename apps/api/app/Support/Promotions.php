<?php

namespace App\Support;

use App\Http\Controllers\Api\MessageController;
use App\Models\Customer;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class Promotions
{
    public const KINDS = ['campaign', 'automation'];

    public const ENTITIES = ['coupon'];

    public const CONSENTS = ['email' => 'email', 'whatsapp' => 'marketing'];

    public const NO_CONSENT = [
        'email'    => 'El cliente no aceptó recibir promociones por correo.',
        'whatsapp' => 'El cliente no aceptó recibir promociones por WhatsApp.',
    ];

    public const WITHDRAWN = ['unsubscribe', 'whatsapp_stop'];

    public const CANCELLED = 'No enviado: el cliente pidió no recibir más promociones.';

    private const STOP = '/^(por favor )?(stop|baja|(quiero |deseo )?((dar|darme|denme|dame|dar me) de )?baja|no (quiero |deseo )?(recibir |me envien |me manden |me escriban |enviar |mandar )?mas (mensajes|promociones|publicidad))( por favor| gracias)*$/u';

    public static function is(object $message): bool
    {
        return in_array($message->kind, self::KINDS, true) || in_array($message->entity_type ?? null, self::ENTITIES, true);
    }

    public static function allowed(?string $customerId, string $channel): bool
    {
        if (!$customerId || !isset(self::CONSENTS[$channel])) {
            return false;
        }

        if ($channel === 'whatsapp' && WhatsApp::revoked($customerId)) {
            return false;
        }

        return (bool) DB::table('customer_consents')->where('customer_id', $customerId)->where('channel', self::CONSENTS[$channel])->value('granted');
    }

    public static function text(Tenant $tenant): string
    {
        return 'Quiero recibir promociones de ' . Messaging::companyName($tenant) . ' por correo y WhatsApp. Puedo dejar de recibirlas cuando quiera.';
    }

    public static function channelText(Tenant $tenant, string $channel): string
    {
        return $channel === 'email'
            ? 'Recibir promociones de ' . Messaging::companyName($tenant) . ' por correo.'
            : 'Recibir promociones de ' . Messaging::companyName($tenant) . ' por WhatsApp.';
    }

    public static function accept(Tenant $tenant, string $customerId, string $source, ?string $text = null): array
    {
        return MessageController::saveConsents($tenant->id, $customerId, ['email' => true, 'marketing' => true], $source, $text ?? self::text($tenant));
    }

    public static function withdraw(string $tenantId, array $customerIds, string $source): void
    {
        foreach ($customerIds as $customerId) {
            MessageController::saveConsents($tenantId, $customerId, ['email' => false, 'marketing' => false], $source);
            DB::table('customer_consents')->where('tenant_id', $tenantId)->where('customer_id', $customerId)
                ->whereIn('channel', self::CONSENTS)->where('granted', false)
                ->where(fn ($q) => $q->whereNull('source')->orWhereNotIn('source', self::WITHDRAWN))
                ->update(['source' => $source, 'revoked_at' => now(), 'updated_at' => now()]);
        }

        self::cancelQueued($tenantId, $customerIds, array_keys(self::CONSENTS));
    }

    public static function cancelQueued(string $tenantId, array $customerIds, array $channels): int
    {
        $cancelled = DB::table('messages')->where('tenant_id', $tenantId)->whereIn('customer_id', $customerIds)
            ->whereIn('channel', $channels)->whereIn('status', ['queued', 'scheduled'])
            ->where(fn ($q) => $q->whereIn('kind', self::KINDS)->orWhereIn('entity_type', self::ENTITIES))
            ->update(['status' => 'cancelled', 'error' => self::CANCELLED, 'updated_at' => now()]);

        if ($cancelled) {
            MessageCharges::sweep($tenantId);
        }

        return $cancelled;
    }

    public static function asksToStop(string $text): bool
    {
        $plain = strtr(mb_strtolower($text), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);
        $plain = trim((string) preg_replace('/[^\p{L}]+/u', ' ', $plain));

        return preg_match(self::STOP, $plain) === 1;
    }

    public static function stopFromWhatsApp(Tenant $tenant, object $conversation): void
    {
        $ids = self::customersWithPhone($tenant, (string) $conversation->phone);

        if ($conversation->customer_id && !in_array($conversation->customer_id, $ids, true)) {
            $ids[] = $conversation->customer_id;
        }

        self::withdraw($tenant->id, $ids, 'whatsapp_stop');

        if (WhatsApp::connected($tenant->id) && !WhatsApp::revoked($conversation->customer_id)) {
            WhatsApp::reply($tenant, $conversation, 'Listo: ya no te enviaremos promociones de ' . Messaging::companyName($tenant) . '. Los avisos de tus citas te seguirán llegando. Si cambias de idea, escríbenos por aquí.', null, true);
        }
    }

    private static function customersWithPhone(Tenant $tenant, string $phone): array
    {
        $digits = preg_replace('/\D+/', '', $phone);

        if (strlen($digits) < 8) {
            return [];
        }

        return Customer::where('tenant_id', $tenant->id)
            ->whereRaw("right(regexp_replace(coalesce(phone, ''), '\\D', '', 'g'), 8) = ?", [substr($digits, -8)])
            ->get(['id', 'phone'])
            ->filter(fn (Customer $c) => WhatsApp::phone($c->phone) === WhatsApp::phone($phone))
            ->pluck('id')->values()->all();
    }

    public static function hours(): array
    {
        return ['from' => (int) config('promotions.from'), 'until' => (int) config('promotions.until')];
    }

    public static function nextOpening(Tenant $tenant, ?Carbon $at = null): ?Carbon
    {
        $local = ($at ?? now())->copy()->setTimezone($tenant->zone());
        $hours = self::hours();

        if ($local->hour >= $hours['from'] && $local->hour < $hours['until']) {
            return null;
        }

        $next = $local->copy()->startOfDay()->setTime($hours['from'], 0);

        return ($local->hour < $hours['from'] ? $next : $next->addDay())->utc();
    }

    public static function holdUntil(object $message): ?Carbon
    {
        if (!self::is($message) || !($tenant = Tenant::find($message->tenant_id))) {
            return null;
        }

        return self::nextOpening($tenant);
    }

    public static function unsubscribeId(object $message): ?string
    {
        if (!self::is($message)) {
            return null;
        }

        return preg_match('#/promociones/baja/([0-9a-fA-F-]{36})#', (string) $message->body, $found) ? strtolower($found[1]) : (string) $message->id;
    }

    public static function unsubscribeHeaders(object $message): array
    {
        $id = self::unsubscribeId($message);

        return $id ? [
            'List-Unsubscribe'      => '<' . url('/api/promotions/unsubscribe/' . $id) . '>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ] : [];
    }
}
