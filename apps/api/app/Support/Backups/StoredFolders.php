<?php

namespace App\Support\Backups;

use App\Support\Files;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StoredFolders
{
    public const MIRROR = 'mirror';

    public const LINKED = 'linked';

    public const HISTORY = 'history';

    public const SHARED = 'shared';

    public const LEGACY = 'care-records';

    public const REVIEWS = 'care-records/resenas';

    public const WORKS = 'care-records/trabajos';

    public const BLOG_IMAGES = 'blog-images';

    public const TENANT = [
        'care-records'     => self::MIRROR,
        'branding'         => self::MIRROR,
        'blog-posts'       => self::MIRROR,
        'records'          => self::LINKED,
        'payment-vouchers' => self::LINKED,
        'whatsapp'         => self::HISTORY,
        'plan-vouchers'    => self::HISTORY,
        'support'          => self::HISTORY,
        self::BLOG_IMAGES  => self::SHARED,
    ];

    public const PLATFORM = [
        'platform'        => self::MIRROR,
        'web-posts'       => self::SHARED,
        'web-rubros'      => self::SHARED,
        'site-images'     => self::SHARED,
        self::BLOG_IMAGES => self::SHARED,
    ];

    public const DISCARDED = [
        'exports' => 'Descargas temporales: se vuelven a pedir y se borran solas al vencer.',
        'backups' => 'Los propios respaldos.',
    ];

    public const LABELS = [
        'branding'         => 'Logo y fotos',
        'blog-posts'       => 'Portadas del blog',
        'records'          => 'Firmas de los clientes',
        'payment-vouchers' => 'Comprobantes de pago de clientes',
        'whatsapp'         => 'WhatsApp',
        'plan-vouchers'    => 'Comprobantes de pago del plan',
        'support'          => 'Soporte',
        self::BLOG_IMAGES  => 'Imágenes del blog',
        'platform'         => 'Logo de la plataforma',
        'web-posts'        => 'Portadas del blog',
        'web-rubros'       => 'Imágenes de rubros',
        'site-images'      => 'Fotos del sitio',
    ];

    private const PROFESSIONAL_FOLDERS = ['professional-photos', 'signatures'];

    private const IGNORED_TABLES = ['backups', 'data_exports', 'idempotency_keys'];

    public static function of(?string $tenantId): array
    {
        return $tenantId ? self::TENANT : self::PLATFORM;
    }

    public static function known(): array
    {
        return array_keys(self::TENANT + self::PLATFORM + self::DISCARDED);
    }

    public static function root(string $folder, ?string $tenantId): string
    {
        return $tenantId && $folder !== self::BLOG_IMAGES ? "{$folder}/{$tenantId}" : $folder;
    }

    public static function path(string $key, ?string $tenantId): string
    {
        [$folder, $relative] = explode('/', $key, 2);

        return self::root($folder, $tenantId) . "/{$relative}";
    }

    public static function rule(string $key, ?string $tenantId): ?string
    {
        if ($tenantId && (str_starts_with($key, self::REVIEWS . '/') || str_starts_with($key, self::WORKS . '/'))) {
            return self::LINKED;
        }

        return self::of($tenantId)[Str::before($key, '/')] ?? null;
    }

    public static function inZip(string $key): string
    {
        [$folder, $relative] = explode('/', $key, 2);

        return $folder === self::LEGACY ? $relative : (self::LABELS[$folder] ?? $folder) . "/{$relative}";
    }

    public static function files(?string $tenantId): array
    {
        $disk = Files::disk();
        $list = [];

        foreach (array_keys(self::of($tenantId)) as $folder) {
            if ($folder === self::BLOG_IMAGES) {
                foreach (self::blogImages($tenantId) as $name) {
                    if ($disk->exists("{$folder}/{$name}")) {
                        $list["{$folder}/{$name}"] = "{$folder}/{$name}";
                    }
                }

                continue;
            }

            $root = self::root($folder, $tenantId);

            foreach ($disk->allFiles($root) as $file) {
                $list[$folder . substr($file, strlen($root))] = $file;
            }
        }

        return $list;
    }

    private static function blogImages(?string $tenantId): array
    {
        $bodies = $tenantId
            ? DB::table('blog_posts')->where('tenant_id', $tenantId)
            : DB::table('web_posts');
        $names = [];

        foreach ($bodies->where('body', 'like', '%' . self::BLOG_IMAGES . '/%')->select('body')->cursor() as $row) {
            preg_match_all('#/api/blog-images/([a-f0-9-]{36}\.(?:jpg|png|webp))#i', (string) $row->body, $found);
            $names += array_flip($found[1]);
        }

        if ($tenantId) {
            $names += array_flip(DB::table('marketing_campaigns')->where('tenant_id', $tenantId)->whereNotNull('image_path')->pluck('image_path')->map(fn ($path) => basename($path))->all());
        }

        return array_keys($names);
    }

    public static function referenced(string $tenantId): array
    {
        $columns = DB::select(<<<'SQL'
            select c.table_name, c.column_name
            from information_schema.columns c
            join information_schema.tables t on t.table_schema = c.table_schema and t.table_name = c.table_name
            where c.table_schema = 'public' and t.table_type = 'BASE TABLE'
              and c.data_type in ('text', 'character varying')
              and (c.column_name = 'path' or c.column_name like '%\_path')
              and exists (
                  select 1 from information_schema.columns o
                  where o.table_schema = c.table_schema and o.table_name = c.table_name and o.column_name = 'tenant_id'
              )
        SQL);
        $paths = [];

        foreach ($columns as $column) {
            if (in_array($column->table_name, self::IGNORED_TABLES, true)) {
                continue;
            }

            foreach (DB::table($column->table_name)->where('tenant_id', $tenantId)->whereNotNull($column->column_name)->distinct()->pluck($column->column_name) as $path) {
                $paths[$path] = true;
            }
        }

        return $paths;
    }

    public static function newerProfessionals(string $tenantId, \DateTimeInterface $since): array
    {
        $ids = DB::table('professionals')->where('tenant_id', $tenantId)->where('created_at', '>', $since->format('Y-m-d H:i:sP'))->pluck('id');
        $prefixes = [];

        foreach ($ids as $id) {
            foreach (self::PROFESSIONAL_FOLDERS as $folder) {
                $prefixes["branding/{$tenantId}/{$folder}/{$id}"] = true;
            }
        }

        return $prefixes;
    }
}
