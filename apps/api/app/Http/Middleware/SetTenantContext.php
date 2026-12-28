<?php

namespace App\Http\Middleware;

use App\Support\ApiKeys;
use App\Support\AppointmentLinks;
use App\Support\Rls;
use App\Support\RlsAudit;
use App\Support\TenantSites;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class SetTenantContext
{
    public const SYSTEM_ROUTES = [
        'api/login',
        'api/login/verify',
        'api/login/resend',
        'api/password/forgot',
        'api/password/reset',
        'api/password/reset/{token}',
        'api/register-customer',
        'api/register-tenant',
        'api/admin/backups/{backup}/download',
        'api/complaints-book',
        'api/public/sites',
        'api/tls/ask',
    ];

    public const SYSTEM_PREFIXES = [
        'api/webhooks/payments/',
        'api/webhooks/platform/whatsapp',
        'api/webhooks/platform/meta',
        'api/plan-payments/',
    ];

    public const CLOSED_WITHOUT_TENANT = [
        'api/public/booking/{slug}',
        'api/kiosk/{code}',
        'api/complaints-book/{code}',
        'api/signup-info/{code}',
        'api/branding/{tenant}',
        'api/webhooks/whatsapp/{tenant}',
        'api/data-exports/{export}',
        'api/backups/{backup}/download',
        'api/invoice-files/{invoice}',
        'api/plan-invoice-files/{planInvoice}',
        'api/care-record-files/{recordFile}',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $uri = (string) $request->route()?->uri();
        RlsAudit::begin('request', $request->method() . ' ' . $uri);
        Rls::platform();

        if ($this->isSystemRoute($uri)) {
            RlsAudit::whole('ruta del sistema');

            return $next($request);
        }

        try {
            $resolved = $this->publicTenant($request, $uri);
        } catch (\Throwable) {
            $resolved = null;
        }

        if ($resolved === null && $this->closedWithoutTenant($uri)) {
            abort(404);
        }

        if ($resolved !== false) {
            Rls::tenant($resolved);
            RlsAudit::forget($resolved);

            return $this->closeFor($resolved, $uri, $next($request));
        }

        $user = $request->user('sanctum');
        Rls::forUser($user);
        $this->guardSite($request, $user);
        ['tenant' => $tenant, 'bypass' => $bypass] = Rls::current();
        RlsAudit::forget($bypass ? null : $tenant);

        if ($bypass) {
            RlsAudit::whole('usuario de la plataforma');

            return $next($request);
        }

        return $this->closeFor($tenant, $uri, $next($request));
    }

    public function terminate(Request $request, Response $response): void
    {
        RlsAudit::finish($request->user('sanctum'), $request->ip(), $request->userAgent());
        Rls::clear();
    }

    private function closeFor(?string $tenantId, string $uri, Response $response): Response
    {
        if ($tenantId !== null && Rls::current()['bypass']) {
            RlsAudit::leak($uri);
            Rls::tenant($tenantId);
        }

        return $response;
    }

    private function guardSite(Request $request, mixed $user): void
    {
        $tenantId = $user->tenant_id ?? null;

        if (!$tenantId) {
            return;
        }

        $from = $request->headers->get('Origin') ?: $request->headers->get('Referer');
        $host = $from ? (string) parse_url($from, PHP_URL_HOST) : '';

        if ($host === '' || TenantSites::isPlatformHost($host)) {
            return;
        }

        $site = TenantSites::forHost($host);

        if ($site !== null && $site['tenant'] !== (string) $tenantId) {
            Rls::clear();
            abort(403, 'Esta dirección es de otra empresa. Entra desde la dirección de tu propia empresa.');
        }
    }

    private function closedWithoutTenant(string $uri): bool
    {
        foreach (self::CLOSED_WITHOUT_TENANT as $prefix) {
            if (str_starts_with($uri, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function isSystemRoute(string $uri): bool
    {
        if (in_array($uri, self::SYSTEM_ROUTES, true)) {
            return true;
        }

        foreach (self::SYSTEM_PREFIXES as $prefix) {
            if (str_starts_with($uri, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function publicTenant(Request $request, string $uri): string|null|false
    {
        $param = fn (string $name) => (string) $request->route($name);
        $tenantBy = fn (string $column, string $value) => $value === '' ? null : DB::table('tenants')->where($column, $value)->whereNull('deleted_at')->value('id');
        $tenantOf = fn (string $table, string $column, ?string $value) => $value === null || $value === '' ? null : DB::table($table)->where($column, $value)->value('tenant_id');

        return match (true) {
            str_starts_with($uri, 'api/public/booking/{slug}') => $tenantBy('slug', $param('slug')),
            str_starts_with($uri, 'api/kiosk/{code}'),
            str_starts_with($uri, 'api/complaints-book/{code}'),
            str_starts_with($uri, 'api/signup-info/{code}') => $tenantBy('code', $param('code')),
            str_starts_with($uri, 'api/branding/{tenant}'),
            str_starts_with($uri, 'api/webhooks/whatsapp/{tenant}') => Str::isUuid($param('tenant')) ? $tenantBy('id', $param('tenant')) : null,
            str_starts_with($uri, 'api/pay/{token}') => $tenantOf('payment_links', 'token', $param('token')),
            str_starts_with($uri, 'api/public/appointment/{token}') => $tenantOf('appointments', 'id', AppointmentLinks::idFrom($param('token'))),
            str_starts_with($uri, 'api/data-exports/{export}') => Str::isUuid($param('export')) ? $tenantOf('data_exports', 'id', $param('export')) : null,
            str_starts_with($uri, 'api/backups/{backup}/download') => Str::isUuid($param('backup')) ? $tenantOf('backups', 'id', $param('backup')) : null,
            str_starts_with($uri, 'api/invoice-files/{invoice}') => Str::isUuid($param('invoice')) ? $tenantOf('invoices', 'id', $param('invoice')) : null,
            str_starts_with($uri, 'api/plan-invoice-files/{planInvoice}') => Str::isUuid($param('planInvoice')) ? $tenantOf('subscription_invoices', 'id', $param('planInvoice')) : null,
            str_starts_with($uri, 'api/care-record-files/{recordFile}') => Str::isUuid($param('recordFile')) ? $tenantOf('care_record_files', 'id', $param('recordFile')) : null,
            str_starts_with($uri, 'api/calendar/{token}') => $tenantOf('calendar_feeds', 'token', $param('token')),
            str_starts_with($uri, 'api/promotions/unsubscribe/{recipient}') => Str::isUuid($param('recipient')) ? $tenantOf('marketing_campaign_recipients', 'id', $param('recipient')) : null,
            str_starts_with($uri, 'api/v1/') => $this->apiKeyTenant($request),
            default => false,
        };
    }

    private function apiKeyTenant(Request $request): ?string
    {
        $plain = $request->bearerToken() ?: $request->header('X-Api-Key');

        return ApiKeys::find(is_string($plain) ? trim($plain) : null)?->tenant_id;
    }
}
