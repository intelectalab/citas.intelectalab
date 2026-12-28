<?php

namespace App\Support;

use App\Models\PlatformSetting;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PlatformMargin
{
    public const SETTING = 'addon_offer';

    public const ADDON = 'crece';

    public const MODULES = ['marketing', 'automations'];

    public const SCALE = 6;

    public const MONTHS = 6;

    public const OFFER_LIMIT = 20;

    public static function minInactive(): int
    {
        $stored = PlatformSetting::value(self::SETTING);

        return max(1, (int) (is_array($stored) ? ($stored['min_inactive'] ?? 50) : 50));
    }

    private static function charges(Carbon $from, Carbon $to, string $channel)
    {
        return DB::table('message_charges as c')->where('c.channel', $channel)->whereNotNull('c.settled_at')
            ->where('c.settled_at', '>=', $from->copy()->utc()->toIso8601String())->where('c.settled_at', '<', $to->copy()->utc()->toIso8601String());
    }

    private static function email(Carbon $from, Carbon $to)
    {
        return self::charges($from, $to, 'email')->where('c.shadow', false)->whereIn('c.status', ['charged', 'included'])
            ->selectRaw("count(*) FILTER (WHERE c.status = 'charged') AS sent, count(*) FILTER (WHERE c.status = 'included') AS included,
                coalesce(sum(c.unit_price) FILTER (WHERE c.status = 'charged'), 0) AS charged,
                coalesce(sum(c.unit_cost) FILTER (WHERE c.status = 'charged'), 0) AS cost,
                coalesce(sum(c.unit_cost) FILTER (WHERE c.status = 'included'), 0) AS included_cost");
    }

    private static function money(object $row): array
    {
        $charged = bcadd((string) $row->charged, '0', self::SCALE);
        $cost = bcadd((string) $row->cost, '0', self::SCALE);

        return [
            'sent'          => (int) $row->sent,
            'charged'       => $charged,
            'cost'          => $cost,
            'margin_net'    => self::net($charged, $cost),
            'included'      => (int) $row->included,
            'included_cost' => bcadd((string) $row->included_cost, '0', self::SCALE),
        ];
    }

    public static function net(string $charged, string $cost): string
    {
        $rate = bcadd('1', bcdiv((string) PlanInvoices::TAX_RATE, '100', 4), 4);
        $value = bcsub(bcdiv($charged, $rate, 12), $cost, 12);

        return bcadd($value, bccomp($value, '0', 12) < 0 ? '-0.0000005' : '0.0000005', self::SCALE);
    }

    public static function totals(Carbon $from, Carbon $to): array
    {
        return Rls::bypass(fn () => self::money(self::email($from, $to)->first()));
    }

    public static function liability(): string
    {
        return Rls::bypass(fn () => (string) (DB::table('message_wallets')->sum('balance') ?: '0.0000'));
    }

    public static function report(Carbon $from, Carbon $to): array
    {
        return Rls::bypass(function () use ($from, $to) {
            $names = DB::table('tenants')->pluck('name', 'id');
            $zone = PlatformReports::ZONE;
            $email = self::email($from, $to)->addSelect('c.tenant_id')->groupBy('c.tenant_id')->get()
                ->map(fn ($row) => ['id' => $row->tenant_id, 'name' => (string) ($names[$row->tenant_id] ?? '')] + self::money($row))
                ->sort(fn ($a, $b) => bccomp($b['charged'], $a['charged'], self::SCALE) ?: strcmp($a['name'], $b['name']))->values()->all();

            $last = $to->copy()->subSecond()->setTimezone($zone)->startOfMonth();
            $first = $last->copy()->subMonths(self::MONTHS - 1);
            $grouped = self::email($first, $last->copy()->addMonth())
                ->selectRaw("to_char(c.settled_at at time zone '{$zone}', 'YYYY-MM') AS month")->groupBy('month')->get()->keyBy('month');
            $months = [];
            for ($month = $first->copy(); $month->lte($last); $month->addMonth()) {
                $row = $grouped[$month->format('Y-m')] ?? (object) ['sent' => 0, 'included' => 0, 'charged' => '0', 'cost' => '0', 'included_cost' => '0'];
                $months[] = ['month' => $month->format('Y-m')] + self::money($row);
            }

            return [
                'from'     => $from->copy()->setTimezone($zone)->format('Y-m-d'),
                'to'       => $to->copy()->subSecond()->setTimezone($zone)->format('Y-m-d'),
                'currency' => MessageRates::CURRENCY,
                'tax_rate' => PlanInvoices::TAX_RATE,
                'enabled'  => MessageWallet::enabled(),
            ] + self::totals($from, $to) + [
                'liability' => self::liability(),
                'by_tenant' => $email,
                'by_month'  => $months,
                'whatsapp'  => self::whatsapp($from, $to, $names),
                'addon'     => self::addon($from, $to),
            ];
        });
    }

    private static function whatsapp(Carbon $from, Carbon $to, Collection $names): array
    {
        $rows = self::charges($from, $to, 'whatsapp')->where('c.status', 'external')->groupBy('c.tenant_id', 'c.category')
            ->selectRaw('c.tenant_id, c.category, count(*) AS sent, sum(c.unit_cost) AS cost')->get();
        $sum = fn (Collection $group) => $group->reduce(fn ($total, $row) => bcadd($total, (string) $row->cost, self::SCALE), '0');

        return [
            'sent'        => (int) $rows->sum('sent'),
            'approx_cost' => $sum($rows),
            'by_tenant'   => $rows->groupBy('tenant_id')->map(fn (Collection $group, $id) => [
                'id'          => (string) $id,
                'name'        => (string) ($names[$id] ?? ''),
                'sent'        => (int) $group->sum('sent'),
                'marketing'   => (int) $group->where('category', 'marketing')->sum('sent'),
                'approx_cost' => $sum($group),
            ])->sortBy([['sent', 'desc'], ['name', 'asc']])->values()->all(),
        ];
    }

    private static function addon(Carbon $from, Carbon $to): ?array
    {
        $addon = DB::table('saas_addons')->where('code', self::ADDON)->first();

        if (!$addon) {
            return null;
        }

        $rows = DB::table('tenant_addons as a')->join('tenants as t', 't.id', '=', 'a.tenant_id')->whereNull('t.deleted_at')->where('a.addon_id', $addon->id)
            ->orderBy('t.name')->get(['a.*', 't.name as company']);
        $in = fn ($value) => $value && Carbon::parse($value)->gte($from) && Carbon::parse($value)->lt($to);
        $have = $rows->filter(fn ($row) => $row->status === 'active' && (!$row->ends_at || Carbon::parse($row->ends_at)->isFuture()));
        $monthly = '0';
        $items = $have->map(function ($row) use (&$monthly) {
            $subscription = Subscriptions::latest($row->tenant_id);
            $pays = !$row->ends_at && $subscription && Subscriptions::mrr($subscription) > 0;
            $amount = $pays ? bcmul((string) $row->monthly_price, (string) $row->quantity, 2) : '0.00';
            $monthly = bcadd($monthly, $amount, 2);

            return ['id' => $row->tenant_id, 'name' => $row->company, 'monthly' => $amount, 'since' => Carbon::parse($row->since)->toIso8601String(), 'ends_at' => $row->ends_at ? Carbon::parse($row->ends_at)->toIso8601String() : null];
        })->values()->all();

        return [
            'name'         => (string) $addon->name,
            'price'        => (string) $addon->monthly_price,
            'currency'     => $addon->currency ?: MessageRates::CURRENCY,
            'monthly'      => $monthly,
            'items'        => $items,
            'joined'       => $rows->filter(fn ($row) => $row->status !== 'pending' && $in($row->since))->count(),
            'left'         => $rows->filter(fn ($row) => $row->status === 'removed' && $in($row->removed_at))->count(),
            'min_inactive' => self::minInactive(),
            'offer'        => self::offer($addon),
        ];
    }

    private static function offer(object $addon): array
    {
        $min = self::minInactive();
        $having = $addon->id;

        return Cache::remember("platform:addon-offer:{$having}:{$min}", 600, function () use ($min) {
            $busy = DB::table('customers')->whereNull('deleted_at')->groupBy('tenant_id')->havingRaw('count(*) > ?', [$min])->pluck('tenant_id');

            return Tenant::whereNull('deleted_at')->where('status', 'active')->whereIn('id', $busy)->orderBy('name')->get()
                ->filter(fn (Tenant $tenant) => !Subscriptions::lockedFor($tenant) && !$tenant->hasModule(self::MODULES[0]))
                ->map(fn (Tenant $tenant) => ['id' => $tenant->id, 'name' => $tenant->name, 'inactive' => Campaigns::customers($tenant, ['group' => 'inactive'])->count()])
                ->filter(fn (array $row) => $row['inactive'] > $min)->sortBy([['inactive', 'desc'], ['name', 'asc']])->take(self::OFFER_LIMIT)->values()->all();
        });
    }

    public static function sheets(array $report): array
    {
        $columns = fn (array $headers) => array_map(fn ($header) => ['header' => $header], $headers);
        $amount = fn (string $value) => round((float) $value, 4);

        return [
            ['sheet' => 'Correos por empresa', 'columns' => $columns(['Empresa', 'Correos cobrados', 'Cobrado con IGV', 'Costo', 'Ganancia sin IGV', 'Correos incluidos en el plan', 'Costo de los incluidos']),
                'rows' => [
                    ...array_map(fn ($row) => [$row['name'], $row['sent'], $amount($row['charged']), $amount($row['cost']), $amount($row['margin_net']), $row['included'], $amount($row['included_cost'])], $report['by_tenant']),
                    ['Total', $report['sent'], $amount($report['charged']), $amount($report['cost']), $amount($report['margin_net']), $report['included'], $amount($report['included_cost'])],
                ]],
            ['sheet' => 'Correos por mes', 'columns' => $columns(['Mes', 'Correos cobrados', 'Cobrado con IGV', 'Costo', 'Ganancia sin IGV', 'Costo de los incluidos']),
                'rows' => array_map(fn ($row) => [$row['month'], $row['sent'], $amount($row['charged']), $amount($row['cost']), $amount($row['margin_net']), $amount($row['included_cost'])], $report['by_month'])],
            ['sheet' => 'WhatsApp (lo cobra Meta)', 'columns' => $columns(['Empresa', 'Mensajes', 'De promoción', 'Costo aproximado que paga a Meta']),
                'rows' => array_map(fn ($row) => [$row['name'], $row['sent'], $row['marketing'], $amount($row['approx_cost'])], $report['whatsapp']['by_tenant'])],
        ];
    }
}
