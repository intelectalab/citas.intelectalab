<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class PlanConversion
{
    public const DAYS = 30;

    public const RETRY_MINUTES = 10;

    public static function claim(string $tenantId): ?array
    {
        $site = WebSite::settings();

        if (!$site['ga4_id'] && !$site['meta_pixel_id']) {
            return null;
        }

        $payment = DB::table('plan_payments')
            ->where('tenant_id', $tenantId)
            ->where('status', 'paid')
            ->where('kind', '!=', 'card')
            ->where('amount', '>', 0)
            ->whereRaw("meta->>'addon_id' IS NULL")
            ->whereRaw("coalesce(intent, '') <> ?", [WalletTopups::INTENT])
            ->orderBy('paid_at')
            ->orderBy('created_at')
            ->first();

        if (!$payment || !$payment->paid_at || $payment->provider === 'simulated' || now()->subDays(self::DAYS)->gt($payment->paid_at)) {
            return null;
        }

        $measured = json_decode((string) $payment->meta, true)['measured_at'] ?? null;

        if ($measured && now()->subMinutes(self::RETRY_MINUTES)->gt($measured)) {
            return null;
        }

        if (!$measured) {
            DB::table('plan_payments')
                ->where('id', $payment->id)
                ->whereRaw("meta->>'measured_at' IS NULL")
                ->update(['meta' => DB::raw("COALESCE(meta, '{}'::jsonb) || jsonb_build_object('measured_at', '" . now()->toIso8601String() . "'::text)")]);
        }

        return [
            'analytics'      => ['ga4_id' => $site['ga4_id'], 'meta_pixel_id' => $site['meta_pixel_id']],
            'transaction_id' => $payment->id,
            'value'          => round((float) $payment->amount, 2),
            'currency'       => $payment->currency,
            'plan'           => (string) DB::table('saas_plans')->where('id', $payment->plan_id)->value('slug'),
            'billing_cycle'  => $payment->billing_cycle,
        ];
    }
}
