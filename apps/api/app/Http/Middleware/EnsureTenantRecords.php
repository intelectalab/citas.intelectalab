<?php

namespace App\Http\Middleware;

use App\Support\TenantRecords;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTenantRecords
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if(TenantRecords::foreign($request), 404);

        return $next($request);
    }
}
