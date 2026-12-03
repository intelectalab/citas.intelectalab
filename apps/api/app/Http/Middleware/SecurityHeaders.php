<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (!config('security.headers.enabled', true)) {
            return $response;
        }

        $headers = $response->headers;
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $headers->set('Cross-Origin-Resource-Policy', 'cross-origin');

        $ancestors = self::frameAncestors();

        if ($response instanceof JsonResponse || str_contains((string) $headers->get('Content-Type'), 'application/json')) {
            $headers->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; base-uri 'none'");
            $headers->set('X-Frame-Options', 'DENY');
        } elseif (!$headers->has('Content-Security-Policy')) {
            $headers->set('Content-Security-Policy', "frame-ancestors {$ancestors}; base-uri 'self'; object-src 'none'");
        }

        if (config('security.headers.hsts') && $request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=' . (int) config('security.headers.hsts_max_age', 31536000) . '; includeSubDomains');
        }

        return $response;
    }

    public static function frameAncestors(): string
    {
        $origins = collect(config('security.headers.frame_origins', []))
            ->filter(fn ($origin) => is_string($origin) && preg_match('#^https?://[^\s;,\'"]+$#', $origin))
            ->map(fn ($origin) => rtrim($origin, '/'))
            ->unique()
            ->implode(' ');

        return trim("'self' {$origins}");
    }
}
