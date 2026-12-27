<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\HealthData;
use App\Support\WebPush;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PushController extends Controller
{
    private function person(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->tenant_id, 403, 'Los avisos en el celular son para el equipo de un negocio.');

        return $user;
    }

    private function support(Request $request): bool
    {
        return str_starts_with((string) ($request->user()?->currentAccessToken()->name ?? ''), ImpersonationController::TOKEN_PREFIX);
    }

    public function show(Request $request)
    {
        $user = $this->person($request);
        $support = $this->support($request);
        $tenant = $user->tenant;
        $sensitive = $tenant instanceof \App\Models\Tenant && HealthData::sensitive($tenant);

        return response()->json([
            'public_key' => $support ? null : WebPush::publicKey(),
            'support'    => $support,
            'devices'    => $support ? [] : DB::table('push_subscriptions')->where('tenant_id', $user->tenant_id)->where('user_id', $user->id)->orderByDesc('created_at')->get()
                ->map(fn ($row) => ['id' => $row->id, 'device' => $row->device ?? 'Dispositivo', 'hash' => $row->endpoint_hash, 'created_at' => Carbon::parse($row->created_at)->toIso8601String()])->values(),
            'offline'    => ['allowed' => !$support, 'default' => !$sensitive, 'sensitive' => $sensitive],
        ]);
    }

    public function store(Request $request)
    {
        $user = $this->person($request);
        abort_if($this->support($request), 403, 'Durante una sesión de soporte no se encienden avisos.');
        $values = $request->validate([
            'endpoint'    => 'required|string|max:1000',
            'keys.p256dh' => 'required|string|max:120',
            'keys.auth'   => 'required|string|max:40',
            'device'      => 'nullable|string|max:120',
        ]);

        if (!WebPush::trusted($values['endpoint']) || !WebPush::validKeys($values['keys']['p256dh'], $values['keys']['auth'])) {
            throw ValidationException::withMessages(['endpoint' => 'Este navegador no permite recibir avisos. Prueba con Chrome, Edge, Firefox o Safari.']);
        }

        WebPush::subscribe($user->tenant_id, $user->id, $values['endpoint'], $values['keys']['p256dh'], $values['keys']['auth'], $values['device'] ?? null);

        return response()->json(['message' => 'Listo: este dispositivo recibirá tus avisos.'], 201);
    }

    public function destroy(Request $request)
    {
        $user = $this->person($request);
        $values = $request->validate(['endpoint' => 'required_without:id|string|max:1000', 'id' => 'nullable|uuid']);

        if (isset($values['endpoint'])) {
            WebPush::forget($user->id, $values['endpoint']);
        } else {
            DB::table('push_subscriptions')->where('tenant_id', $user->tenant_id)->where('user_id', $user->id)->where('id', $values['id'])->delete();
        }

        return response()->json(['message' => 'Ese dispositivo ya no recibirá avisos.']);
    }

    public function test(Request $request)
    {
        $user = $this->person($request);
        $endpoint = $request->validate(['endpoint' => 'required|string|max:1000'])['endpoint'];
        $sent = WebPush::deliver($user->tenant_id, $user->id, 'Aviso de prueba', 'Así te llegarán los avisos de tu negocio.', '/', WebPush::hash($endpoint));

        return $sent > 0
            ? response()->json(['message' => 'Te enviamos un aviso de prueba.'])
            : response()->json(['message' => 'No pudimos enviar el aviso a este dispositivo. Apaga y vuelve a encender los avisos.'], 422);
    }
}
