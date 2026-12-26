<?php

namespace App\Support;

use App\Models\PlatformSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MarketplaceCatalog
{
    public const PER_PAGE = 12;

    public const FEATURED = 2;

    public const PRIOR_MEAN = 4.0;

    public const PRIOR_COUNT = 5;

    public const VOLUME_CAP = 50;

    public const DISTANCE_KM = 10;

    public const WEIGHTS = ['rating' => 40, 'volume' => 20, 'open' => 25, 'distance' => 15];

    public static function searchOpen(): bool
    {
        return !self::searchClosed() && self::zoneListings() >= Marketplace::openListings();
    }

    public static function searchClosed(): bool
    {
        return (PlatformSetting::value('marketplace')['search_open'] ?? true) === false;
    }

    private static function inZone(): \Illuminate\Database\Query\Builder
    {
        return DB::table('marketplace_listings as l')->where('l.status', 'published')
            ->whereExists(fn ($s) => $s->from('marketplace_locations as m')->whereColumn('m.listing_id', 'l.id')->whereIn('m.district_slug', Marketplace::ZONE));
    }

    public static function zoneListings(): int
    {
        return (int) MarketplaceReader::run(fn () => self::inZone()->count());
    }

    public static function image(string $id): ?string
    {
        if (!Str::isUuid($id)) {
            return null;
        }

        return MarketplaceReader::run(fn () => DB::table('marketplace_photos as p')->join('marketplace_listings as l', 'l.id', '=', 'p.listing_id')
            ->where('p.id', $id)->where('l.status', 'published')->value('p.path'));
    }

    public static function imageUrl(string $id): string
    {
        return rtrim((string) config('app.url'), '/') . '/api/public/marketplace/images/' . $id;
    }

    public static function listing(string $slug): ?array
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,99}$/', $slug)) {
            return null;
        }

        $data = MarketplaceReader::run(function () use ($slug) {
            $listing = DB::table('marketplace_listings')->where('slug', $slug)->where('status', 'published')->first();

            if (!$listing) {
                $moved = DB::table('marketplace_redirects as r')->join('marketplace_listings as l', 'l.tenant_ref', '=', 'r.tenant_ref')
                    ->where('r.old_slug', $slug)->where('l.status', 'published')->value('l.slug');

                return $moved ? ['redirect' => $moved] : null;
            }

            $photos = DB::table('marketplace_photos')->where('listing_id', $listing->id)->orderBy('sort')->get(['id', 'kind', 'ref']);
            $reviews = DB::table('marketplace_reviews')->where('listing_id', $listing->id)->whereNull('hidden_at')->orderByDesc('reviewed_at')->limit(30)
                ->get(['id', 'survey_ref', 'author', 'stars', 'comment', 'service', 'reviewed_at', 'reply', 'replied_at']);
            $reviewPhotos = $photos->where('kind', 'review')->keyBy('ref');
            $stars = DB::table('marketplace_reviews')->where('listing_id', $listing->id)->whereNull('hidden_at')
                ->selectRaw('stars, count(*) AS total')->groupBy('stars')->pluck('total', 'stars');

            return [
                'listing'   => self::card($listing, self::locations([$listing->id])->get($listing->id, collect()), $photos->firstWhere('kind', 'cover')?->id),
                'description' => $listing->description,
                'phone'     => $listing->phone,
                'socials'   => (object) (json_decode((string) $listing->socials, true) ?: []),
                'gallery'   => $photos->where('kind', 'gallery')->map(fn ($p) => self::imageUrl($p->id))->values(),
                'professionals' => collect(json_decode((string) $listing->professionals, true) ?: [])->map(fn ($p) => [
                    'name'  => $p['name'],
                    'bio'   => $p['bio'] ?? null,
                    'photo' => !empty($p['photo']) ? self::imageUrl($p['photo']) : null,
                ])->values(),
                'services'  => DB::table('marketplace_services')->where('listing_id', $listing->id)->orderBy('sort')
                    ->get(['service_ref as id', 'name', 'category', 'description', 'price_from', 'duration_minutes'])
                    ->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'category' => $s->category, 'description' => $s->description, 'price_from' => $s->price_from !== null ? (float) $s->price_from : null, 'duration_minutes' => (int) $s->duration_minutes])->values(),
                'reviews'   => $reviews->map(fn ($r) => [
                    'id'          => $r->id,
                    'author'      => $r->author,
                    'stars'       => (int) $r->stars,
                    'comment'     => $r->comment,
                    'service'     => $r->service,
                    'reviewed_at' => Carbon::parse($r->reviewed_at)->toIso8601String(),
                    'reply'       => $r->reply,
                    'replied_at'  => $r->replied_at ? Carbon::parse($r->replied_at)->toIso8601String() : null,
                    'photo'       => isset($reviewPhotos[$r->survey_ref]) ? self::imageUrl($reviewPhotos[$r->survey_ref]->id) : null,
                ])->values(),
                'stars'     => (object) collect([5, 4, 3, 2, 1])->mapWithKeys(fn ($n) => [$n => (int) ($stars[$n] ?? 0)])->all(),
                'updated_at' => Carbon::parse($listing->refreshed_at ?? $listing->updated_at)->toIso8601String(),
            ];
        });

        if (is_array($data) && isset($data['listing'])) {
            $tenant = PublicBooking::tenant($data['listing']['slug']);
            $data['portal_signup'] = $tenant && $tenant->allowsCustomerSignup();
        }

        return $data;
    }

    private static function locations(array $listingIds): Collection
    {
        return DB::table('marketplace_locations')->whereIn('listing_id', $listingIds)->orderBy('sort')
            ->get(['listing_id', 'name', 'address', 'district', 'district_slug', 'department', 'phone', 'latitude', 'longitude', 'hours'])
            ->groupBy('listing_id');
    }

    private static function card(object $listing, Collection $locations, ?string $coverId, ?array $near = null, ?int $weekday = null): array
    {
        $places = $locations->map(function ($l) use ($near) {
            $lat = $l->latitude !== null ? (float) $l->latitude : null;
            $lng = $l->longitude !== null ? (float) $l->longitude : null;

            return [
                'name'        => $l->name,
                'address'     => $l->address,
                'district'    => $l->district,
                'district_slug' => $l->district_slug,
                'department'  => $l->department,
                'phone'       => $l->phone,
                'latitude'    => $lat,
                'longitude'   => $lng,
                'distance_km' => $near && $lat !== null && $lng !== null ? round(self::km($near[0], $near[1], $lat, $lng), 1) : null,
                'hours'       => (object) (json_decode((string) $l->hours, true) ?: []),
            ];
        })->sortBy(fn ($p) => $p['distance_km'] ?? INF)->values();

        return [
            'slug'          => $listing->slug,
            'name'          => $listing->name,
            'business_type' => $listing->business_type,
            'business_type_slug' => $listing->business_type_slug,
            'business_group' => $listing->business_group,
            'business_group_slug' => $listing->business_group_slug,
            'price_from'    => $listing->price_from !== null ? (float) $listing->price_from : null,
            'currency'      => $listing->currency,
            'rating'        => $listing->rating_avg !== null ? round((float) $listing->rating_avg, 1) : null,
            'reviews'       => (int) $listing->rating_count,
            'featured'      => (bool) $listing->featured,
            'cover'         => $coverId ? self::imageUrl($coverId) : null,
            'locations'     => $places,
            'open_on_day'   => $weekday === null ? null : $places->contains(fn ($p) => !empty(((array) $p['hours'])[$weekday] ?? [])),
            'booking_path'  => '/reservar/' . $listing->slug . '?origen=marketplace',
        ];
    }

    public static function km(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $r * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    public static function score(?float $rating, int $count, ?bool $openOnDay, ?float $distanceKm): float
    {
        $parts = [
            'rating' => (($count * ($rating ?? 0)) + (self::PRIOR_COUNT * self::PRIOR_MEAN)) / ($count + self::PRIOR_COUNT) / 5,
            'volume' => min(1, log10(1 + $count) / log10(1 + self::VOLUME_CAP)),
        ];

        if ($openOnDay !== null) {
            $parts['open'] = $openOnDay ? 1.0 : 0.0;
        }

        if ($distanceKm !== null) {
            $parts['distance'] = max(0, 1 - min($distanceKm, self::DISTANCE_KM) / self::DISTANCE_KM);
        }

        $weights = array_intersect_key(self::WEIGHTS, $parts);
        $total = array_sum(array_map(fn (string $key) => $weights[$key] * $parts[$key], array_keys($parts)));

        return round($total / array_sum($weights), 6);
    }

    public static function search(array $filters): array
    {
        $text = Marketplace::searchable([$filters['q'] ?? null]);
        $near = isset($filters['lat'], $filters['lng']) && is_numeric($filters['lat']) && is_numeric($filters['lng']) ? [(float) $filters['lat'], (float) $filters['lng']] : null;
        $weekday = isset($filters['day']) && $filters['day'] !== '' ? ((int) $filters['day']) % 7 : null;
        $page = max(1, (int) ($filters['page'] ?? 1));

        return MarketplaceReader::run(function () use ($filters, $text, $near, $weekday, $page) {
            $query = DB::table('marketplace_listings as l')->where('l.status', 'published')
                ->when($filters['group'] ?? null, fn ($q, $g) => $q->where('l.business_group_slug', $g))
                ->when($filters['type'] ?? null, fn ($q, $t) => $q->where('l.business_type_slug', $t))
                ->when($filters['district'] ?? null, fn ($q, $d) => $q->whereExists(fn ($s) => $s->from('marketplace_locations as m')->whereColumn('m.listing_id', 'l.id')->where('m.district_slug', $d)));

            foreach (array_filter(explode(' ', $text), fn ($w) => mb_strlen($w) >= 2) as $word) {
                $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $word) . '%';
                $query->where(fn ($q) => $q->where('l.search_text', 'like', $like)
                    ->orWhereExists(fn ($s) => $s->from('marketplace_services as v')->whereColumn('v.listing_id', 'l.id')->where('v.search_text', 'like', $like)));
            }

            $listings = $query->limit(500)->get();
            $locations = self::locations($listings->pluck('id')->all());
            $covers = DB::table('marketplace_photos')->whereIn('listing_id', $listings->pluck('id'))->whereIn('kind', ['cover', 'gallery'])
                ->orderByRaw("kind = 'cover' DESC")->orderBy('sort')->get(['id', 'listing_id'])->unique('listing_id')->pluck('id', 'listing_id');
            $matches = $text !== '' ? DB::table('marketplace_services')->whereIn('listing_id', $listings->pluck('id'))
                ->where(function ($q) use ($text) {
                    foreach (array_filter(explode(' ', $text), fn ($w) => mb_strlen($w) >= 2) as $word) {
                        $q->orWhere('search_text', 'like', '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $word) . '%');
                    }
                })->orderBy('sort')->get(['listing_id', 'service_ref', 'name', 'price_from', 'duration_minutes'])->groupBy('listing_id') : collect();

            $cards = $listings->map(function ($l) use ($locations, $covers, $near, $weekday, $matches) {
                $card = self::card($l, $locations->get($l->id, collect()), $covers[$l->id] ?? null, $near, $weekday);
                $distance = $card['locations']->first()['distance_km'] ?? null;
                $card['score'] = self::score($card['rating'], $card['reviews'], $card['open_on_day'], $distance);
                $card['services'] = ($matches[$l->id] ?? collect())->take(3)->map(fn ($s) => ['id' => $s->service_ref, 'name' => $s->name, 'price_from' => $s->price_from !== null ? (float) $s->price_from : null, 'duration_minutes' => (int) $s->duration_minutes])->values();

                return $card;
            })->sortBy([['score', 'desc'], ['name', 'asc']])->values();

            $seed = (int) now('America/Lima')->format('YmdH');
            $featured = $cards->where('featured', true)->sortBy(fn ($c) => crc32($c['slug'] . $seed))->take(self::FEATURED)->values();
            $total = $cards->count();

            return [
                'featured' => $page === 1 ? $featured->map(fn ($c) => array_diff_key($c, ['score' => 1]))->values() : [],
                'items'    => $cards->forPage($page, self::PER_PAGE)->map(fn ($c) => array_diff_key($c, ['score' => 1]))->values(),
                'total'    => $total,
                'page'     => $page,
                'pages'    => max(1, (int) ceil($total / self::PER_PAGE)),
            ];
        });
    }

    public static function filters(): array
    {
        return MarketplaceReader::run(function () {
            $groups = DB::table('marketplace_listings')->where('status', 'published')->whereNotNull('business_group_slug')
                ->selectRaw('business_group_slug AS slug, min(business_group) AS name, count(*) AS total')->groupBy('business_group_slug')->orderBy('name')->get();
            $types = DB::table('marketplace_listings')->where('status', 'published')->whereNotNull('business_type_slug')
                ->selectRaw('business_type_slug AS slug, min(business_type) AS name, min(business_group_slug) AS group_slug, count(*) AS total')->groupBy('business_type_slug')->orderBy('name')->get();
            $districts = DB::table('marketplace_locations as m')->join('marketplace_listings as l', 'l.id', '=', 'm.listing_id')->where('l.status', 'published')->whereNotNull('m.district_slug')
                ->selectRaw('m.district_slug AS slug, min(m.district) AS name, count(DISTINCT l.id) AS total')->groupBy('m.district_slug')->orderBy('name')->get();

            return [
                'groups'    => $groups->map(fn ($g) => ['slug' => $g->slug, 'name' => $g->name, 'total' => (int) $g->total])->values(),
                'types'     => $types->map(fn ($t) => ['slug' => $t->slug, 'name' => $t->name, 'group' => $t->group_slug, 'total' => (int) $t->total])->values(),
                'districts' => $districts->map(fn ($d) => ['slug' => $d->slug, 'name' => $d->name, 'total' => (int) $d->total, 'zone' => in_array($d->slug, Marketplace::ZONE, true)])->values(),
            ];
        });
    }

    public static function progress(): array
    {
        return MarketplaceReader::run(function () {
            $rows = self::inZone()
                ->selectRaw("coalesce(business_group, 'Otro rubro') AS name, count(*) AS total")->groupBy('business_group')->orderByDesc('total')->get();
            $listings = (int) $rows->sum('total');
            $groups = $rows->where('total', '>=', Marketplace::OPEN_PER_GROUP)->count();

            return [
                'zone'      => Marketplace::ZONE_NAME,
                'districts' => Marketplace::ZONE,
                'listings'  => $listings,
                'needed'    => Marketplace::openListings(),
                'groups'    => $rows->map(fn ($r) => ['name' => $r->name, 'total' => (int) $r->total])->values(),
                'groups_ready' => $groups,
                'groups_needed' => Marketplace::OPEN_GROUPS,
                'per_group' => Marketplace::OPEN_PER_GROUP,
                'reached'   => $listings >= Marketplace::openListings() && $groups >= Marketplace::OPEN_GROUPS,
            ];
        });
    }

    public static function sitemap(): array
    {
        $open = self::searchOpen();

        return MarketplaceReader::run(function () use ($open) {
            $rows = DB::table('marketplace_listings')->where('status', 'published')->orderBy('slug')->get(['id', 'slug', 'name', 'business_type', 'refreshed_at', 'updated_at']);
            $districts = DB::table('marketplace_locations')->whereIn('listing_id', $rows->pluck('id'))->whereNotNull('district')->orderBy('sort')->get(['listing_id', 'district'])->groupBy('listing_id');
            $listings = $rows->map(fn ($l) => [
                'slug' => $l->slug, 'name' => $l->name, 'business_type' => $l->business_type,
                'districts' => ($districts[$l->id] ?? collect())->pluck('district')->unique()->values()->all(),
                'updated_at' => Carbon::parse($l->refreshed_at ?? $l->updated_at)->toIso8601String(),
            ])->values();
            $pages = $open
                ? DB::table('marketplace_locations as m')->join('marketplace_listings as l', 'l.id', '=', 'm.listing_id')->where('l.status', 'published')
                    ->whereNotNull('m.district_slug')->whereNotNull('l.business_type_slug')
                    ->selectRaw('l.business_type_slug AS type, min(l.business_type) AS type_name, m.district_slug AS district, min(m.district) AS district_name, count(DISTINCT l.id) AS total')
                    ->groupBy('l.business_type_slug', 'm.district_slug')->havingRaw('count(DISTINCT l.id) >= 3')->get()
                    ->map(fn ($p) => ['type' => $p->type, 'type_name' => $p->type_name, 'district' => $p->district, 'district_name' => $p->district_name, 'total' => (int) $p->total])->values()
                : collect();

            return ['search_open' => $open, 'listings' => $listings, 'pages' => $pages];
        });
    }
}
