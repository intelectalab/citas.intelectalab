<?php

namespace App\Support;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class WorkPhotos
{
    public const MAX = 2000;

    public const PER_PAGE = 24;

    public const PUBLIC_LIMIT = 24;

    public const LINK_MINUTES = 120;

    public const SIDES = ['before', 'after'];

    public const NEEDS_CONSENT = 'Para publicarla, primero confirma que la persona dio su permiso.';

    public const NEEDS_CUSTOMER = 'En tu rubro la foto puede mostrar datos de salud: elige a la persona que dio el permiso antes de publicarla.';

    public static function folder(string $tenantId): string
    {
        return "care-records/{$tenantId}/trabajos";
    }

    public static function query(Tenant $tenant, User $user): Builder
    {
        $own = Access::ownProfessionalId($user);
        $limit = Access::branchLimit($user);

        return DB::table('work_photos as w')->where('w.tenant_id', $tenant->id)
            ->when($own !== null, fn ($q) => Str::isUuid($own) ? $q->where('w.professional_id', $own) : $q->whereRaw('false'))
            ->when($own === null && $limit, fn ($q) => $q->whereIn('w.professional_id', Access::professionalsAt((string) $limit)));
    }

    public static function store(Tenant $tenant, UploadedFile $file, string $field): string
    {
        return PhotoFiles::store($file, $field, self::folder($tenant->id) . '/' . Str::uuid());
    }

    public static function present(object $row): array
    {
        $link = fn (?string $path, string $side) => $path
            ? url(URL::temporarySignedRoute('work-photos.file', now()->addMinutes(self::LINK_MINUTES), ['photo' => $row->id, 'side' => $side], false))
            : null;

        return [
            'id'           => $row->id,
            'professional' => ['id' => $row->professional_id, 'name' => $row->professional_name],
            'service'      => $row->service_id ? ['id' => $row->service_id, 'name' => $row->service_name] : null,
            'customer'     => $row->customer_id ? ['id' => $row->customer_id, 'name' => trim("{$row->customer_first} {$row->customer_last}") ?: 'Cliente'] : null,
            'caption'      => $row->caption,
            'consent'      => (bool) $row->consent,
            'consent_at'   => $row->consent_at ? Carbon::parse($row->consent_at)->toIso8601String() : null,
            'consent_by'   => trim((string) $row->consent_name) ?: null,
            'published'    => (bool) $row->published,
            'after'        => $link($row->after_path, 'after'),
            'before'       => $link($row->before_path, 'before'),
            'created_at'   => Carbon::parse($row->created_at)->toIso8601String(),
        ];
    }

    public static function detailed(Builder $query): Builder
    {
        return $query->join('professionals as p', 'p.id', '=', 'w.professional_id')
            ->leftJoin('services as v', 'v.id', '=', 'w.service_id')
            ->leftJoin('customers as c', 'c.id', '=', 'w.customer_id')
            ->leftJoin('users as u', 'u.id', '=', 'w.consent_by')
            ->select('w.*', 'p.display_name as professional_name', 'v.name as service_name', 'c.first_name as customer_first', 'c.last_name as customer_last',
                DB::raw("trim(coalesce(u.first_name, '') || ' ' || coalesce(u.last_name, '')) as consent_name"));
    }

    private static function shown(string $tenantId): Builder
    {
        return DB::table('work_photos as w')->join('professionals as p', 'p.id', '=', 'w.professional_id')
            ->where('w.tenant_id', $tenantId)->where('w.published', true)->where('w.consent', true);
    }

    public static function publicList(Tenant $tenant): array
    {
        $health = HealthData::sensitive($tenant);
        $base = rtrim((string) config('app.url'), '/') . '/api/public/work-photos/';

        return self::shown($tenant->id)->leftJoin('services as v', 'v.id', '=', 'w.service_id')
            ->when($health, fn ($q) => $q->whereNotNull('w.customer_id'))
            ->orderByDesc('w.created_at')->orderByDesc('w.id')->limit(self::PUBLIC_LIMIT)
            ->get(['w.id', 'w.before_path', 'w.caption', 'p.display_name', 'v.name as service'])
            ->map(fn ($row) => [
                'id'           => $row->id,
                'after'        => "{$base}{$row->id}/after",
                'before'       => $row->before_path ? "{$base}{$row->id}/before" : null,
                'caption'      => $health ? null : $row->caption,
                'service'      => $health ? null : $row->service,
                'professional' => $row->display_name,
            ])->all();
    }

    public static function publicPath(string $id, string $side, ?string $preview = null): ?string
    {
        return Rls::bypass(function () use ($id, $side, $preview) {
            $tenantId = DB::table('work_photos')->where('id', $id)->value('tenant_id');
            $tenant = $tenantId ? Tenant::with(['settings', 'activeSubscription.plan'])->find($tenantId) : null;

            if (!$tenant instanceof Tenant || (!Microsite::live($tenant) && !Microsite::previewing($tenant->id, $preview))) {
                return null;
            }

            return self::shown($tenant->id)->where('w.id', $id)
                ->when(HealthData::sensitive($tenant), fn ($q) => $q->whereNotNull('w.customer_id'))
                ->value("w.{$side}_path");
        });
    }

    public static function erase(iterable $rows): void
    {
        foreach ($rows as $row) {
            DB::table('work_photos')->where('id', $row->id)->delete();
            PhotoFiles::delete($row->before_path, $row->after_path);
            Microsite::forget($row->tenant_id);
        }
    }

    public static function forgetCustomer(string $customerId): void
    {
        self::erase(DB::table('work_photos')->where('customer_id', $customerId)->get(['id', 'tenant_id', 'before_path', 'after_path']));
    }
}
