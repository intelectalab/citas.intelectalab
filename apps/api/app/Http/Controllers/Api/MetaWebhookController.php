<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\Meta\MetaInbox;
use Illuminate\Http\Request;

class MetaWebhookController extends Controller
{
    private function config(string $id): array
    {
        $tenant = Tenant::find($id);
        abort_unless($tenant !== null, 404);
        $config = MetaInbox::config($tenant->id);
        abort_unless($config !== null, 404);

        return [$tenant, $config];
    }

    public function verify(Request $request, string $tenant)
    {
        [, $config] = $this->config($tenant);
        $token = (string) ($config['verify_token'] ?? '');

        return $request->query('hub_mode') === 'subscribe' && $token !== '' && hash_equals($token, (string) $request->query('hub_verify_token'))
            ? response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain')
            : response('Forbidden', 403);
    }

    public function receive(Request $request, string $tenant)
    {
        [$company, $config] = $this->config($tenant);
        $raw = $request->getContent();

        if (!MetaInbox::signatureValid($config, $raw, $request->header('X-Hub-Signature-256'))) {
            return response()->json(['message' => 'Firma no válida.'], 403);
        }

        $payload = json_decode($raw, true);

        if (!is_array($payload)) {
            return response()->json(['message' => 'Contenido no válido.'], 400);
        }

        return response()->json(['ok' => true, 'messages' => MetaInbox::receive($company, $config, $payload)]);
    }
}
