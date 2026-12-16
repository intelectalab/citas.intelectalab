<?php

namespace App\Http\Middleware;

use App\Support\TenantSites;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AllowTenantSiteOrigins
{
    public function handle(Request $request, Closure $next): Response
    {
        $origin = (string) $request->headers->get('Origin', '');

        if ($origin !== '' && $request->is('api/*')) {
            $host = (string) parse_url($origin, PHP_URL_HOST);

            if ($host !== '' && !TenantSites::isPlatformHost($host) && TenantSites::forHost($host) !== null) {
                config(['cors.allowed_origins' => array_values(array_unique([...(array) config('cors.allowed_origins', []), $origin]))]);
            }
        }

        return $next($request);
    }
}
