<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\PlatformHome;
use Illuminate\Http\Request;

class PlatformHomeController extends Controller
{
    public function show(Request $request)
    {
        return response()->json(PlatformHome::present((bool) $request->user()->isSaasAdmin()));
    }

    public function menu(Request $request)
    {
        return response()->json(PlatformHome::menu($request->user()));
    }

    public function contact(Request $request, string $tenant)
    {
        return response()->json(PlatformHome::contact(Tenant::whereNull('deleted_at')->findOrFail($tenant), (bool) $request->user()->isSaasAdmin()));
    }
}
