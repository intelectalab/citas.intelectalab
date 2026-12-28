<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\PlatformInbox\MetaPage;
use Illuminate\Http\Request;

class PlatformMetaWebhookController extends Controller
{
    public function verify(Request $request)
    {
        $token = (string) (MetaPage::config()['verify_token'] ?? '');

        return $request->query('hub_mode') === 'subscribe' && $token !== '' && hash_equals($token, (string) $request->query('hub_verify_token'))
            ? response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain')
            : response('Forbidden', 403);
    }

    public function receive(Request $request)
    {
        $raw = $request->getContent();

        if (!MetaPage::signed($raw, $request->header('X-Hub-Signature-256'))) {
            return response()->json(['message' => 'Firma no válida.'], 401);
        }

        $payload = json_decode($raw, true);

        return is_array($payload)
            ? response()->json(['ok' => true, 'messages' => MetaPage::receive($payload)])
            : response()->json(['message' => 'Contenido no válido.'], 400);
    }
}
