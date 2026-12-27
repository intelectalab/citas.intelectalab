<?php

namespace App\Support;

use App\Exceptions\WalletException;
use App\Models\SaaSPlan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class HomeGrowth
{
    public const CACHE_SECONDS = 600;

    public const MAX = 4;

    public const SOURCE_DAYS = 30;

    public static function for(User $user): bool
    {
        return $user->tenant_id !== null && ($user->isTenantAdmin() || $user->roles()->where('slug', 'manager')->exists()) && HomeMenu::own($user) === null;
    }

    public static function money(Tenant $tenant, User $user): bool
    {
        return $tenant->hasModule('pos') && $user->allows('reports.money');
    }

    private static function remember(Tenant $tenant, User $user, ?string $branchId, string $part, callable $build): mixed
    {
        return Cache::remember(TenantKeys::for($tenant->id, 'home-growth', $user->id, $branchId ?? 'all', $part, self::money($tenant, $user) ? 'money' : 'plain'), self::CACHE_SECONDS, $build);
    }

    public static function opportunities(Tenant $tenant, User $user, ?string $branchId): array
    {
        return self::remember($tenant, $user, $branchId, 'opportunities', fn () => self::findOpportunities($tenant, $user, $branchId));
    }

    public static function present(Tenant $tenant, User $user, ?string $branchId): array
    {
        $rest = self::remember($tenant, $user, $branchId, 'rest', fn () => self::rest($tenant, $user, $branchId));
        $goal = self::money($tenant, $user) ? HomeGoal::of($tenant, $branchId) + ['sold' => $rest['sold'], 'can_edit' => $user->allows('settings.edit')] : null;
        unset($rest['sold']);

        return ['opportunities' => self::opportunities($tenant, $user, $branchId), 'goal' => $goal, 'currency' => Currency::of($tenant)] + $rest;
    }

    private static function average(Tenant $tenant, ?string $branchId): object
    {
        return DB::table('appointments')->where('tenant_id', $tenant->id)->where('status', AppointmentFlow::COMPLETED)
            ->whereRaw('coalesce(currency, ?) = ?', [Currency::of($tenant), Currency::of($tenant)])
            ->where('starts_at', '>=', now()->subDays(90)->toIso8601String())
            ->when($branchId, fn ($q, $id) => $q->where('branch_id', $id))
            ->selectRaw('coalesce(avg(price), 0) AS price, coalesce(avg(extract(epoch FROM ends_at - starts_at)) / 3600, 0) AS hours')->first();
    }

    private static function campaign(Tenant $tenant, string $group, ?string $branchId): ?array
    {
        $segment = ['group' => $group] + ($branchId ? ['only_branch' => $branchId] : []);
        $found = Campaigns::audience($tenant, $segment, false, 'both')['channels'];
        $channel = ($found['whatsapp']['eligible'] ?? 0) > 0 ? 'whatsapp' : 'email';
        $count = (int) ($found[$channel]['eligible'] ?? 0);

        if ($count === 0) {
            return null;
        }

        try {
            $quote = MessageWallet::quote($tenant, $channel, 'marketing', $count);
        } catch (WalletException) {
            $quote = null;
        }

        return [
            'count'       => $count,
            'cost'        => $quote['total'] ?? null,
            'cost_currency' => MessageRates::CURRENCY,
            'approximate' => (bool) ($quote['approximate'] ?? false),
            'channel'     => $channel,
            'href'        => '/campaigns?' . http_build_query(['grupo' => $group, 'canal' => $channel]),
        ];
    }

    private static function offer(Tenant $tenant, User $user, ?string $branchId): ?array
    {
        if ($tenant->hasModule('marketing') || !Subscriptions::manages($user)) {
            return null;
        }

        $addon = Addons::catalog()->first(fn (object $row) => in_array('marketing', Addons::keysOf($row), true));
        $subscription = $addon ? $tenant->activeSubscription : null;

        if (!$subscription instanceof Subscription || Addons::included($addon, $subscription->plan instanceof SaaSPlan ? $subscription->plan : null) || Addons::active($tenant->id)->contains('addon_id', $addon->id)) {
            return null;
        }

        $count = Campaigns::customers($tenant, ['group' => 'inactive'] + ($branchId ? ['only_branch' => $branchId] : []))->count();

        if ($count === 0) {
            return null;
        }

        $cycle = $subscription->billing_cycle ?: 'monthly';

        return [
            'count' => $count,
            'days'  => Campaigns::rules($tenant)['inactive_days'],
            'href'  => '/companies?tab=plan',
            'offer' => [
                'name'     => (string) $addon->name,
                'price'    => self::text(Addons::unitPrice((float) $addon->monthly_price, $cycle)),
                'currency' => $addon->currency ?: 'PEN',
                'yearly'   => $cycle === 'yearly',
            ],
        ];
    }

    private static function freeHours(Tenant $tenant, ?string $branchId): int
    {
        $from = now($tenant->zone())->startOfDay()->addDay();
        $to = $from->copy()->addDay();
        $booked = DB::table('appointments')->where('tenant_id', $tenant->id)
            ->whereNotIn('status', AppointmentFlow::RELEASED)
            ->when($branchId, fn ($q, $id) => $q->where('branch_id', $id))
            ->where('starts_at', '>=', $from->toIso8601String())->where('starts_at', '<', $to->toIso8601String())
            ->groupBy('professional_id')
            ->selectRaw('professional_id, sum(extract(epoch FROM ends_at - starts_at)) / 60 AS minutes')
            ->pluck('minutes', 'professional_id');
        $free = 0;

        foreach (WorkMinutes::compute($tenant, $from, $to, $branchId)['by_pro'] as $id => $minutes) {
            $free += max(0, $minutes - (float) ($booked[$id] ?? 0));
        }

        return intdiv((int) $free, 60);
    }

    private static function findOpportunities(Tenant $tenant, User $user, ?string $branchId): array
    {
        $average = self::average($tenant, $branchId);
        $price = (float) $average->price;
        $found = [];
        $add = function (string $key, array $data, float $income) use (&$found) {
            $found[] = ['income' => $income, 'row' => ['key' => $key] + $data + ['days' => null, 'cost' => '0.0000', 'cost_currency' => MessageRates::CURRENCY, 'approximate' => false, 'channel' => null, 'offer' => null]];
        };

        if ($tenant->hasModule('marketing') && $user->allows('campaigns.create')) {
            foreach (['inactive', 'birthday_month'] as $group) {
                if ($data = self::campaign($tenant, $group, $branchId)) {
                    $add($group, $data + ['days' => $group === 'inactive' ? Campaigns::rules($tenant)['inactive_days'] : null], $data['count'] * $price);
                }
            }
        }

        if ($tenant->hasModule('agenda') && $user->allows('agenda.view') && $user->allows('services.edit') && ($hours = self::freeHours($tenant, $branchId)) > 0) {
            $add('free_hours', ['count' => $hours, 'href' => '/off-peak'], (float) $average->hours > 0 ? $hours / (float) $average->hours * $price : 0);
        }

        if ($user->allows('surveys.edit') && ($comments = HomeMenu::comments($tenant, $user, $branchId)) > 0) {
            $add('comments', ['count' => $comments, 'href' => '/surveys'], 0);
        }

        if ($offer = self::offer($tenant, $user, $branchId)) {
            $add('growth_offer', $offer, 0);
        }

        usort($found, fn (array $a, array $b) => $b['income'] <=> $a['income']);

        return array_column(array_slice($found, 0, self::MAX), 'row');
    }

    private static function sources(Tenant $tenant, ?string $branchId): array
    {
        return DB::table('appointments')->where('tenant_id', $tenant->id)
            ->when($branchId, fn ($q, $id) => $q->where('branch_id', $id))
            ->where('created_at', '>=', now()->subDays(self::SOURCE_DAYS)->toIso8601String())
            ->groupBy('source')->selectRaw('source, count(*) AS total')->orderByDesc('total')->orderBy('source')->get()
            ->map(fn (object $row) => ['key' => (string) $row->source, 'label' => (string) HomeBoard::source($row->source), 'count' => (int) $row->total])
            ->values()->all();
    }

    private static function week(Tenant $tenant, ?string $branchId): array
    {
        $today = now($tenant->zone())->startOfDay();
        $days = [];

        for ($day = $today->copy()->subDays(6); $day->lte($today); $day->addDay()) {
            $days[] = ['day' => $day->toDateString(), 'amount' => self::text(HomeBoard::collected($tenant->id, Currency::of($tenant), $branchId, $day->copy(), $day->copy()->addDay()))];
        }

        return $days;
    }

    private static function text(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }

    private static function site(Tenant $tenant): array
    {
        $summary = PublicReviews::summary($tenant);
        $live = Microsite::live($tenant);

        return [
            'live'     => $live,
            'rating'   => $summary['average'],
            'comments' => $summary['comments'],
            'photo'    => HomeToday::photo($tenant),
            'url'      => $live ? Marketplace::url($tenant) : null,
            'edit'     => '/marketplace',
        ];
    }

    private static function wallet(Tenant $tenant, User $user): array
    {
        $available = MessageWallet::available($tenant->id);
        $price = (string) (MessageRates::current('email', 'marketing')->price ?? '0');

        return [
            'available' => $available,
            'currency'  => MessageRates::CURRENCY,
            'emails'    => bccomp($price, '0', 4) > 0 ? max(0, (int) bcdiv($available, $price, 0)) : null,
            'can_topup' => $user->allows('wallet.topup'),
        ];
    }

    private static function rest(Tenant $tenant, User $user, ?string $branchId): array
    {
        $money = self::money($tenant, $user);
        $today = now($tenant->zone())->startOfDay();
        $reports = $user->allows('reports.view');

        return [
            'sold'    => $money ? self::text(HomeBoard::collected($tenant->id, Currency::of($tenant), $branchId, $today->copy()->startOfMonth(), $today->copy()->addDay())) : null,
            'sources' => $reports && $tenant->hasModule('agenda') ? self::sources($tenant, $branchId) : [],
            'week'    => $money ? self::week($tenant, $branchId) : null,
            'heat'    => $money && $reports && $tenant->hasModule('agenda') ? QuietHours::heat($tenant, $branchId) : null,
            'site'    => $user->allows('marketplace.view') ? self::site($tenant) : null,
            'wallet'  => $money && $user->allows('wallet.view') && MessageWallet::enabled() ? self::wallet($tenant, $user) : null,
        ];
    }
}
