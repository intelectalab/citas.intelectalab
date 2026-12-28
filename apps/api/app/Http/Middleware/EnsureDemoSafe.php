<?php

namespace App\Http\Middleware;

use App\Models\Customer;
use App\Models\User;
use App\Support\DemoBusinesses;
use App\Support\Rls;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class EnsureDemoSafe
{
    public const PUBLIC_READ = [
        'api/public/booking/{slug}',
        'api/public/booking/{slug}/cover',
        'api/public/booking/{slug}/catalog',
        'api/public/booking/{slug}/availability',
        'api/public/booking/{slug}/days',
        'api/public/booking/{slug}/classes',
        'api/public/booking/{slug}/site',
        'api/public/booking/{slug}/team/{professional}/photo',
    ];

    public const PUBLIC_REHEARSED = [
        'api/public/booking/{slug}/appointments',
        'api/public/booking/{slug}/hold',
    ];

    public const PANEL_READ = [
        'api/user', 'api/platform', 'api/session', 'api/home', 'api/home/menu', 'api/dashboard', 'api/notifications', 'api/announcements', 'api/branding', 'api/currency', 'api/statuses',
        'api/appointments', 'api/appointments/availability', 'api/appointments/context', 'api/appointments/customer-duplicates', 'api/appointments/customer-notes', 'api/appointments/day',
        'api/appointments/metrics', 'api/appointments/range', 'api/appointments/{appointment}', 'api/appointments/{appointment}/running-late',
        'api/availability-blocks', 'api/availability-blocks/options', 'api/availability-blocks/{availability_block}', 'api/holidays', 'api/branches', 'api/branches/{branch}', 'api/rooms',
        'api/services', 'api/service-categories', 'api/professionals', 'api/professionals/{professional}', 'api/professionals/{professional}/photo', 'api/professionals/{professional}/schedule',
        'api/schedules', 'api/specialties', 'api/packages', 'api/packages/{package}', 'api/tenant-settings', 'api/settings/rules', 'api/type-documents', 'api/team-overview',
        'api/customers', 'api/customers/heard-from', 'api/customers/segments', 'api/customers/{customer}', 'api/customers/{customer}/dependents', 'api/customers/{customer}/profile', 'api/customers/{customer}/notes', 'api/customers/{customer}/stage-changes', 'api/customer-board', 'api/customer-tags',
        'api/help/articles', 'api/search',
    ];

    public const PANEL_WRITE = [
        'POST api/logout',
        'POST api/appointments',
        'PUT api/appointments/{appointment}',
        'POST api/appointments/{appointment}/status',
        'POST api/appointments/{appointment}/reschedule',
        'POST api/customers',
        'PUT api/customers/{customer}',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('sanctum');
        $uri = (string) $request->route()?->uri();

        if ($user instanceof User && $user->tenant_id && DemoBusinesses::is($user->tenant)) {
            return $this->panel($request, $next, $user, $uri);
        }

        if ($user instanceof Customer && $user->tenant_id && DemoBusinesses::is($user->tenant)) {
            return $this->refuse();
        }

        if (!DemoBusinesses::is(Rls::current()['tenant'])) {
            return $next($request);
        }

        $reading = $request->isMethodSafe();

        if (($reading && in_array($uri, self::PUBLIC_READ, true)) || ($request->isMethod('POST') && in_array($uri, self::PUBLIC_REHEARSED, true))) {
            return $next($request);
        }

        return $this->refuse();
    }

    private function panel(Request $request, Closure $next, User $user, string $uri): Response
    {
        $tenant = $user->tenant;
        $ends = $tenant->getAttribute('demo_expires_at');

        if (!DemoBusinesses::panelOn() || !$ends || now()->gte($ends)) {
            return response()->json(['message' => 'Tu prueba terminó. Puedes abrir otra o crear tu cuenta gratis.', 'code' => 'DEMO_ENDED'], 401);
        }

        if ($request->isMethodSafe()) {
            return in_array($uri, self::PANEL_READ, true) ? $next($request) : $this->refuse();
        }

        if (!in_array($request->method() . ' ' . $uri, self::PANEL_WRITE, true)) {
            return $this->refuse();
        }

        $key = \App\Support\TenantKeys::for((string) $user->tenant_id, 'demo-changes');
        Cache::add($key, 0, now()->addHours(3));

        if ((int) Cache::increment($key) > (int) DemoBusinesses::settings()['max_changes']) {
            return response()->json(['message' => 'Llegaste al máximo de cambios de esta prueba. Crea tu cuenta gratis para seguir.', 'code' => 'DEMO_LIMIT'], 429);
        }

        return $next($request);
    }

    private function refuse(): Response
    {
        return response()->json(['message' => DemoBusinesses::BLOCKED, 'code' => 'DEMO_BLOCKED'], 403);
    }
}
