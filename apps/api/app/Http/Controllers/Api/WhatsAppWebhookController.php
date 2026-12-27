<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\WhatsApp;
use App\Support\WhatsApp\Account;
use App\Support\WhatsApp\EmbeddedSignup;
use Illuminate\Http\Request;

class WhatsAppWebhookController extends Controller
{
    private function config(string $tenantId): array
    {
        $tenant = Tenant::find($tenantId);
        abort_unless($tenant, 404);
        $config = WhatsApp::config($tenant->id);
        abort_unless($config, 404);

        return [$tenant, $config];
    }

    public function verify(Request $request, string $tenant)
    {
        $company = Tenant::find($tenant);
        abort_unless($company !== null, 404);
        $config = WhatsApp::config($company->id);
        $token = (string) ($config['verify_token'] ?? '');
        $sent = (string) $request->query('hub_verify_token');
        $known = ($token !== '' && hash_equals($token, $sent)) || EmbeddedSignup::verifies($company->id, $sent);
        abort_unless($config || $known, 404);

        if ($request->query('hub_mode') === 'subscribe' && $known) {
            return response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    public function receive(Request $request, string $tenant)
    {
        [$company, $config] = $this->config($tenant);
        $raw = $request->getContent();

        if (!WhatsApp::signatureValid($config, $raw, $request->header('X-Hub-Signature-256'), $request->header('X-Webhook-Token'))) {
            \App\Support\IntegrationLog::write($company->id, 'whatsapp', (string) $config['provider'], 'webhook', false, 'Llegó un aviso sin la firma correcta: no se tomó en cuenta.');

            return response()->json(['message' => 'Firma no válida.'], 403);
        }

        $payload = json_decode($raw, true);

        if (!is_array($payload)) {
            return response()->json(['message' => 'Contenido no válido.'], 400);
        }

        if (Account::embedded($config) && !Account::owns($config, $payload)) {
            \App\Support\IntegrationLog::write($company->id, 'whatsapp', (string) $config['provider'], 'webhook', false, 'Llegó un aviso de otra cuenta de WhatsApp: no se tomó en cuenta.');

            return response()->json(['message' => 'El aviso no es de esta empresa.'], 403);
        }

        $done = WhatsApp::receive($company, $payload);
        Account::fromWebhook($company, $payload);

        return response()->json(['ok' => true] + $done);
    }
}
