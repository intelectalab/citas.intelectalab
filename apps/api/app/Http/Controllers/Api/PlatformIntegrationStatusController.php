<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\IntegrationStatus;

class PlatformIntegrationStatusController extends Controller
{
    public function show()
    {
        return response()->json([
            'states'   => IntegrationStatus::STATES,
            'platform' => IntegrationStatus::platform(),
            'tenants'  => IntegrationStatus::tenants(),
        ]);
    }
}
