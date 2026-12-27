<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\Audit;
use App\Support\WhatsApp;
use App\Support\WhatsApp\Account;
use App\Support\WhatsApp\EmbeddedSignup;
use App\Support\WhatsApp\StarterTemplates;
use App\Support\WhatsAppTemplates;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WhatsAppSignupController extends Controller
{
    use ResolvesTenant;

    private function tenant(Request $request, string $action): Tenant
    {
        abort_unless($request->user()->allows("settings.{$action}"), 403, $action === 'edit'
            ? 'Tu cuenta no tiene permiso para cambiar la configuración de la empresa.'
            : 'Tu cuenta no tiene permiso para ver la configuración de la empresa.');

        return $this->currentTenant($request, 'settings');
    }

    public function open(Request $request)
    {
        $tenant = $this->tenant($request, 'edit');

        return response()->json(EmbeddedSignup::open($tenant, $request->user()))->header('Cache-Control', 'no-store');
    }

    public function state(Request $request)
    {
        return response()->json(Account::present($this->tenant($request, 'view')));
    }

    public function finish(Request $request)
    {
        $tenant = $this->tenant($request, 'edit');
        $data = $request->validate([
            'code'            => 'required|string|max:2000',
            'waba_id'         => 'required|string|max:40|regex:/^\d+$/',
            'phone_number_id' => 'nullable|string|max:40|regex:/^\d+$/',
            'state'           => 'required|string|max:100',
        ], [
            '*.required' => 'Faltan datos de la ventana de Meta. Vuelve a tocar «Conectar mi WhatsApp».',
            '*.regex'    => 'Los datos de la ventana de Meta no son válidos. Vuelve a tocar «Conectar mi WhatsApp».',
        ]);

        $before = $this->numberOf($tenant);
        $result = EmbeddedSignup::finish($tenant, $request->user(), $data);

        return $this->done($request, $tenant, $before, $result['needs_pin']);
    }

    public function pin(Request $request)
    {
        $tenant = $this->tenant($request, 'edit');
        $pin = $request->validate(['pin' => 'required|string|regex:/^\d{6}$/'], ['pin.*' => 'El PIN tiene 6 números.'])['pin'];
        $before = $this->numberOf($tenant);
        EmbeddedSignup::withPin($tenant, $pin);

        return $this->done($request, $tenant, $before, false);
    }

    private function numberOf(Tenant $tenant): array
    {
        $config = WhatsApp::config($tenant->id);

        return ['whatsapp_provider' => $config ? (Account::embedded($config) ? 'Conectado con Meta' : 'Conectado con claves') : 'Sin conectar', 'whatsapp_phone' => $config['display_phone'] ?? null];
    }

    private function done(Request $request, Tenant $tenant, array $before, bool $needsPin)
    {
        if (!$needsPin) {
            Audit::log($request, 'settings.changed', [
                'tenant' => $tenant->id, 'entity_type' => 'settings', 'entity_label' => 'WhatsApp', 'before' => $before, 'after' => $this->numberOf($tenant),
            ]);
        }

        return response()->json(Account::present($tenant));
    }

    public function starters(Request $request)
    {
        return response()->json(['items' => StarterTemplates::list($this->tenant($request, 'view'))]);
    }

    public function submitStarter(Request $request)
    {
        $tenant = $this->tenant($request, 'edit');
        $data = $request->validate([
            'key'  => ['required', Rule::in(array_keys(StarterTemplates::definitions()))],
            'name' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9_]+$/'],
            'body' => 'required|string|min:10|max:900',
        ], [
            'name.regex'    => 'El nombre va en minúsculas, con números y guion bajo, sin espacios.',
            'body.required' => 'Escribe el texto del mensaje.',
            'body.min'      => 'El texto es muy corto.',
            'body.max'      => 'El texto puede tener hasta 900 caracteres.',
        ]);

        [$row, $assigned] = StarterTemplates::submit($tenant, $data['key'], $data['name'], $data['body'], $request->user());

        Audit::log($request, 'settings.changed', [
            'tenant' => $tenant->id, 'entity_type' => 'settings', 'entity_label' => 'Plantilla de WhatsApp',
            'after'  => ['whatsapp_template' => "{$row->name} ({$row->language}): " . (WhatsAppTemplates::STATUS_LABELS[$row->status] ?? $row->status)],
        ]);

        return response()->json([
            'message' => ($row->status === 'APPROVED' ? 'Plantilla guardada y lista para usar.' : 'Plantilla enviada a revisión. Meta suele responder en minutos u horas.')
                . ($assigned ? '' : ' Ese mensaje ya usa otra plantilla: no la cambiamos.'),
            'items'   => StarterTemplates::list($tenant),
            'item'    => StarterTemplates::list($tenant, [$data['key']])[0],
            'catalog' => WhatsAppTemplates::list($tenant->id),
        ]);
    }
}
