<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Support\GrowthOffer;
use Illuminate\Http\Request;

class GrowthOfferController extends Controller
{
    use ResolvesTenant;

    public function show(Request $request)
    {
        return response()->json(GrowthOffer::present($this->currentTenant($request), $request->user()));
    }
}
