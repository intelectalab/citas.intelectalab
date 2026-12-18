<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\Audit;
use App\Support\EmailBounces;
use App\Support\IntegrationLog;
use App\Support\Rls;
use App\Support\Sms;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SmsSettingsController extends Controller
{
    private const NOT_READY = 'Falta actualizar la base de datos para usar SMS: ejecuta php artisan migrate.';

    private function tenant(Request $request, string $permission): Tenant
    {
        $user = $request->user();
        $tenant = $user->tenant;
        abort_unless($tenant instanceof Tenant, 403);
        abort_unless($user->allows($permission), 403, $permission === 'settings.edit'
            ? 'Tu cuenta no tiene permiso para cambiar la configuración de la empresa.'
            : 'Tu cuenta no tiene permiso para ver la configuración de la empresa.');

        return $tenant;
    }

    private static function mask(?string $value): ?string
    {
        return $value ? str_repeat('•', 8) . mb_substr($value, -4) : null;
    }

    private function payload(Tenant $tenant): array
    {
        Sms::forget();
        $config = Sms::config($tenant->id);

        return [
            'ready'      => Sms::ready(),
            'simulation' => Sms::simulationAllowed(),
            'connected'  => Sms::ready() && Sms::connected($tenant->id),
            'provider'   => $config['provider'] ?? 'none',
            'saved'      => $config ? [
                'key_id'   => $config['provider'] === 'twilio' ? ($config['key_id'] ?? null) : self::mask($config['key_id'] ?? null),
                'secret'   => self::mask($config['secret'] ?? null),
                'region'   => $config['region'] ?? null,
                'sender'   => $config['sender'] ?? null,
                'saved_at' => $config['updated_at'] ? Carbon::parse($config['updated_at'])->toIso8601String() : null,
            ] : null,
            'providers'  => collect(Sms::PROVIDERS)->map(fn ($p, $key) => ['key' => $key, 'label' => $p['label'], 'fields' => $p['fields'], 'hint' => $p['hint']])->values()->all(),
            'log'        => IntegrationLog::recent($tenant->id, 'sms', 20),
        ];
    }

    public function show(Request $request)
    {
        return response()->json($this->payload($this->tenant($request, 'settings.view')));
    }

    public function save(Request $request)
    {
        $tenant = $this->tenant($request, 'settings.edit');
        abort_unless(Sms::ready(), 503, self::NOT_READY);

        $validated = $request->validate([
            'provider' => ['required', Rule::in(array_merge(['simulated'], array_keys(Sms::PROVIDERS)))],
            'key_id'   => 'nullable|string|max:190',
            'secret'   => 'nullable|string|max:255',
            'region'   => ['nullable', 'string', 'max:30', 'regex:/^[a-z]{2}(-[a-z]+)+-\d$/'],
            'sender'   => ['nullable', 'string', 'max:40', 'regex:/^(\+\d{6,15}|MG[0-9a-fA-F]{32}|[A-Za-z0-9]{1,11})$/'],
        ], [
            'region.regex' => 'Escribe la región como la muestra AWS, por ejemplo sa-east-1.',
            'sender.regex' => 'Escribe el número con + y código de país (por ejemplo +15551234567), el SID que empieza con MG, o un nombre de hasta 11 letras y números.',
        ]);

        if ($validated['provider'] === 'simulated' && !Sms::simulationAllowed()) {
            throw ValidationException::withMessages(['provider' => 'La simulación de SMS solo existe en las pruebas del sistema.']);
        }

        $old = Sms::config($tenant->id) ?? [];
        $sameProvider = ($old['provider'] ?? null) === $validated['provider'];
        $values = ['provider' => $validated['provider'], 'mode' => 'simulated', 'status' => 'active', 'settings' => json_encode(['provider' => 'simulated']), 'credentials' => null];

        if ($validated['provider'] !== 'simulated') {
            $config = [
                'provider' => $validated['provider'],
                'key_id'   => trim((string) ($validated['key_id'] ?? '')) ?: ($sameProvider ? ($old['key_id'] ?? null) : null),
                'secret'   => trim((string) ($validated['secret'] ?? '')) ?: ($sameProvider ? ($old['secret'] ?? null) : null),
                'region'   => $validated['provider'] === 'sns' ? (trim((string) ($validated['region'] ?? '')) ?: ($old['region'] ?? 'sa-east-1')) : null,
                'sender'   => trim((string) ($validated['sender'] ?? '')) ?: ($sameProvider ? ($old['sender'] ?? null) : null),
            ];
            $labels = Sms::PROVIDERS[$validated['provider']]['fields'];

            foreach (['key_id', 'secret'] as $field) {
                if (!$config[$field]) {
                    throw ValidationException::withMessages([$field => "Pega el dato «{$labels[$field]}»."]);
                }
            }

            if ($validated['provider'] === 'twilio' && !$config['sender']) {
                throw ValidationException::withMessages(['sender' => 'Pega el número de envío de Twilio o el SID del Messaging Service.']);
            }

            $check = Sms::check($config);
            IntegrationLog::write($tenant->id, 'sms', $validated['provider'], 'test', $check['ok'], $check['message']);

            if (!$check['ok']) {
                throw ValidationException::withMessages(['secret' => $check['message']]);
            }

            $values = [
                'provider'    => $validated['provider'],
                'mode'        => 'production',
                'status'      => 'active',
                'settings'    => json_encode(['key_id' => $config['key_id'], 'region' => $config['region'], 'sender' => $config['sender']]),
                'credentials' => Crypt::encryptString(json_encode(['secret' => $config['secret']])),
            ];
        }

        $row = Sms::integration($tenant->id);
        $row
            ? DB::table('tenant_integrations')->where('id', $row->id)->update($values + ['updated_at' => now()])
            : DB::table('tenant_integrations')->insert($values + ['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'kind' => 'sms', 'created_at' => now(), 'updated_at' => now()]);

        Audit::log($request, 'settings.changed', [
            'tenant' => $tenant->id, 'entity_type' => 'settings', 'entity_label' => 'SMS',
            'before' => ['sms' => isset($old['provider']) ? self::label($old['provider']) : 'Sin conectar'],
            'after'  => ['sms' => self::label($validated['provider'])],
        ]);

        return response()->json($this->payload($tenant));
    }

    public function destroy(Request $request)
    {
        $tenant = $this->tenant($request, 'settings.edit');
        abort_unless(Sms::ready(), 503, self::NOT_READY);
        $old = Sms::config($tenant->id);

        if ($old) {
            DB::table('tenant_integrations')->where('tenant_id', $tenant->id)->where('kind', 'sms')->delete();
            Audit::log($request, 'settings.changed', ['tenant' => $tenant->id, 'entity_type' => 'settings', 'entity_label' => 'SMS', 'before' => ['sms' => self::label($old['provider'])], 'after' => ['sms' => 'Sin conectar']]);
        }

        return response()->json($this->payload($tenant));
    }

    public function test(Request $request)
    {
        $tenant = $this->tenant($request, 'settings.edit');
        Sms::forget();
        $config = Sms::config($tenant->id);

        if (!$config) {
            return response()->json(['ok' => false, 'message' => 'Todavía no hay un proveedor de SMS guardado.']);
        }

        $result = $config['provider'] === 'simulated'
            ? ['ok' => Sms::simulationAllowed(), 'message' => Sms::simulationAllowed() ? 'La simulación responde: los SMS se marcan como enviados sin salir.' : 'La simulación solo existe en las pruebas del sistema.']
            : Sms::check($config);
        IntegrationLog::write($tenant->id, 'sms', $config['provider'], 'test', $result['ok'], $result['message']);

        return response()->json($result);
    }

    private static function label(string $provider): string
    {
        return $provider === 'simulated' ? 'Simulación' : (Sms::PROVIDERS[$provider]['label'] ?? $provider);
    }

    public function bounces(Request $request)
    {
        $tenant = $this->tenant($request, 'settings.view');

        return response()->json(['ready' => true, 'url' => EmailBounces::url($tenant->id), 'items' => EmailBounces::list($tenant->id)]);
    }

    public function forgive(Request $request, string $suppression)
    {
        $tenant = $this->tenant($request, 'settings.edit');
        $row = DB::table('email_suppressions')->where('tenant_id', $tenant->id)->where('id', $suppression)->first();
        abort_if($row === null, 404);
        DB::table('email_suppressions')->where('id', $row->id)->delete();
        Audit::log($request, 'settings.changed', ['tenant' => $tenant->id, 'entity_type' => 'settings', 'entity_label' => 'Correos que rebotaron', 'before' => ['rebote' => $row->email], 'after' => ['rebote' => 'Quitado de la lista']]);

        return response()->json(['ready' => true, 'url' => EmailBounces::url($tenant->id), 'items' => EmailBounces::list($tenant->id)]);
    }

    public function webhook(Request $request, string $tenant, string $token)
    {
        if (!Str::isUuid($tenant) || !EmailBounces::valid($tenant, $token) || !DB::table('tenants')->where('id', $tenant)->exists()) {
            return response()->json(['ok' => false], 404);
        }

        $payload = json_decode((string) $request->getContent(), true);
        $payload = is_array($payload) ? $payload : ($request->except('token') ?: null);

        if (!is_array($payload)) {
            return response()->json(['ok' => false], 400);
        }

        $result = Rls::asTenant($tenant, fn () => EmailBounces::handle($tenant, $payload, $request->header('x-amz-sns-message-type')));

        return response()->json(['ok' => true] + $result);
    }
}
