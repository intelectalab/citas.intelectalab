<?php

namespace App\Support;

use App\Http\Controllers\Api\ProfessionalPhotoController;
use App\Jobs\ProjectMarketplaceJob;
use App\Models\Branch;
use App\Models\BusinessType;
use App\Models\Professional;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\Tenant;
use App\Models\TenantSetting;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class Marketplace
{
    public const TERMS_VERSION = '2026-12-15';

    public const ZONE = ['miraflores', 'san-isidro', 'barranco', 'surquillo', 'santiago-de-surco'];

    public const ZONE_NAME = 'Lima Moderna';

    public static function openListings(): int
    {
        return max(1, (int) config('marketplace.open_listings', 30));
    }

    public const OPEN_GROUPS = 3;

    public const OPEN_PER_GROUP = 5;

    public const COLUMNS = [
        'marketplace_listings'  => ['id', 'tenant_ref', 'slug', 'name', 'business_type', 'business_type_slug', 'business_group', 'business_group_slug', 'description', 'phone', 'socials', 'professionals', 'price_from', 'currency', 'rating_avg', 'rating_count', 'featured', 'photos_limit', 'search_text', 'status', 'suspended_reason', 'suspended_at', 'published_at', 'refreshed_at', 'created_at', 'updated_at'],
        'marketplace_locations' => ['id', 'listing_id', 'branch_ref', 'name', 'address', 'district', 'district_slug', 'department', 'phone', 'latitude', 'longitude', 'hours', 'sort'],
        'marketplace_services'  => ['id', 'listing_id', 'service_ref', 'name', 'category', 'description', 'price_from', 'duration_minutes', 'search_text', 'sort'],
        'marketplace_photos'    => ['id', 'listing_id', 'kind', 'ref', 'path', 'sort'],
        'marketplace_reviews'   => ['id', 'listing_id', 'survey_ref', 'author', 'stars', 'comment', 'service', 'reviewed_at', 'reply', 'replied_at', 'hidden_at', 'hidden_reason', 'photo_hidden_at', 'photo_hidden_reason'],
        'marketplace_redirects' => ['old_slug', 'tenant_ref', 'created_at'],
    ];

    public static function settings(Tenant $tenant): array
    {
        $row = $tenant->settings;
        $stored = $row instanceof TenantSetting ? ($row->marketplace ?? []) : [];

        return [
            'published'   => (bool) ($stored['published'] ?? false),
            'accepted_at' => $stored['accepted_at'] ?? null,
            'show_phone'  => (bool) ($stored['show_phone'] ?? true),
            'description' => trim((string) ($stored['description'] ?? '')) ?: null,
            'photos'      => array_values(array_filter((array) ($stored['photos'] ?? []), fn ($p) => is_array($p) && !empty($p['id']) && !empty($p['path']))),
        ];
    }

    private static function store(Tenant $tenant, array $changes): void
    {
        $settings = $tenant->settings ?? new TenantSetting(['tenant_id' => $tenant->id]);
        $settings->setAttribute('marketplace', array_merge($settings->marketplace ?? [], $changes));
        $settings->save();
        $tenant->setRelation('settings', $settings);
    }

    public static function limits(Tenant $tenant): array
    {
        $limits = $tenant->planLimits();

        return [
            'photos'   => max(0, (int) ($limits['marketplace_photos'] ?? 3)),
            'featured' => (bool) ($limits['marketplace_featured'] ?? false),
        ];
    }

    public static function businessType(Tenant $tenant): ?BusinessType
    {
        return $tenant->business_type_id ? BusinessType::find($tenant->business_type_id) : null;
    }

    public static function eligible(Tenant $tenant): bool
    {
        return $tenant->status === 'active' && self::settings($tenant)['published'] && PublicBooking::open($tenant);
    }

    public static function url(Tenant $tenant): string
    {
        return rtrim((string) config('app.frontend_url'), '/') . '/negocio/' . $tenant->slug;
    }

    public static function publicUrl(Tenant $tenant): ?string
    {
        $slug = MarketplaceReader::run(fn () => DB::table('marketplace_listings')->where('tenant_ref', $tenant->id)->where('status', 'published')->value('slug'));

        return $slug ? rtrim((string) config('app.frontend_url'), '/') . '/negocio/' . $slug : null;
    }

    public static function save(Tenant $tenant, array $values): void
    {
        self::store($tenant, [
            'description' => trim((string) ($values['description'] ?? '')) ?: null,
            'show_phone'  => (bool) ($values['show_phone'] ?? true),
        ]);
        self::queue($tenant->id);
    }

    public static function publish(Tenant $tenant, bool $published, ?string $userId): void
    {
        $changes = ['published' => $published];

        if ($published) {
            $changes['accepted_at'] = now()->toIso8601String();
            $changes['accepted_by'] = $userId;
            $changes['terms_version'] = self::TERMS_VERSION;
        }

        self::store($tenant, $changes);
        self::forget($tenant->id);
        self::project($tenant->id);
    }

    public static function addPhoto(Tenant $tenant, UploadedFile $file): array
    {
        $photos = self::settings($tenant)['photos'];
        $id = (string) Str::uuid();
        $path = PhotoFiles::store($file, 'photo', "branding/{$tenant->id}/marketplace/{$id}");
        $photos[] = ['id' => $id, 'path' => $path];
        self::store($tenant, ['photos' => $photos]);
        self::queue($tenant->id);

        return ['id' => $id, 'path' => $path];
    }

    public static function removePhoto(Tenant $tenant, string $id): bool
    {
        $photos = self::settings($tenant)['photos'];
        $found = collect($photos)->firstWhere('id', $id);

        if (!$found) {
            return false;
        }

        PhotoFiles::delete($found['path']);
        self::store($tenant, ['photos' => array_values(array_filter($photos, fn ($p) => $p['id'] !== $id))]);

        if (isset(Microsite::captions($tenant)[$id])) {
            Microsite::saveCaption($tenant, $id, null);
        }

        self::queue($tenant->id);

        return true;
    }

    public static function orderPhotos(Tenant $tenant, array $ids): void
    {
        $photos = collect(self::settings($tenant)['photos'])->keyBy('id');
        $ordered = collect($ids)->filter(fn ($id) => $photos->has($id))->map(fn ($id) => $photos[$id])->values();
        $rest = $photos->reject(fn ($p, $id) => in_array($id, $ids, true))->values();
        self::store($tenant, ['photos' => $ordered->concat($rest)->values()->all()]);
        self::queue($tenant->id);
    }

    public static function photoPath(Tenant $tenant, string $id): ?string
    {
        return collect(self::settings($tenant)['photos'])->firstWhere('id', $id)['path'] ?? null;
    }

    public static function shownPhotos(Tenant $tenant): array
    {
        return array_slice(self::settings($tenant)['photos'], 0, self::limits($tenant)['photos']);
    }

    public static function cleanPhotos(Tenant $tenant): void
    {
        $changed = false;
        $photos = array_map(function (array $photo) use ($tenant, &$changed) {
            if (str_ends_with($photo['path'], '.webp') && Files::disk()->exists(PhotoFiles::smallPath($photo['path']))) {
                return $photo;
            }

            $clean = PhotoFiles::rewrite($photo['path'], "branding/{$tenant->id}/marketplace/{$photo['id']}");
            $changed = $changed || $clean !== $photo['path'];

            return ['path' => $clean] + $photo;
        }, self::settings($tenant)['photos']);

        if ($changed) {
            self::store($tenant, ['photos' => $photos]);
        }
    }

    public static function checklist(Tenant $tenant): array
    {
        $settings = self::settings($tenant);
        $page = PublicBooking::page($tenant);
        $branches = Branch::where('tenant_id', $tenant->id)->where('status', 'active')->get(['id', 'district', 'latitude']);
        $services = Service::where('tenant_id', $tenant->id)->where('online_booking', true)->where('kind', Service::KIND_INDIVIDUAL)->get()->reject(Inactive::is(...))->count();

        return [
            ['key' => 'booking', 'done' => PublicBooking::open($tenant), 'required' => true, 'text' => 'Tu página de reservas está publicada y recibe reservas en línea'],
            ['key' => 'services', 'done' => $services > 0, 'required' => true, 'text' => 'Tienes al menos un servicio que se reserva en línea'],
            ['key' => 'district', 'done' => $branches->isNotEmpty() && $branches->every(fn ($b) => trim((string) $b->district) !== ''), 'required' => true, 'text' => 'Cada sede tiene su distrito'],
            ['key' => 'description', 'done' => ($settings['description'] ?? $page['description']) !== null, 'required' => false, 'text' => 'Escribe una descripción corta de tu negocio'],
            ['key' => 'cover', 'done' => $page['cover_url'] !== null, 'required' => false, 'text' => 'Sube una foto de portada en tu página de reservas'],
            ['key' => 'photos', 'done' => count($settings['photos']) >= min(3, self::limits($tenant)['photos']), 'required' => false, 'text' => 'Sube al menos 3 fotos de tu local o de tus trabajos'],
            ['key' => 'map', 'done' => $branches->isNotEmpty() && $branches->every(fn ($b) => $b->latitude !== null), 'required' => false, 'text' => 'Marca tu local en el mapa'],
        ];
    }

    public static function ready(Tenant $tenant): bool
    {
        return collect(self::checklist($tenant))->where('required', true)->every(fn ($item) => $item['done']);
    }

    public static function stats(Tenant $tenant, ?Carbon $month = null): array
    {
        $month = ($month ?? now($tenant->zone()))->copy()->startOfMonth();
        $rows = DB::table('appointments')->where('tenant_id', $tenant->id)->where('channel', 'marketplace')
            ->where('created_at', '>=', $month->copy()->utc()->toIso8601String())
            ->where('created_at', '<', $month->copy()->addMonth()->utc()->toIso8601String())
            ->selectRaw('count(*) AS total, count(*) FILTER (WHERE new_customer IS TRUE) AS fresh, count(*) FILTER (WHERE new_customer IS FALSE) AS known')
            ->first();

        return [
            'month' => $month->toDateString(),
            'total' => (int) ($rows->total ?? 0),
            'new'   => (int) ($rows->fresh ?? 0),
            'known' => (int) ($rows->known ?? 0),
        ];
    }

    private static array $tracked = [];

    private static bool $schema = false;

    public static function tracked(string $tenantId): bool
    {
        if (!self::$schema && !(self::$schema = Schema::hasColumn('tenant_settings', 'marketplace') && Schema::hasTable('marketplace_listings'))) {
            return false;
        }

        if (array_key_exists($tenantId, self::$tracked)) {
            return self::$tracked[$tenantId];
        }

        $published = DB::table('tenant_settings')->where('tenant_id', $tenantId)->whereRaw("(marketplace->>'published')::boolean IS TRUE")->exists();

        return self::$tracked[$tenantId] = $published || DB::table('marketplace_listings')->where('tenant_ref', $tenantId)->exists();
    }

    public static function forget(?string $tenantId = null): void
    {
        if ($tenantId === null) {
            self::$tracked = [];
        } else {
            unset(self::$tracked[$tenantId]);
        }
    }

    public static function touch(?string $tenantId): void
    {
        Microsite::forget($tenantId);

        if ($tenantId && self::tracked($tenantId)) {
            self::queue($tenantId);
        }
    }

    public static function queue(string $tenantId): void
    {
        Microsite::forget($tenantId);
        ProjectMarketplaceJob::dispatch($tenantId)->afterCommit();
    }

    public static function project(string $tenantId): void
    {
        Rls::asTenant($tenantId, function () use ($tenantId) {
            $tenant = Tenant::with(['settings', 'activeSubscription.plan'])->find($tenantId);

            if (!$tenant) {
                DB::table('marketplace_listings')->where('tenant_ref', $tenantId)->delete();

                return;
            }

            $current = DB::table('marketplace_listings')->where('tenant_ref', $tenantId)->first();

            if (!self::eligible($tenant)) {
                if ($current && $current->status !== 'suspended') {
                    DB::table('marketplace_listings')->where('id', $current->id)->delete();
                }

                return;
            }

            DB::transaction(fn () => self::write($tenant, $current));
        });
    }

    private static function write(Tenant $tenant, ?object $current): void
    {
        self::cleanPhotos($tenant);
        PublicBooking::cleanCover($tenant);
        $settings = self::settings($tenant);
        $page = PublicBooking::page($tenant);
        $limits = self::limits($tenant);
        $now = now();

        $branches = Branch::where('tenant_id', $tenant->id)->where('status', 'active')->orderByDesc('is_main')->orderBy('name')->get();
        $services = Service::where('tenant_id', $tenant->id)->where('online_booking', true)->where('kind', Service::KIND_INDIVIDUAL)
            ->orderBy('name')->get()->reject(Inactive::is(...))->values();
        $categories = ServiceCategory::whereIn('id', $services->pluck('category_id')->filter()->unique()->values())->pluck('name', 'id');
        $category = fn (Service $s) => $s->category_id ? ($categories[$s->category_id] ?? null) : null;
        $worksAt = PublicBooking::scheduledProfessionals($tenant);
        $professionals = Professional::where('tenant_id', $tenant->id)->whereIn('id', $worksAt->keys())->where('online_booking', true)
            ->with('status')->orderBy('display_name')->get()->reject(Inactive::is(...))->values();

        $prices = $services->mapWithKeys(fn (Service $s) => [$s->id => collect([(float) $s->price, ...array_map('floatval', array_values($s->branchPrices()))])->filter(fn ($p) => $p > 0)->min()]);
        $type = self::businessType($tenant);
        $group = $type?->group;
        $main = $branches->first();
        $phone = $settings['show_phone'] && $main instanceof Branch ? (trim((string) $main->phone) ?: null) : null;
        [$ratingAverage, $ratingCount] = self::rating($tenant);

        if ($current && $current->slug !== $tenant->slug) {
            DB::table('marketplace_redirects')->upsert([['old_slug' => $current->slug, 'tenant_ref' => $tenant->id, 'created_at' => $now]], ['old_slug'], ['tenant_ref', 'created_at']);
        }
        DB::table('marketplace_redirects')->where('old_slug', $tenant->slug)->delete();

        $listing = [
            'tenant_ref'          => $tenant->id,
            'slug'                => $tenant->slug,
            'name'                => mb_substr($page['title'], 0, 160),
            'business_type'       => $type?->name,
            'business_type_slug'  => $type?->slug,
            'business_group'      => $group,
            'business_group_slug' => $group ? Str::slug($group) : null,
            'description'         => $settings['description'] ?? $page['description'],
            'phone'               => $phone,
            'socials'             => json_encode(array_filter($page['socials'])),
            'professionals'       => json_encode($professionals->map(fn (Professional $p) => [
                'name'  => $p->display_name,
                'bio'   => $p->bio ? mb_substr(trim((string) $p->bio), 0, 200) : null,
                'photo' => ProfessionalPhotoController::path($p) ? self::photoId($tenant->id, 'professional', $p->id) : null,
            ])->values()->all()),
            'price_from'          => $prices->filter()->min(),
            'currency'            => Currency::of($tenant),
            'rating_avg'          => $ratingAverage,
            'rating_count'        => $ratingCount,
            'featured'            => $limits['featured'],
            'photos_limit'        => $limits['photos'],
            'search_text'         => self::searchable([$page['title'], $type?->name, $group, ...$services->map(fn (Service $s) => $s->name . ' ' . $category($s))->all(), ...$branches->pluck('district')->all()]),
            'refreshed_at'        => $now,
            'updated_at'          => $now,
        ];

        if ($current) {
            DB::table('marketplace_listings')->where('id', $current->id)->update($listing);
            $listingId = $current->id;
        } else {
            $listingId = (string) Str::uuid();
            DB::table('marketplace_listings')->insert($listing + ['id' => $listingId, 'status' => 'published', 'published_at' => $now, 'created_at' => $now]);
        }

        DB::table('marketplace_locations')->where('listing_id', $listingId)->delete();
        $rows = [];

        foreach ($branches->values() as $i => $b) {
            $rows[] = [
                'id'            => self::photoId($tenant->id, 'branch', $b->id),
                'listing_id'    => $listingId,
                'branch_ref'    => $b->id,
                'name'          => $b->name,
                'address'       => trim((string) $b->address) ?: null,
                'district'      => trim((string) $b->district) ?: null,
                'district_slug' => trim((string) $b->district) !== '' ? Str::slug($b->district) : null,
                'department'    => trim((string) $b->department) ?: null,
                'phone'         => $settings['show_phone'] ? (trim((string) $b->phone) ?: null) : null,
                'latitude'      => $b->latitude,
                'longitude'     => $b->longitude,
                'hours'         => json_encode((object) BranchHours::of($b->id)),
                'sort'          => $i,
            ];
        }
        DB::table('marketplace_locations')->insert($rows);

        DB::table('marketplace_services')->where('listing_id', $listingId)->delete();
        $rows = [];

        foreach ($services as $i => $s) {
            $rows[] = [
                'id'               => self::photoId($tenant->id, 'service', $s->id),
                'listing_id'       => $listingId,
                'service_ref'      => $s->id,
                'name'             => mb_substr($s->name, 0, 200),
                'category'         => $category($s),
                'description'      => $s->description ? mb_substr(trim((string) $s->description), 0, 300) : null,
                'price_from'       => $prices[$s->id] ?? null,
                'duration_minutes' => (int) $s->duration_minutes,
                'search_text'      => self::searchable([$s->name, $category($s)]),
                'sort'             => $i,
            ];
        }
        DB::table('marketplace_services')->insert($rows);

        $photos = [];

        if ($cover = PublicBooking::coverPath($tenant->id)) {
            $photos[] = ['kind' => 'cover', 'ref' => null, 'path' => $cover];
        }

        foreach (array_slice($settings['photos'], 0, $limits['photos']) as $photo) {
            $photos[] = ['kind' => 'gallery', 'ref' => $photo['id'], 'path' => $photo['path']];
        }

        foreach ($professionals as $professional) {
            if ($path = ProfessionalPhotoController::path($professional)) {
                $photos[] = ['kind' => 'professional', 'ref' => $professional->id, 'path' => $path];
            }
        }

        DB::table('marketplace_photos')->where('listing_id', $listingId)->delete();
        DB::table('marketplace_photos')->insert(array_map(fn (array $p, int $i) => $p + [
            'id'         => self::photoId($tenant->id, $p['kind'], $p['ref'] ?? $p['path']),
            'listing_id' => $listingId,
            'sort'       => $i,
        ], $photos, array_keys($photos)));

        self::writeReviews($tenant, $listingId);
    }

    private static function rating(Tenant $tenant): array
    {
        if (Microsite::live($tenant)) {
            $summary = PublicReviews::summary($tenant);

            return [$summary['average'], $summary['comments']];
        }

        $row = DB::table('surveys')->where('tenant_id', $tenant->id)->where('status', 'answered')->whereNotNull('score')->whereNull('platform_hidden_at')
            ->selectRaw('count(*) AS total, avg(score) AS average')->first();

        return [(int) $row->total > 0 ? round((float) $row->average / 2, 2) : null, (int) $row->total];
    }

    private static function writeReviews(Tenant $tenant, string $listingId): void
    {
        $health = Microsite::live($tenant) && HealthData::sensitive($tenant);
        $rows = PublicReviews::visible($tenant, true)
            ->orderByDesc('s.answered_at')->limit(200)
            ->get(['s.id', 's.score', 's.comment', 's.reply', 's.replied_at', 's.answered_at', 's.photo_path', 's.platform_hidden_at', 's.platform_hidden_reason', 's.platform_photo_hidden_at', 's.platform_photo_hidden_reason', 'c.first_name', 'c.last_name', 'v.name as service']);
        DB::table('marketplace_reviews')->where('listing_id', $listingId)->whereNotIn('survey_ref', $rows->pluck('id'))->delete();

        if ($rows->isEmpty()) {
            return;
        }

        DB::table('marketplace_reviews')->upsert($rows->map(fn ($r) => [
            'id'            => self::photoId($tenant->id, 'review', $r->id),
            'listing_id'    => $listingId,
            'survey_ref'    => $r->id,
            'author'        => mb_substr(Surveys::shortName($r->first_name, $r->last_name), 0, 60),
            'stars'         => max(1, min(5, (int) round((int) $r->score / 2))),
            'comment'       => mb_substr((string) $r->comment, 0, 1000),
            'service'       => $health ? null : $r->service,
            'reviewed_at'   => $r->answered_at,
            'reply'         => $r->reply ? mb_substr((string) $r->reply, 0, 600) : null,
            'replied_at'    => $r->reply ? $r->replied_at : null,
            'hidden_at'     => $r->platform_hidden_at,
            'hidden_reason' => $r->platform_hidden_reason,
            'photo_hidden_at'     => $r->platform_photo_hidden_at,
            'photo_hidden_reason' => $r->platform_photo_hidden_reason,
        ])->all(), ['survey_ref'], ['listing_id', 'author', 'stars', 'comment', 'service', 'reviewed_at', 'reply', 'replied_at', 'hidden_at', 'hidden_reason', 'photo_hidden_at', 'photo_hidden_reason']);

        $photos = $rows->filter(fn ($r) => $r->photo_path && !$r->platform_hidden_at && !$r->platform_photo_hidden_at)->values();

        if ($photos->isNotEmpty()) {
            DB::table('marketplace_photos')->insert($photos->map(fn ($r, int $i) => [
                'id'         => self::photoId($tenant->id, 'review-photo', $r->id),
                'listing_id' => $listingId,
                'kind'       => 'review',
                'ref'        => $r->id,
                'path'       => $r->photo_path,
                'sort'       => 1000 + $i,
            ])->all());
        }
    }

    public static function photoId(string $tenantId, string $kind, ?string $ref): string
    {
        $hash = md5("marketplace:{$tenantId}:{$kind}:{$ref}");

        return substr($hash, 0, 8) . '-' . substr($hash, 8, 4) . '-4' . substr($hash, 13, 3) . '-a' . substr($hash, 17, 3) . '-' . substr($hash, 20, 12);
    }

    public static function searchable(array $parts): string
    {
        return trim(preg_replace('/\s+/', ' ', mb_strtolower(Str::ascii(implode(' ', array_filter(array_map(fn ($p) => trim((string) $p), $parts)))))));
    }
}
