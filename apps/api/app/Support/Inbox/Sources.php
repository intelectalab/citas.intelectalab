<?php

namespace App\Support\Inbox;

use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class Sources
{
    public const LABELS = [
        'ad'        => 'Anuncio de Meta',
        'microsite' => 'Micrositio',
        'qr'        => 'Código QR',
        'campaign'  => 'Respondió una campaña',
        'web'       => 'Chat del sitio',
        'direct'    => 'Escribió directo',
    ];

    public const CHANNELS = ['whatsapp' => 'WhatsApp', 'instagram' => 'Instagram', 'messenger' => 'Messenger', 'email' => 'Correo'];

    public static function label(?string $source): string
    {
        return self::LABELS[$source] ?? self::LABELS['direct'];
    }

    public static function channel(?string $channel): string
    {
        return self::CHANNELS[$channel ?? 'whatsapp'] ?? self::CHANNELS['whatsapp'];
    }

    public static function adDetail(array $referral): ?array
    {
        if (isset($referral['source']) && strtoupper((string) $referral['source']) !== 'ADS') {
            return null;
        }

        $title = $referral['headline'] ?? $referral['ads_context_data']['ad_title'] ?? null;
        $detail = array_filter([
            'source_id'   => $referral['source_id'] ?? $referral['ad_id'] ?? null,
            'source_type' => $referral['source_type'] ?? $referral['source'] ?? null,
            'source_url'  => $referral['source_url'] ?? null,
            'headline'    => $title,
            'ctwa_clid'   => $referral['ctwa_clid'] ?? null,
        ], fn ($value) => is_string($value) && trim($value) !== '');

        return $detail ? array_map(fn ($value) => mb_substr(trim($value), 0, 500), $detail) : null;
    }

    public static function detect(Tenant $tenant, object $conversation, string $text, array $message, Carbon $at): array
    {
        $referral = $message['referral'] ?? null;

        if (is_array($referral) && ($detail = self::adDetail($referral))) {
            return ['ad', $detail];
        }

        if ($source = Refs::sourceIn($tenant->id, $text)) {
            return [$source, null];
        }

        if ($campaign = self::campaign($tenant, $conversation, $message['context']['id'] ?? null, $at)) {
            return ['campaign', $campaign];
        }

        return ['direct', null];
    }

    private static function campaign(Tenant $tenant, object $conversation, mixed $contextId, Carbon $at): ?array
    {
        $campaigns = fn () => DB::table('messages as m')->where('m.tenant_id', $tenant->id)->where('m.entity_type', 'campaign')->whereNotNull('m.entity_id');
        $id = is_string($contextId) && $contextId !== '' ? $campaigns()->where('m.provider_message_id', $contextId)->value('m.entity_id') : null;

        if (!$id && ($conversation->customer_id || filled($conversation->phone))) {
            $id = $campaigns()
                ->where(fn ($q) => $q
                    ->when($conversation->customer_id, fn ($w, $customer) => $w->orWhere('m.customer_id', $customer))
                    ->when($conversation->phone, fn ($w, $phone) => $w->orWhere('m.to_address', $phone)))
                ->whereIn('m.status', ['sent', 'simulated', 'delivered', 'read'])
                ->where('m.sent_at', '<=', $at->copy()->addMinute()->toIso8601String())
                ->where('m.sent_at', '>=', $at->copy()->subHours((int) config('inbox.campaign_hours'))->toIso8601String())
                ->orderByDesc('m.sent_at')->value('m.entity_id');
        }

        return $id ? array_filter(['campaign_id' => $id, 'headline' => DB::table('marketing_campaigns')->where('tenant_id', $tenant->id)->where('id', $id)->value('name')]) : null;
    }

    public static function firstInbound(Tenant $tenant, object $conversation, string $text, array $message, Carbon $at): bool
    {
        if ($conversation->first_inbound_at) {
            return false;
        }

        [$source, $detail] = self::detect($tenant, $conversation, $text, $message, $at);
        $first = DB::table('whatsapp_conversations')->where('id', $conversation->id)->whereNull('first_inbound_at')->update([
            'first_inbound_at' => now(),
            'source'           => $source,
            'source_detail'    => $detail ? json_encode($detail) : null,
        ]) === 1;

        if ($first && $conversation->customer_id) {
            self::fillHeardFrom($tenant->id, $conversation->customer_id, $source);
        }

        return $first;
    }

    public static function fillHeardFrom(string $tenantId, string $customerId, string $source): void
    {
        if ($source === 'direct' || !isset(self::LABELS[$source])) {
            return;
        }

        DB::table('customers')->where('tenant_id', $tenantId)->where('id', $customerId)->where(fn ($q) => $q->whereNull('heard_from')->orWhere('heard_from', ''))
            ->update(['heard_from' => self::LABELS[$source], 'updated_at' => now()]);
    }

    public static function detail(object $conversation): ?array
    {
        $detail = $conversation->source_detail ?? null;
        $detail = is_string($detail) ? json_decode($detail, true) : $detail;

        return is_array($detail) && $detail ? $detail : null;
    }
}
