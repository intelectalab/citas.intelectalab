<?php

namespace App\Support\Flows;

use App\Exceptions\WalletException;
use App\Models\Tenant;
use App\Support\Campaigns;
use App\Support\MessageWallet;
use App\Support\WhatsApp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FlowCosts
{
    public const DAYS = 30;

    public static function unit(Tenant $tenant, string $channel, string $category): ?string
    {
        if ($channel === 'email' && !MessageWallet::enabled()) {
            return null;
        }

        try {
            $quote = MessageWallet::quote($tenant, $channel, $category, 1);
        } catch (WalletException) {
            return null;
        }

        return $channel === 'whatsapp' && !$quote['rate_id'] ? null : $quote['unit_price'];
    }

    public static function amount(Tenant $tenant, string $channel, string $category, int $count): ?string
    {
        $unit = self::unit($tenant, $channel, $category);

        if ($unit === null) {
            return null;
        }

        return $channel === 'email' ? MessageWallet::quote($tenant, 'email', $category, $count)['total'] : bcmul($unit, (string) $count, MessageWallet::SCALE);
    }

    public static function monthly(Tenant $tenant, string $trigger, array $config, int $repeat, ?object $rule): array
    {
        $real = $rule ? DB::table('automation_runs')->where('automation_rule_id', $rule->id)->where('entered_at', '>=', now()->subDays(self::DAYS)->toIso8601String())->count() : 0;

        if ($real > 0) {
            return ['people' => $real, 'approximate' => false];
        }

        $probe = (object) [
            'id' => (string) Str::uuid(), 'trigger_event' => $trigger, 'conditions' => json_encode($config), 'repeat_days' => $repeat,
            'enabled_at' => now()->subDay(), 'delay_minutes' => 0, 'channel' => 'both', 'coupon_id' => null,
        ];

        return ['people' => FlowTriggers::facts($tenant, $probe)->count() * self::DAYS, 'approximate' => true];
    }

    public static function estimate(Tenant $tenant, string $trigger, array $config, int $repeat, array $steps, ?object $rule = null): array
    {
        $month = self::monthly($tenant, $trigger, $config, $repeat, $rule);
        $counts = ['whatsapp' => ['marketing' => 0, 'utility' => 0], 'email' => ['marketing' => 0, 'utility' => 0]];
        $rows = [];

        foreach ($steps as $i => $step) {
            $row = ['step' => $i, 'people' => $month['people'], 'unit' => null, 'channel' => null];

            if ($step['type'] === 'send') {
                $channel = $step['channel'] === 'email' || !WhatsApp::connected($tenant->id) ? 'email' : 'whatsapp';
                $category = $step['purpose'] === 'promo' ? 'marketing' : 'utility';
                $counts[$channel][$category] += $month['people'];
                $row['channel'] = $channel;
                $row['unit'] = self::unit($tenant, $channel, $category);
            }

            $rows[] = $row;
        }

        $total = function (string $channel) use ($tenant, $counts): ?string {
            $sum = null;

            foreach ($counts[$channel] as $category => $count) {
                $amount = $count > 0 ? self::amount($tenant, $channel, $category, $count) : null;
                $sum = $amount === null ? $sum : bcadd($sum ?? '0', $amount, MessageWallet::SCALE);
            }

            return $sum;
        };

        return $month + ['steps' => $rows, 'whatsapp' => $total('whatsapp'), 'email' => $total('email')];
    }

    public static function board(Tenant $tenant, array $rules, array $noticeCounts): array
    {
        $sent = ['whatsapp' => ['marketing' => 0, 'utility' => $noticeCounts['whatsapp'] ?? 0], 'email' => ['marketing' => 0, 'utility' => $noticeCounts['email'] ?? 0]];
        $approximate = false;
        $active = array_filter($rules, fn ($rule) => (bool) $rule->is_active);

        if ($active) {
            $rows = DB::table('automation_logs as l')->join('messages as m', 'm.id', '=', 'l.message_id')
                ->whereIn('l.automation_rule_id', array_map(fn ($rule) => $rule->id, $active))->where('l.created_at', '>=', now()->subDays(self::DAYS)->toIso8601String())
                ->whereIn('m.status', Campaigns::REACHED)
                ->groupBy('l.automation_rule_id', 'm.channel', 'l.is_notice')->selectRaw('l.automation_rule_id, m.channel, l.is_notice, count(*) AS total')->get();

            foreach ($rows as $row) {
                if (isset($sent[$row->channel])) {
                    $sent[$row->channel][$row->is_notice ? 'utility' : 'marketing'] += (int) $row->total;
                }
            }

            foreach ($active as $rule) {
                if (!FlowEngine::handles($rule) || $rows->contains('automation_rule_id', $rule->id)) {
                    continue;
                }

                $people = self::monthly($tenant, $rule->trigger_event, FlowSteps::config($rule), (int) $rule->repeat_days, $rule)['people'];
                $approximate = $approximate || $people > 0;

                foreach (FlowSteps::of($rule) as $step) {
                    if ($step['type'] === 'send') {
                        $channel = $step['channel'] === 'email' || !WhatsApp::connected($tenant->id) ? 'email' : 'whatsapp';
                        $sent[$channel][$step['purpose'] === 'promo' ? 'marketing' : 'utility'] += $people;
                    }
                }
            }
        }

        $result = [];

        foreach ($sent as $channel => $byCategory) {
            $total = null;

            foreach ($byCategory as $category => $count) {
                $amount = self::amount($tenant, $channel, $category, $count);
                $total = $amount === null ? $total : bcadd($total ?? '0', $amount, MessageWallet::SCALE);
            }

            $result[$channel] = $total;
        }

        return $result + ['approximate' => $approximate, 'days' => self::DAYS];
    }

    public static function spent(object $rule, string $from): array
    {
        $rows = DB::table('message_charges')->where('automation_rule_id', $rule->id)->where('created_at', '>=', $from)->whereNotIn('status', ['released', 'free'])
            ->groupBy('channel')->selectRaw('channel, sum(CASE WHEN channel = \'whatsapp\' THEN unit_cost ELSE unit_price END) AS total')->pluck('total', 'channel');

        return ['whatsapp' => isset($rows['whatsapp']) ? bcadd((string) $rows['whatsapp'], '0', MessageWallet::SCALE) : null, 'email' => isset($rows['email']) ? bcadd((string) $rows['email'], '0', MessageWallet::SCALE) : null];
    }

    public static function stats(Tenant $tenant, object $rule): array
    {
        $month = now($tenant->zone())->startOfMonth()->toIso8601String();
        $days = Campaigns::BOOKED_DAYS;
        $logs = fn () => DB::table('automation_logs as l')->join('messages as m', 'm.id', '=', 'l.message_id')
            ->where('l.automation_rule_id', $rule->id)->where('l.created_at', '>=', $month)->whereIn('m.status', Campaigns::REACHED);
        $firstTouch = $logs()->groupBy('l.customer_id')->selectRaw('l.customer_id, min(l.created_at) AS first_at');

        $booked = DB::query()->fromSub($firstTouch, 'f')->join('appointments as a', 'a.customer_id', '=', 'f.customer_id')
            ->whereRaw("a.created_at >= f.first_at AND a.created_at < f.first_at + interval '{$days} days'")->distinct()->count('f.customer_id');
        $sales = DB::query()->fromSub($firstTouch, 'f')->join('sales as s', 's.customer_id', '=', 'f.customer_id')
            ->whereIn('s.status', ['paid', 'partial', 'partially_refunded'])
            ->whereRaw("coalesce(s.paid_at, s.created_at) >= f.first_at AND coalesce(s.paid_at, s.created_at) < f.first_at + interval '{$days} days'")->sum('s.paid');

        $steps = FlowSteps::of($rule) ?? [];
        $runs = DB::table('automation_runs')->where('automation_rule_id', $rule->id)->whereRaw("(context->>'version')::int = ?", [(int) $rule->version])
            ->groupBy('step', 'status')->selectRaw('step, status, count(*) AS total')->get();
        $reasons = DB::table('automation_runs')->where('automation_rule_id', $rule->id)->where('entered_at', '>=', $month)->whereNotNull('stop_reason')
            ->groupBy('stop_reason')->selectRaw('stop_reason, count(*) AS total')->orderByDesc('total')->pluck('total', 'stop_reason');

        return [
            'entered'     => DB::table('automation_runs')->where('automation_rule_id', $rule->id)->where('entered_at', '>=', $month)->count(),
            'read'        => $logs()->where(fn ($q) => $q->where('m.status', 'read')->orWhereNotNull('l.opened_at'))->distinct()->count('l.customer_id'),
            'booked'      => $booked,
            'sales'       => number_format((float) $sales, 2, '.', ''),
            'cost'        => self::spent($rule, $month),
            'inside'      => FlowEngine::inside($rule->id),
            'booked_days' => $days,
            'steps'       => array_map(fn ($i) => [
                'step'    => $i,
                'reached' => (int) $runs->filter(fn ($r) => (int) $r->step >= $i)->sum('total'),
                'waiting' => (int) $runs->filter(fn ($r) => (int) $r->step === $i && $r->status === 'waiting')->sum('total'),
            ], array_keys($steps)),
            'stopped'     => $reasons->map(fn ($total, $reason) => ['reason' => $reason, 'label' => FlowEngine::REASONS[$reason] ?? $reason, 'total' => (int) $total])->values()->all(),
        ];
    }
}
