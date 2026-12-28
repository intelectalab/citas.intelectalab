<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use App\Models\Tenant;
use App\Support\IntegrationLog;
use App\Support\MetaApp;
use App\Support\PlatformInbox\Inbound;
use App\Support\PlatformWhatsApp;
use App\Support\Rls;
use App\Support\WhatsApp;
use App\Support\WhatsApp\Account;
use App\Support\WhatsApp\EmbeddedSignup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PlatformMetaAppController extends Controller
{
    public function show()
    {
        return response()->json(MetaApp::present());
    }

    private static function connected(): int
    {
        return DB::table('tenant_integrations')->where('kind', 'whatsapp')->where('settings->connection', 'embedded')->count();
    }

    private static function check(string $appId, string $secret): array
    {
        $check = MetaApp::check($appId, $secret);
        IntegrationLog::write(null, MetaApp::KIND, MetaApp::PROVIDER, 'test', $check['ok'], $check['message']);

        return $check;
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'app_id'       => ['required', 'string', 'max:40', 'regex:/^\d+$/'],
            'config_id'    => ['required', 'string', 'max:40', 'regex:/^\d+$/'],
            'app_secret'   => 'nullable|string|max:255',
            'active'       => 'required|boolean',
            'coexistence'  => 'required|boolean',
            'weekly_limit' => ['required', 'integer', Rule::in(MetaApp::WEEKLY_LIMITS)],
        ], [
            'app_id.required'    => 'Escribe el identificador de la aplicación.',
            'app_id.regex'       => 'El identificador de la aplicación va solo con números.',
            'config_id.required' => 'Escribe el identificador de la configuración.',
            'config_id.regex'    => 'El identificador de la configuración va solo con números.',
        ]);

        $old = MetaApp::config();
        $changesApp = $old && $old['app_id'] !== $data['app_id'];

        if ($changesApp && self::connected() > 0) {
            throw ValidationException::withMessages(['app_id' => 'Hay negocios conectados con la aplicación actual. Si la cambias, dejarían de recibir mensajes.']);
        }

        $secret = trim((string) ($data['app_secret'] ?? '')) ?: ($changesApp ? '' : ($old['app_secret'] ?? ''));

        if ($secret === '') {
            throw ValidationException::withMessages(['app_secret' => 'Pega la clave secreta de la aplicación.']);
        }

        $check = self::check($data['app_id'], $secret);

        if (!$check['ok']) {
            throw ValidationException::withMessages(['app_secret' => $check['message']]);
        }

        MetaApp::save([
            'app_id' => $data['app_id'], 'config_id' => $data['config_id'], 'active' => (bool) $data['active'],
            'coexistence' => (bool) $data['coexistence'], 'weekly_limit' => (int) $data['weekly_limit'],
        ], $secret);

        $label = fn (?array $c) => !$c ? 'Sin configurar' : ($c['active'] ? 'Encendida' : 'Apagada');
        AuditEvent::record($request, 'platform.integration_changed', null, [MetaApp::KIND => $label($old)], [MetaApp::KIND => $label($data) . (trim((string) ($data['app_secret'] ?? '')) !== '' ? ', con clave nueva' : '')]);

        return response()->json(['message' => $check['message']] + MetaApp::present($old ? null : MetaApp::config()['verify_token']))->header('Cache-Control', 'no-store');
    }

    public function verifyToken(Request $request)
    {
        $token = MetaApp::newVerifyToken();
        abort_unless($token !== null, 422, 'Primero guarda las claves de la aplicación.');
        AuditEvent::record($request, 'platform.integration_changed', null, null, [MetaApp::KIND => 'Clave de verificación nueva']);

        return response()->json(MetaApp::present($token))->header('Cache-Control', 'no-store');
    }

    public function test()
    {
        $config = MetaApp::config();

        return response()->json(MetaApp::complete($config) ? self::check($config['app_id'], $config['app_secret']) : ['ok' => false, 'message' => 'Todavía no hay claves guardadas.']);
    }

    public function destroy(Request $request)
    {
        $connected = self::connected();
        abort_if($connected > 0, 409, "Hay {$connected} " . ($connected === 1 ? 'negocio conectado' : 'negocios conectados') . ' con estas claves. Si las quitas, dejarían de recibir mensajes. Puedes apagar la conexión para que no entren más.');

        if (DB::table('platform_integrations')->where('kind', MetaApp::KIND)->delete()) {
            AuditEvent::record($request, 'platform.integration_changed', null, [MetaApp::KIND => 'Configurada'], [MetaApp::KIND => 'Quitada']);
        }

        return response()->json(MetaApp::present());
    }

    public function connections()
    {
        $rows = DB::table('tenant_integrations as i')->join('tenants as t', 't.id', '=', 'i.tenant_id')->whereNull('t.deleted_at')
            ->where('i.kind', 'whatsapp')->where('i.provider', '!=', 'simulated')->orderBy('t.name')->get(['i.*', 't.name as company']);

        $items = $rows->map(function ($row) {
            $config = (json_decode((string) $row->settings, true) ?: []) + ['provider' => $row->provider];
            $state = Account::state($config);

            return [
                'tenant_id'     => $row->tenant_id,
                'company'       => $row->company,
                'display_phone' => (string) ($config['display_phone'] ?? ''),
                'connection'    => Account::embedded($config) ? 'embedded' : 'manual',
                'state'         => $state,
                'label'         => $state === 'disconnected' ? 'Se desconectó' : Account::LABELS[$state],
                'reason'        => $config['account_reason'] ?? null,
            ];
        });

        return response()->json([
            'items'      => $items->values(),
            'week_used'  => EmbeddedSignup::usedThisWeek(),
            'week_limit' => MetaApp::present()['weekly_limit'],
        ]);
    }

    public function verify(Request $request)
    {
        $token = (string) (MetaApp::config()['verify_token'] ?? '');

        if ($request->query('hub_mode') === 'subscribe' && $token !== '' && hash_equals($token, (string) $request->query('hub_verify_token'))) {
            return response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    public function receive(Request $request)
    {
        $raw = $request->getContent();

        if (!MetaApp::signed($raw, $request->header('X-Hub-Signature-256'))) {
            return response()->json(['message' => 'Firma no válida.'], 401);
        }

        $payload = json_decode($raw, true);

        if (!is_array($payload)) {
            return response()->json(['message' => 'Contenido no válido.'], 400);
        }

        $done = 0;

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $account = Account::accountOf((array) $entry, (array) $change);
                $tenantId = $account === '' ? null : DB::table('tenant_integrations')->where('kind', 'whatsapp')->where('settings->connection', 'embedded')->where('settings->business_account_id', $account)->value('tenant_id');
                $tenant = $tenantId ? Tenant::find($tenantId) : null;
                $one = ['entry' => [['changes' => [$change]] + (array) $entry]];

                if ($tenant && Rls::asTenant($tenant->id, fn () => self::deliver($tenant, $one))) {
                    $done++;
                } elseif (!$tenant && self::ownNumber($account, (array) $change)) {
                    Rls::bypass(fn () => Inbound::whatsapp((array) ($change['value'] ?? [])));
                    $done++;
                }
            }
        }

        return response()->json(['ok' => true, 'handled' => $done]);
    }

    private static function ownNumber(string $account, array $change): bool
    {
        $config = (array) PlatformWhatsApp::config();
        $number = (string) ($change['value']['metadata']['phone_number_id'] ?? '');
        $own = (string) ($config['business_account_id'] ?? '');

        return ($change['field'] ?? 'messages') === 'messages' && ($config['provider'] ?? '') === 'cloud' && $number !== '' && $number === (string) ($config['phone_number_id'] ?? '')
            && ($own === '' || $own === $account)
            && !DB::table('tenant_integrations')->where('kind', 'whatsapp')->where('settings->phone_number_id', $number)->exists();
    }

    private static function deliver(Tenant $tenant, array $payload): bool
    {
        if (!Account::owns((array) WhatsApp::config($tenant->id), $payload)) {
            return false;
        }

        WhatsApp::receive($tenant, $payload);
        Account::fromWebhook($tenant, $payload);

        return true;
    }
}
