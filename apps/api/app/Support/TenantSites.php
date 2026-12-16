<?php

namespace App\Support;

use App\Models\Tenant;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TenantSites
{
    public const MODULE = 'custom_domain';

    public const MAX_DOMAINS = 3;

    public const TXT_PREFIX = '_reservas-verificacion';

    public const RESERVED = [
        'www', 'api', 'app', 'admin', 'administrador', 'staging', 'cms', 'mail', 'correo', 'smtp', 'imap', 'pop', 'ftp', 'webmail',
        'cpanel', 'ns1', 'ns2', 'dns', 'static', 'cdn', 'assets', 'img', 'media', 'files', 'docs', 'blog', 'ayuda', 'soporte',
        'help', 'support', 'status', 'estado', 'portal', 'login', 'auth', 'cuenta', 'panel', 'dashboard', 'consola', 'plataforma',
        'dev', 'test', 'demo', 'beta', 'preview', 'qa', 'sandbox', 'dominios', 'marketplace', 'buscar', 'negocio', 'reservar',
        'citas', 'pagos', 'pay', 'checkout', 'facturacion', 'seguridad', 'root', 'sistema',
    ];

    public static ?Closure $resolver = null;

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= \Illuminate\Support\Facades\Schema::hasColumn('tenants', 'subdomain');
    }

    public static function root(): string
    {
        return (string) config('tenancy.root_domain', '');
    }

    public static function reserved(): array
    {
        return array_values(array_unique(array_merge(self::RESERVED, array_map('strtolower', (array) config('tenancy.reserved', [])))));
    }

    public static function isReserved(string $label): bool
    {
        return in_array(strtolower($label), self::reserved(), true);
    }

    public static function validLabel(string $label): bool
    {
        return (bool) preg_match('/^[a-z0-9](?:[a-z0-9-]{1,38}[a-z0-9])$/', $label) && !str_starts_with($label, 'xn--') && !str_contains($label, '--');
    }

    public static function suggest(string $name, Closure $taken): string
    {
        $base = trim(Str::limit(Str::slug($name), 34, ''), '-');
        $base = preg_replace('/-{2,}/', '-', $base) ?: '';

        if (strlen($base) < 3) {
            $base = trim('empresa-' . $base, '-');
        }

        if (str_starts_with($base, 'xn-')) {
            $base = 'e' . $base;
        }

        for ($n = 1; $n < 1000; $n++) {
            $candidate = $n === 1 ? $base : "{$base}-{$n}";

            if (!self::isReserved($candidate) && !$taken($candidate)) {
                return $candidate;
            }
        }

        return $base . '-' . Str::lower(Str::random(5));
    }

    public static function suggestFor(string $name, ?string $ignoreTenantId = null): string
    {
        return self::suggest($name, fn (string $candidate) => Rls::bypass(fn () => DB::table('tenants')
            ->where('subdomain', $candidate)
            ->when($ignoreTenantId, fn ($q) => $q->where('id', '!=', $ignoreTenantId))
            ->exists()));
    }

    public static function normalizeHost(?string $host): string
    {
        $host = strtolower(trim((string) $host));
        $host = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $host);
        $host = explode('/', $host)[0];
        $host = preg_replace('/:\d+$/', '', $host);

        return rtrim($host, '.');
    }

    public static function labelOf(string $host): ?string
    {
        $root = self::root();
        $host = self::normalizeHost($host);

        if ($root === '' || !str_ends_with($host, '.' . $root)) {
            return null;
        }

        $label = substr($host, 0, -strlen('.' . $root));

        return $label !== '' && !str_contains($label, '.') ? $label : null;
    }

    public static function isPlatformHost(string $host): bool
    {
        $host = self::normalizeHost($host);
        $root = self::root();

        return $host === '' || $host === $root || $host === 'www.' . $root || filter_var($host, FILTER_VALIDATE_IP) !== false;
    }

    public static function forHost(?string $host): ?array
    {
        $host = self::normalizeHost($host);

        if (self::isPlatformHost($host) || strlen($host) > 253) {
            return null;
        }

        $found = Cache::remember('tenant-site:' . $host, 60, function () use ($host) {
            $label = self::labelOf($host);

            if ($label !== null) {
                if (self::isReserved($label)) {
                    return false;
                }

                $id = Rls::bypass(fn () => DB::table('tenants')->where('subdomain', $label)->whereNull('deleted_at')->where('status', 'active')->value('id'));

                return $id ? ['tenant' => (string) $id, 'kind' => 'subdomain'] : false;
            }

            $id = Rls::bypass(fn () => DB::table('tenant_domains as d')->join('tenants as t', 't.id', '=', 'd.tenant_id')
                ->where('d.host', $host)->whereNotNull('d.verified_at')->whereNull('t.deleted_at')->where('t.status', 'active')
                ->value('d.tenant_id'));

            return $id ? ['tenant' => (string) $id, 'kind' => 'domain'] : false;
        });

        if (!$found) {
            return null;
        }

        if ($found['kind'] === 'domain' && !self::domainsEnabled(self::tenant($found['tenant']))) {
            return null;
        }

        return $found;
    }

    public static function forget(?string $host): void
    {
        if ($host) {
            Cache::forget('tenant-site:' . self::normalizeHost($host));
        }
    }

    public static function forgetTenant(Tenant $tenant): void
    {
        if ($tenant->subdomain && self::root() !== '') {
            self::forget($tenant->subdomain . '.' . self::root());
        }

        foreach (self::domains($tenant) as $domain) {
            self::forget($domain->host);
        }
    }

    private static function tenant(string $id): ?Tenant
    {
        return Rls::bypass(fn () => Tenant::with(['settings', 'activeSubscription.plan'])->find($id));
    }

    public static function domainsEnabled(?Tenant $tenant): bool
    {
        return $tenant !== null && $tenant->hasModule(self::MODULE);
    }

    public static function urlOf(string $host): string
    {
        $port = config('tenancy.port');

        return config('tenancy.scheme', 'https') . '://' . $host . ($port ? ':' . $port : '');
    }

    public static function subdomainHost(Tenant $tenant): ?string
    {
        return $tenant->subdomain && self::root() !== '' ? $tenant->subdomain . '.' . self::root() : null;
    }

    public static function subdomainUrl(Tenant $tenant): ?string
    {
        $host = self::subdomainHost($tenant);

        return $host ? self::urlOf($host) : null;
    }

    public static function domains(Tenant $tenant): \Illuminate\Support\Collection
    {
        return Rls::bypass(fn () => DB::table('tenant_domains')->where('tenant_id', $tenant->id)->orderByDesc('is_primary')->orderBy('created_at')->get());
    }

    public static function primaryDomain(Tenant $tenant): ?string
    {
        if (!self::domainsEnabled($tenant)) {
            return null;
        }

        return Rls::bypass(fn () => DB::table('tenant_domains')->where('tenant_id', $tenant->id)->where('is_primary', true)->whereNotNull('verified_at')->value('host'));
    }

    public static function canonical(Tenant $tenant): string
    {
        $domain = self::primaryDomain($tenant);

        return $domain ? self::urlOf($domain) : PublicBooking::url($tenant);
    }

    public static function publicPayload(Tenant $tenant, ?string $kind = null): array
    {
        $domain = self::primaryDomain($tenant);

        return [
            'slug'          => $tenant->slug,
            'name'          => $tenant->name,
            'kind'          => $kind,
            'subdomain'     => $tenant->subdomain,
            'subdomain_url' => self::subdomainUrl($tenant),
            'domain_url'    => $domain ? self::urlOf($domain) : null,
            'canonical_url' => $domain ? self::urlOf($domain) : PublicBooking::url($tenant),
        ];
    }

    public static function cnameTarget(): string
    {
        return (string) (config('tenancy.cname_target') ?: self::root());
    }

    public static function txtName(string $host): string
    {
        return self::TXT_PREFIX . '.' . $host;
    }

    public static function txtValue(string $token): string
    {
        return 'reservas-verificacion=' . $token;
    }

    public static function validDomain(string $host): bool
    {
        return strlen($host) <= 253
            && filter_var($host, FILTER_VALIDATE_IP) === false
            && (bool) preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/', $host);
    }

    public static function isApex(string $host): bool
    {
        $labels = explode('.', $host);
        $count = count($labels);

        return $count <= 2 || ($count === 3 && in_array($labels[1], ['com', 'org', 'net', 'edu', 'gob', 'nom', 'co', 'mil'], true) && strlen($labels[2]) === 2);
    }

    public static function lookup(string $name, string $type): array
    {
        if (self::$resolver) {
            return (array) (self::$resolver)($name, $type);
        }

        $kind = ['TXT' => DNS_TXT, 'CNAME' => DNS_CNAME, 'A' => DNS_A][$type] ?? DNS_A;

        try {
            $records = @dns_get_record($name, $kind) ?: [];
        } catch (\Throwable) {
            $records = [];
        }

        return array_values(array_filter(array_map(fn ($row) => match ($type) {
            'TXT'   => $row['txt'] ?? (isset($row['entries']) ? implode('', $row['entries']) : null),
            'CNAME' => isset($row['target']) ? rtrim(strtolower($row['target']), '.') : null,
            default => $row['ip'] ?? null,
        }, $records)));
    }

    public static function check(object $domain): array
    {
        $expected = self::txtValue($domain->token);
        $txt = self::lookup(self::txtName($domain->host), 'TXT');
        $target = self::cnameTarget();
        $cname = self::lookup($domain->host, 'CNAME');
        $ips = self::lookup($domain->host, 'A');
        $targetIps = $target !== '' ? self::lookup($target, 'A') : [];

        $txtOk = in_array($expected, array_map('trim', $txt), true);
        $pointsByCname = $cname !== [] && in_array($target, $cname, true);
        $pointsByIp = $ips !== [] && $targetIps !== [] && array_intersect($ips, $targetIps) !== [];
        $pointsOk = $pointsByCname || $pointsByIp;

        $steps = [];
        $steps[] = ['key' => 'txt', 'ok' => $txtOk, 'text' => match (true) {
            $txtOk      => 'Encontramos el registro de verificación: el dominio es tuyo.',
            $txt !== [] => 'Hay un registro TXT en ' . self::txtName($domain->host) . ' pero con otro valor. Revisa que copiaste el valor completo, sin espacios ni comillas de más.',
            default     => 'Aún no vemos el registro TXT ' . self::txtName($domain->host) . '. Créalo en el lugar donde compraste el dominio; los cambios pueden tardar hasta 24 horas en verse.',
        }];

        $steps[] = ['key' => 'cname', 'ok' => $pointsOk, 'text' => match (true) {
            $pointsOk                         => 'El dominio ya apunta a nosotros.',
            self::isApex($domain->host)       => 'Un dominio sin subdominio (como tuempresa.pe) no admite CNAME en la mayoría de proveedores. Usa uno como reservas.' . $domain->host . '.',
            $cname !== []                     => 'El dominio apunta a ' . $cname[0] . ' y debe apuntar a ' . $target . '. Cambia el registro CNAME.',
            $ips !== []                       => 'El dominio apunta a otra dirección (' . $ips[0] . '). Borra ese registro A y crea el CNAME hacia ' . $target . '.',
            default                           => 'Aún no existe el registro CNAME de ' . $domain->host . ' hacia ' . $target . '. Los cambios pueden tardar hasta 24 horas en verse.',
        }];

        return ['verified' => $txtOk, 'points' => $pointsOk, 'steps' => $steps];
    }
}
