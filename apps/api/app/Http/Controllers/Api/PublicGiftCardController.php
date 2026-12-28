<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\OnlineGiftCards;
use App\Support\Rls;

class PublicGiftCardController extends Controller
{
    public function show(string $token)
    {
        $card = OnlineGiftCards::findByToken($token);
        abort_if($card === null, 404, 'Este enlace ya no sirve. Si volvieron a enviarte la gift card, abre el correo más reciente.');

        Rls::tenant($card->tenant_id);
        $tenant = Tenant::with('settings')->find($card->tenant_id);
        abort_if($tenant === null, 404, 'Este enlace ya no sirve.');

        return response()->json(OnlineGiftCards::publicView($tenant, $card))->header('Cache-Control', 'no-store, private');
    }
}
