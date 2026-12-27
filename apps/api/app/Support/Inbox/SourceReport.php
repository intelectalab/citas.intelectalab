<?php

namespace App\Support\Inbox;

use App\Models\Tenant;
use App\Models\User;
use App\Support\Access;
use App\Support\AppointmentFlow;
use App\Support\Currency;
use App\Support\Person;
use App\Support\Reports;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SourceReport
{
    public const PERIODS = ['month' => 'Este mes', 'prev' => 'El mes pasado', 'quarter' => 'Los últimos 3 meses'];

    public static function range(Tenant $tenant, string $period): array
    {
        $start = now($tenant->zone())->startOfMonth();

        return match ($period) {
            'prev'    => [$start->copy()->subMonth(), $start->copy()],
            'quarter' => [$start->copy()->subMonths(2), $start->copy()->addMonth()],
            default   => [$start->copy(), $start->copy()->addMonth()],
        };
    }

    public static function months(Carbon $from, Carbon $to): array
    {
        $months = [];

        for ($month = $from->copy(); $month->lt($to); $month->addMonth()) {
            $months[] = $month->format('Y-m');
        }

        return $months;
    }

    public static function saveSpend(Tenant $tenant, string $source, string $month, ?string $amount): void
    {
        DB::transaction(function () use ($tenant, $source, $month, $amount) {
            InboxSettings::lock('inbox-spend:' . $tenant->id);
            $spend = (array) InboxSettings::get($tenant->id, 'inbox.spend', []);
            unset($spend[$month][$source]);

            if ($amount !== null) {
                $spend[$month][$source] = $amount;
            }

            InboxSettings::put($tenant->id, ['inbox.spend' => (object) array_filter($spend)]);
        });
    }

    private static function bookings(Tenant $tenant, Carbon $from, Carbon $to, ?string $branchId): \Illuminate\Support\Collection
    {
        $days = (int) config('inbox.booking_days');

        return collect(DB::select("
            SELECT DISTINCT ON (a.id) a.id, a.status, c.id AS conversation_id, c.source, c.source_detail
            FROM appointments a
            JOIN whatsapp_conversations c ON c.tenant_id = a.tenant_id AND c.customer_id = a.customer_id
                AND c.first_inbound_at <= a.created_at AND a.created_at <= c.first_inbound_at + make_interval(days => ?)
            WHERE a.tenant_id = ? AND c.first_inbound_at >= ? AND c.first_inbound_at < ? " . ($branchId ? 'AND a.branch_id = ?' : '') . '
            ORDER BY a.id, c.first_inbound_at DESC, c.id
        ', array_merge([$days, $tenant->id, $from->copy()->utc()->toIso8601String(), $to->copy()->utc()->toIso8601String()], $branchId ? [$branchId] : [])));
    }

    private static function sales(Tenant $tenant, array $appointmentIds): array
    {
        $amounts = [];

        foreach (array_chunk($appointmentIds, 1000) as $chunk) {
            DB::table('sale_items as i')->join('sales as s', 's.id', '=', 'i.sale_id')
                ->where('s.tenant_id', $tenant->id)->whereIn('s.status', Reports::PAID)->where('s.currency', Currency::of($tenant))->whereIn('i.appointment_id', $chunk)
                ->distinct()->get(['s.id', 's.total', 'i.appointment_id'])
                ->unique('id')->each(function ($sale) use (&$amounts) {
                    $amounts[$sale->appointment_id] = ($amounts[$sale->appointment_id] ?? 0) + (float) $sale->total;
                });
        }

        return $amounts;
    }

    private static function row(\Illuminate\Support\Collection $conversations, \Illuminate\Support\Collection $bookings, array $sales, bool $money): array
    {
        $total = $conversations->count();
        $booked = $bookings->pluck('conversation_id')->unique()->count();

        return [
            'conversations' => $total,
            'bookings'      => $bookings->count(),
            'booked_rate'   => $total > 0 ? round($booked * 100 / $total, 1) : 0,
            'attended'      => $bookings->where('status', AppointmentFlow::COMPLETED)->count(),
            'sales'         => $money ? round($bookings->sum(fn ($b) => $sales[$b->id] ?? 0), 2) : null,
        ];
    }

    public static function build(Tenant $tenant, User $user, string $period): array
    {
        $period = isset(self::PERIODS[$period]) ? $period : 'month';
        [$from, $to] = self::range($tenant, $period);
        $branch = Access::branchLimit($user);
        $money = $user->allows('reports.money');
        $months = self::months($from, $to);
        $conversations = DB::table('whatsapp_conversations')->where('tenant_id', $tenant->id)
            ->where('first_inbound_at', '>=', $from->copy()->utc()->toIso8601String())->where('first_inbound_at', '<', $to->copy()->utc()->toIso8601String())
            ->get(['id', 'source', 'source_detail', 'first_inbound_at', 'first_reply_at']);
        $bookings = self::bookings($tenant, $from, $to, $branch);
        $sales = $money ? self::sales($tenant, $bookings->pluck('id')->all()) : [];
        $spend = (array) InboxSettings::get($tenant->id, 'inbox.spend', []);

        $sources = collect(Sources::LABELS)->map(function ($label, $source) use ($conversations, $bookings, $sales, $money, $spend, $months) {
            $row = self::row($conversations->where('source', $source), $bookings->where('source', $source), $sales, $money);
            $amounts = array_filter(array_map(fn ($month) => $spend[$month][$source] ?? null, $months), fn ($amount) => $amount !== null);
            $invested = $amounts ? round(array_sum(array_map('floatval', $amounts)), 2) : null;

            return ['source' => $source, 'label' => $label] + $row + [
                'invested'       => $money ? $invested : null,
                'cost_per_visit' => $money && $invested !== null && $row['attended'] > 0 ? round($invested / $row['attended'], 2) : null,
            ];
        })->reject(fn ($row) => $row['source'] === 'web' && $row['conversations'] === 0)->values()->all();

        $adOf = fn ($c) => ($detail = Sources::detail($c)) ? ($detail['source_id'] ?? $detail['headline'] ?? '') : '';
        $ads = $conversations->where('source', 'ad')->groupBy($adOf)->map(function ($rows, $key) use ($bookings, $sales, $money, $adOf) {
            $detail = Sources::detail($rows->first()) ?? [];

            return ['id' => (string) $key, 'title' => $detail['headline'] ?? ($key !== '' ? "Anuncio {$key}" : 'Anuncio sin título'), 'url' => $detail['source_url'] ?? null]
                + self::row($rows, $bookings->where('source', 'ad')->filter(fn ($b) => (string) $adOf($b) === (string) $key), $sales, $money);
        })->sortByDesc('conversations')->values()->all();

        return [
            'period'   => $period,
            'periods'  => collect(self::PERIODS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'months'   => $months,
            'from'     => $from->toDateString(),
            'to'       => $to->copy()->subDay()->toDateString(),
            'currency' => Currency::of($tenant),
            'money'    => $money,
            'branch'   => $branch ? DB::table('branches')->where('tenant_id', $tenant->id)->where('id', $branch)->value('name') : null,
            'can'      => ['spend' => $user->allows('messages.edit') && $money],
            'totals'   => self::row($conversations, $bookings, $sales, $money),
            'sources'  => $sources,
            'ads'      => $ads,
            'spend'    => $money ? (object) array_intersect_key($spend, array_flip($months)) : (object) [],
            'team'     => self::team($tenant, $conversations),
        ];
    }

    private static function team(Tenant $tenant, \Illuminate\Support\Collection $conversations): array
    {
        $answered = $conversations->whereNotNull('first_reply_at')->keyBy('id');
        $calendar = Shifts::calendar($tenant);
        $times = [];

        foreach ($answered->keys()->chunk(1000) as $chunk) {
            $ids = $chunk->all();
            $first = DB::table('whatsapp_messages')->whereIn('conversation_id', $ids)->where('direction', 'out')->whereNotNull('sent_by')->whereNull('message_id')->where('status', '!=', 'failed')
                ->orderBy('created_at')->get(['conversation_id', 'sent_by', 'created_at'])->unique('conversation_id');
            $handed = DB::table('assistant_logs')->whereIn('conversation_id', $ids)->whereIn('action', ['handoff', 'blocked', 'error'])->orderBy('created_at')->get(['conversation_id', 'created_at'])->groupBy('conversation_id');

            foreach ($first as $reply) {
                $conversation = $answered[$reply->conversation_id];
                $end = Carbon::parse($conversation->first_reply_at);
                $start = Carbon::parse($conversation->first_inbound_at);

                foreach ($handed->get($conversation->id, collect()) as $log) {
                    $at = Carbon::parse($log->created_at);
                    $start = $at->gt($start) && $at->lte($end) ? $at : $start;
                }

                $times[$reply->sent_by][] = Shifts::minutes($calendar, $start, $end);
            }
        }

        $open = DB::table('whatsapp_conversations')->where('tenant_id', $tenant->id)->where('status', '!=', 'closed')->whereNotNull('assigned_to')->groupBy('assigned_to')->selectRaw('assigned_to, count(*) AS total')->pluck('total', 'assigned_to');
        $ids = array_values(array_unique([...array_keys($times), ...$open->keys()->all(), ...Visibility::team($tenant)->pluck('id')->all()]));

        return DB::table('users')->where('tenant_id', $tenant->id)->whereIn('id', $ids)->orderBy('first_name')->get(['id', 'first_name', 'last_name'])->map(fn ($u) => [
            'id'      => $u->id,
            'name'    => Person::name($u),
            'open'    => (int) ($open[$u->id] ?? 0),
            'replies' => count($times[$u->id] ?? []),
            'minutes' => !empty($times[$u->id]) ? (int) round(array_sum($times[$u->id]) / count($times[$u->id])) : null,
        ])->all();
    }
}
