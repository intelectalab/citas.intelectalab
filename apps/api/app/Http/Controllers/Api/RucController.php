<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\RucLookup;

class RucController extends Controller
{
    public function show(string $ruc)
    {
        $result = InventoryController::validRuc($ruc) ? RucLookup::find($ruc) : ['state' => 'invalid'];

        return response()->json([
            'state'     => $result['state'],
            'name'      => $result['name'] ?? null,
            'address'   => $result['address'] ?? null,
            'status'    => $result['status'] ?? null,
            'condition' => $result['condition'] ?? null,
            'message'   => match ($result['state']) {
                'invalid'   => RucLookup::BAD_DIGIT,
                'not_found' => RucLookup::NOT_FOUND,
                default     => RucLookup::warning($result),
            },
        ]);
    }
}
