<?php

namespace App\Http\Middleware;

use App\Support\TenantKeys;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class LimitGiftCardGuesses
{
    private const TRIES = 10;

    private const SECONDS = 600;

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->input('method') !== 'gift_card') {
            return $next($request);
        }

        $key = TenantKeys::for((string) $request->user()?->tenant_id, 'gift-guess:' . $request->user()?->getAuthIdentifier());

        if (RateLimiter::tooManyAttempts($key, self::TRIES)) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));

            return response()->json(['message' => "Se probaron muchos códigos de gift card. Espera {$minutes} " . ($minutes === 1 ? 'minuto' : 'minutos') . ' o cobra con otro medio.'], 429);
        }

        $response = $next($request);

        if ($response->getStatusCode() === 422 && str_contains((string) $response->getContent(), '"reference"')) {
            RateLimiter::hit($key, self::SECONDS);
        }

        return $response;
    }
}
