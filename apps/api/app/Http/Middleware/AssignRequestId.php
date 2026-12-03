<?php

namespace App\Http\Middleware;

use App\Support\ApiErrors;
use Closure;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class AssignRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = ApiErrors::assignId($request);
        Log::shareContext(['request_id' => $id]);

        $api = $request->is('api/*') || $request->is('api');

        if ($api) {
            Authenticate::redirectUsing(fn (Request $request) => $request->is('api/*') ? null : url('/'));
        }

        $response = $next($request);

        if ($api) {
            $response = ApiErrors::envelope($response, $id);
        }

        $response->headers->set(ApiErrors::HEADER, $id);

        return $response;
    }
}
