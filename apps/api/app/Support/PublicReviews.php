<?php

namespace App\Support;

use App\Models\Tenant;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PublicReviews
{
    public const PER_PAGE = 10;

    private const STARS = 'greatest(1, least(5, round(s.score / 2.0)::int))';

    public static function visible(Tenant $tenant, bool $withHidden = false): Builder
    {
        return DB::table('surveys as s')
            ->join('customers as c', 'c.id', '=', 's.customer_id')
            ->join('appointments as a', 'a.id', '=', 's.appointment_id')
            ->leftJoin('services as v', 'v.id', '=', 's.service_id')
            ->where('s.tenant_id', $tenant->id)->where('s.status', 'answered')->where('s.publish_consent', true)
            ->whereNotNull('s.comment')->whereNotNull('s.score')
            ->where('a.tenant_id', $tenant->id)->whereColumn('a.customer_id', 's.customer_id')->where('a.status', AppointmentFlow::COMPLETED)
            ->when(!$withHidden, fn ($q) => $q->whereNull('s.platform_hidden_at'));
    }

    public static function summary(Tenant $tenant): array
    {
        $rows = self::visible($tenant)->selectRaw(self::STARS . ' AS stars, count(*) AS total')->groupBy('stars')->pluck('total', 'stars');
        $count = (int) $rows->sum();

        return [
            'average'  => $count ? round($rows->map(fn ($total, $stars) => $stars * $total)->sum() / $count, 1) : null,
            'comments' => $count,
            'ratings'  => (int) DB::table('surveys')->where('tenant_id', $tenant->id)->where('status', 'answered')->whereNotNull('score')->count(),
            'stars'    => collect([5, 4, 3, 2, 1])->map(fn ($n) => ['stars' => $n, 'count' => (int) ($rows[$n] ?? 0)])->all(),
        ];
    }

    public static function page(Tenant $tenant, ?string $cursor = null, ?int $stars = null): array
    {
        [$at, $id] = self::decode($cursor);
        $rows = self::visible($tenant)
            ->when($stars, fn ($q, $n) => $q->whereRaw(self::STARS . ' = ?', [$n]))
            ->when($at, fn ($q) => $q->whereRaw('(s.answered_at, s.id) < (?::timestamptz, ?::uuid)', [$at, $id]))
            ->orderByDesc('s.answered_at')->orderByDesc('s.id')->limit(self::PER_PAGE + 1)
            ->selectRaw('s.id, ' . self::STARS . ' AS stars, s.comment, s.reply, s.replied_at, s.answered_at, s.answered_at::text AS answered_text, s.photo_path, s.platform_photo_hidden_at, c.first_name, c.last_name, v.name AS service')
            ->get();
        $more = $rows->count() > self::PER_PAGE;
        $rows = $rows->take(self::PER_PAGE);
        $last = $rows->last();
        $health = HealthData::sensitive($tenant);

        return [
            'items'       => $rows->map(fn ($row) => [
                'id'         => $row->id,
                'author'     => Surveys::shortName($row->first_name, $row->last_name),
                'stars'      => (int) $row->stars,
                'comment'    => $row->comment,
                'service'    => $health ? null : $row->service,
                'date'       => Carbon::parse($row->answered_at)->setTimezone($tenant->zone())->toDateString(),
                'reply'      => $row->reply,
                'photo'      => $row->photo_path && !$row->platform_photo_hidden_at ? Microsite::fileUrl($tenant, "reviews/{$row->id}/photo") : null,
            ])->values()->all(),
            'next_cursor' => $more && $last ? self::encode($last->answered_text, $last->id) : null,
        ];
    }

    public static function photoPath(Tenant $tenant, string $id): ?string
    {
        return self::visible($tenant)->where('s.id', $id)->whereNull('s.platform_photo_hidden_at')->value('s.photo_path');
    }

    private static function encode(string $at, string $id): string
    {
        return rtrim(strtr(base64_encode("{$at}|{$id}"), '+/', '-_'), '=');
    }

    private static function decode(?string $cursor): array
    {
        $parts = explode('|', (string) base64_decode(strtr((string) $cursor, '-_', '+/'), true));

        return count($parts) === 2 && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d+)?[+-]\d{2}(:?\d{2})?$/', $parts[0]) && \Illuminate\Support\Str::isUuid($parts[1])
            ? $parts
            : [null, null];
    }
}
