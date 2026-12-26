<?php

namespace App\Http\Middleware;

use App\Support\Backups\Restorer;
use App\Support\Subscriptions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePlanPaid
{
    public const RESTORING = 'Estamos restaurando un respaldo. Vuelve a intentarlo en unos minutos.';

    private const OPEN = [
        'api/billing/*', 'api/subscriptions/*', 'api/account/*', 'api/notifications*', 'api/data-exports', 'api/reports/export', 'api/reports/query', 'api/reports/query/rows', 'api/logout', 'api/impersonation/*', 'api/complaints/*', 'api/support/*', 'api/announcements/*',
    ];

    public function handle(Request $request, Closure $next, ?string $area = null): Response
    {
        $tenantId = $request->user()?->tenant_id;

        if (!$tenantId || in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true) || ($area !== 'portal' && $request->is(...self::OPEN))) {
            return $next($request);
        }

        if (Restorer::restoring($tenantId)) {
            return response()->json([
                'message' => self::RESTORING,
                'code'    => 'TENANT_RESTORING',
            ], 423);
        }

        if (!Subscriptions::lockedFor($tenantId)) {
            return $next($request);
        }

        return response()->json([
            'message' => $area === 'portal' ? Subscriptions::PORTAL_LOCKED : Subscriptions::lockMessage($tenantId),
            'code'    => 'TENANT_SUSPENDED',
        ], 423);
    }
}
