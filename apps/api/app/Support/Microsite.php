<?php

namespace App\Support;

use App\Http\Controllers\Api\ProfessionalPhotoController;
use App\Models\PlatformSetting;
use App\Models\Professional;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\TenantSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class Microsite
{
    public const SWITCH = 'growth.microsite';

    public const MODES = ['off', 'some', 'all'];

    public const SECTIONS = ['about', 'team', 'photos', 'works', 'reviews', 'packages', 'faq'];

    public const OFF_AT_START = ['packages'];

    public const MAX_FAQ = 10;

    public const CACHE_SECONDS = 120;

    private const SITEMAP_KEY = 'business-sitemap';

    public static function rollout(): array
    {
        $stored = PlatformSetting::value(self::SWITCH);
        $stored = is_array($stored) ? $stored : [];
        $mode = in_array($stored['mode'] ?? null, self::MODES, true) ? $stored['mode'] : 'off';

        return ['mode' => $mode, 'tenants' => array_values(array_filter((array) ($stored['tenants'] ?? []), 'is_string'))];
    }

    public static function saveRollout(string $mode, array $tenants): array
    {
        $before = self::rollout()['tenants'];
        PlatformSetting::put([self::SWITCH => ['mode' => $mode, 'tenants' => array_values(array_unique($tenants))]]);
        self::forgetSitemap();

        foreach (array_unique([...$before, ...$tenants]) as $tenant) {
            self::forget($tenant);
        }

        return self::rollout();
    }

    public static function active(Tenant $tenant): bool
    {
        if (DemoBusinesses::is($tenant)) {
            return true;
        }

        ['mode' => $mode, 'tenants' => $tenants] = self::rollout();

        return $mode === 'all' || ($mode === 'some' && in_array($tenant->id, $tenants, true));
    }

    public static function published(Tenant $tenant): bool
    {
        return ($tenant->status === 'active' || DemoBusinesses::is($tenant)) && PublicBooking::page($tenant)['published'];
    }

    public static function live(Tenant $tenant): bool
    {
        return self::active($tenant) && self::published($tenant);
    }

    public static function fileUrl(Tenant $tenant, string $path): string
    {
        return rtrim((string) config('app.url'), '/') . "/api/public/booking/{$tenant->slug}/{$path}";
    }

    public static function page(Tenant $tenant): array
    {
        $settings = $tenant->settings;

        return $settings instanceof TenantSetting ? ($settings->booking_page ?? []) : [];
    }

    public static function config(Tenant $tenant): array
    {
        $stored = (array) (self::page($tenant)['site'] ?? []);
        $offer = (array) ($stored['offer'] ?? []);

        return [
            'about'    => self::text($stored['about'] ?? null),
            'offer'    => [
                'on'         => (bool) ($offer['on'] ?? false),
                'title'      => self::text($offer['title'] ?? null),
                'text'       => self::text($offer['text'] ?? null),
                'until'      => self::text($offer['until'] ?? null),
                'service_id' => self::text($offer['service_id'] ?? null),
            ],
            'sections' => self::sections((array) ($stored['sections'] ?? [])),
            'faq'      => self::faq((array) ($stored['faq'] ?? [])),
        ];
    }

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    private static function sections(array $stored): array
    {
        $known = collect($stored)->filter(fn ($row) => is_array($row) && in_array($row['key'] ?? null, self::SECTIONS, true))
            ->unique('key')->map(fn ($row) => ['key' => $row['key'], 'on' => (bool) ($row['on'] ?? true)]);

        return $known->concat(collect(self::SECTIONS)->diff($known->pluck('key'))->map(fn ($key) => ['key' => $key, 'on' => !in_array($key, self::OFF_AT_START, true)]))->values()->all();
    }

    private static function faq(array $rows): array
    {
        return collect($rows)->map(fn ($row) => ['q' => self::text($row['q'] ?? null), 'a' => self::text($row['a'] ?? null)])
            ->filter(fn ($row) => $row['q'] !== null && $row['a'] !== null)->take(self::MAX_FAQ)->values()->all();
    }

    public static function save(Tenant $tenant, array $values): array
    {
        $changes = [];

        if (array_key_exists('about', $values)) {
            $changes['about'] = self::text($values['about']);
        }

        if (array_key_exists('offer', $values)) {
            $offer = (array) $values['offer'];
            $changes['offer'] = [
                'on'         => (bool) ($offer['on'] ?? false),
                'title'      => self::text($offer['title'] ?? null),
                'text'       => self::text($offer['text'] ?? null),
                'until'      => self::text($offer['until'] ?? null),
                'service_id' => self::text($offer['service_id'] ?? null),
            ];
        }

        if (array_key_exists('sections', $values)) {
            $changes['sections'] = self::sections((array) $values['sections']);
        }

        if (array_key_exists('faq', $values)) {
            $changes['faq'] = self::faq((array) $values['faq']);
        }

        self::write($tenant, fn (array $site) => array_merge($site, $changes));

        return self::config($tenant);
    }

    public static function write(Tenant $tenant, callable $change): void
    {
        self::writePage($tenant, function (array $page) use ($change) {
            $page['site'] = $change((array) ($page['site'] ?? []));

            return $page;
        });
    }

    public static function writePage(Tenant $tenant, callable $change): void
    {
        DB::transaction(function () use ($tenant, $change) {
            $settings = TenantSetting::where('tenant_id', $tenant->id)->lockForUpdate()->first() ?? new TenantSetting(['tenant_id' => $tenant->id]);
            $settings->setAttribute('booking_page', $change($settings->booking_page ?? []));
            $settings->save();
            $tenant->setRelation('settings', $settings);
        });
        self::forget($tenant->id);
    }

    public static function captions(Tenant $tenant): array
    {
        return collect((array) (self::page($tenant)['site']['photos'] ?? []))
            ->map(fn ($row) => is_array($row) ? self::text($row['caption'] ?? null) : null)->filter()->all();
    }

    public static function saveCaption(Tenant $tenant, string $photo, ?string $caption): ?string
    {
        $caption = self::text($caption);
        $valid = collect(Marketplace::settings($tenant)['photos'])->pluck('id')->flip();

        self::write($tenant, function (array $site) use ($photo, $caption, $valid) {
            $photos = array_intersect_key((array) ($site['photos'] ?? []), $valid->all());

            if ($caption === null) {
                unset($photos[$photo]);
            } else {
                $photos[$photo] = ['caption' => $caption];
            }

            $site['photos'] = $photos;

            return $site;
        });

        return $caption;
    }

    public static function photos(Tenant $tenant): array
    {
        $captions = self::captions($tenant);

        return collect(Marketplace::shownPhotos($tenant))->map(fn ($photo) => [
            'id'      => $photo['id'],
            'url'     => self::fileUrl($tenant, "photos/{$photo['id']}?size=1600"),
            'small'   => self::fileUrl($tenant, "photos/{$photo['id']}?size=640"),
            'caption' => $captions[$photo['id']] ?? null,
        ])->values()->all();
    }

    private static function teamMembers(Tenant $tenant): Collection
    {
        return Professional::where('tenant_id', $tenant->id)->whereIn('id', PublicBooking::scheduledProfessionals($tenant)->keys())
            ->where('online_booking', true)->with(['status', 'specialties'])->orderBy('display_name')->get()->reject(Inactive::is(...))->values();
    }

    public static function team(Tenant $tenant): array
    {
        return self::teamMembers($tenant)->map(fn (Professional $p) => [
            'id'    => $p->id,
            'name'  => $p->display_name,
            'role'  => $p->specialties->pluck('name')->take(2)->implode(', ') ?: null,
            'bio'   => $p->bio ? mb_substr(trim((string) $p->bio), 0, 200) : null,
            'photo' => ProfessionalPhotoController::path($p) ? self::fileUrl($tenant, "team/{$p->id}/photo") : null,
        ])->all();
    }

    public static function teamPhoto(Tenant $tenant, string $id): ?string
    {
        $member = self::teamMembers($tenant)->firstWhere('id', $id);

        return $member instanceof Professional ? ProfessionalPhotoController::path($member) : null;
    }

    public static function offer(Tenant $tenant, array $offer): ?array
    {
        if (!$offer['on'] || $offer['title'] === null) {
            return null;
        }

        if ($offer['until'] !== null && $offer['until'] < now($tenant->zone())->toDateString()) {
            return null;
        }

        $service = $offer['service_id'] ? Service::where('tenant_id', $tenant->id)->where('id', $offer['service_id'])->where('online_booking', true)->first() : null;

        return [
            'title'      => $offer['title'],
            'text'       => $offer['text'],
            'until'      => $offer['until'],
            'service_id' => $service && !Inactive::is($service) ? $service->id : null,
        ];
    }

    private static function cacheKey(string $tenantId): string
    {
        return TenantKeys::for($tenantId, 'microsite');
    }

    public static function forget(?string $tenantId): void
    {
        if ($tenantId) {
            Cache::forget(self::cacheKey($tenantId));
        }
    }

    public static function cachedPayload(Tenant $tenant): array
    {
        return Cache::remember(self::cacheKey($tenant->id), self::CACHE_SECONDS, fn () => self::publicPayload($tenant));
    }

    public static function previewToken(string $tenantId, ?string $day = null): string
    {
        return hash_hmac('sha256', "site-preview|{$tenantId}|" . ($day ?? now()->toDateString()), (string) config('app.key'));
    }

    public static function previewing(string $tenantId, mixed $token): bool
    {
        return is_string($token) && $token !== ''
            && (hash_equals(self::previewToken($tenantId), $token) || hash_equals(self::previewToken($tenantId, now()->subDay()->toDateString()), $token));
    }

    public static function previewPayload(Tenant $tenant): array
    {
        $content = self::content($tenant, collect(self::SECTIONS), self::config($tenant));
        $token = self::previewToken($tenant->id);
        $base = rtrim((string) config('app.url'), '/') . '/api/public/';
        array_walk_recursive($content, function (&$value) use ($base, $token) {
            if (is_string($value) && str_starts_with($value, $base)) {
                $value .= (str_contains($value, '?') ? '&' : '?') . 'preview=' . $token;
            }
        });

        return $content;
    }

    private static function content(Tenant $tenant, Collection $on, array $config): array
    {
        $has = fn (string $key) => $on->contains($key);
        $reviews = $has('reviews') ? PublicReviews::summary($tenant) : null;

        return [
            'about'    => $has('about') ? $config['about'] : null,
            'team'     => $has('team') ? self::team($tenant) : [],
            'photos'   => $has('photos') ? self::photos($tenant) : [],
            'works'    => $has('works') ? WorkPhotos::publicList($tenant) : [],
            'reviews'  => $reviews && $reviews['comments'] > 0 ? $reviews + PublicReviews::page($tenant) : null,
            'packages' => $has('packages') ? OnlinePackages::forSite($tenant) : [],
            'faq'      => $has('faq') ? $config['faq'] : [],
        ];
    }

    public static function publicPayload(Tenant $tenant): array
    {
        $config = self::config($tenant);
        $on = collect($config['sections'])->where('on', true)->pluck('key');
        $content = self::content($tenant, $on, $config);

        return [
            'active'         => true,
            'sections'       => $on->filter(fn ($key) => !empty($content[$key]))->values()->all(),
            'offer'          => self::offer($tenant, $config['offer']),
            'gift_cards'     => (bool) OnlineGiftCards::offer($tenant),
            'schema_type'    => Marketplace::businessType($tenant)?->slug,
            'can_ask_review' => $on->contains('reviews'),
            'canonical_url'  => TenantSites::canonical($tenant),
            'app'            => BusinessApp::offered($tenant) ? BusinessApp::identity($tenant) : null,
        ] + $content;
    }

    public static function checklist(Tenant $tenant): array
    {
        $config = self::config($tenant);
        $links = [
            'booking' => '/settings#pagina', 'services' => '/services', 'district' => '/branches', 'description' => '/settings#pagina',
            'cover' => null, 'photos' => null, 'map' => '/marketplace',
        ];

        return collect(Marketplace::checklist($tenant))->reject(fn ($item) => $item['key'] === 'map')
            ->map(fn ($item) => ['key' => $item['key'], 'done' => (bool) $item['done'], 'text' => $item['key'] === 'cover' ? 'Sube una foto de portada' : $item['text'], 'href' => $links[$item['key']] ?? null])
            ->push(['key' => 'about', 'done' => $config['about'] !== null, 'text' => 'Cuenta quiénes son', 'href' => null])
            ->push(['key' => 'faq', 'done' => $config['faq'] !== [], 'text' => 'Responde al menos una pregunta frecuente', 'href' => null])
            ->values()->all();
    }

    public static function progress(array $checklist): int
    {
        return (int) round(collect($checklist)->where('done', true)->count() * 100 / max(1, count($checklist)));
    }

    public static function sitemap(): array
    {
        return Cache::remember(self::SITEMAP_KEY, 600, fn () => Rls::bypass(function () {
            $rows = [];
            $own = [];

            Tenant::with(['settings', 'activeSubscription.plan'])->where('status', 'active')->whereNotNull('slug')->orderBy('slug')->chunk(200, function ($tenants) use (&$rows, &$own) {
                foreach ($tenants as $tenant) {
                    if (self::live($tenant)) {
                        $own[] = $tenant->slug;
                    }

                    if (self::indexed($tenant)) {
                        $rows[] = ['slug' => $tenant->slug, 'updated_at' => Carbon::parse($tenant->settings->updated_at ?? $tenant->updated_at)->toIso8601String()];
                    }
                }
            });

            return ['businesses' => $rows, 'own_pages' => $own];
        }));
    }

    public static function indexed(Tenant $tenant): bool
    {
        return $tenant->status === 'active'
            && PublicBooking::open($tenant)
            && TenantSites::primaryDomain($tenant) === null
            && (self::live($tenant) || !Marketplace::eligible($tenant));
    }

    public static function forgetSitemap(): void
    {
        Cache::forget(self::SITEMAP_KEY);
    }
}
