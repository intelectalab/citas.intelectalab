<?php

namespace App\Support;

use App\Http\Controllers\Api\InventoryController;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class RucLookup
{
    public const KIND = 'ruc';

    public const PROVIDERS = ['apiperu' => 'ApiPeruDev', 'decolecta' => 'Decolecta'];

    public const TEST_RUC = '20131312955';

    public const BAD_DIGIT = 'Revisa el RUC: el último número no coincide con los demás. Puede que se haya escrito mal un número.';

    public const NOT_FOUND = 'Este RUC no existe en SUNAT. Pídele a tu cliente que lo confirme.';

    public static function config(): ?array
    {
        $row = DB::table('platform_integrations')->where('kind', self::KIND)->where('status', 'active')->first();

        if (!$row || !$row->credentials || !isset(self::PROVIDERS[$row->provider])) {
            return null;
        }

        try {
            $secret = json_decode(Crypt::decryptString($row->credentials), true) ?: [];
        } catch (\Throwable) {
            return null;
        }

        return filled($secret['token'] ?? null) ? ['provider' => $row->provider, 'token' => $secret['token']] : null;
    }

    public static function find(string $ruc): array
    {
        $config = self::config();

        if (!$config) {
            return ['state' => 'off'];
        }

        $key = "ruc:{$ruc}";

        if ($saved = Cache::get($key)) {
            return $saved;
        }

        $result = self::ask($config, $ruc);

        if ($result['state'] === 'unavailable') {
            if (Cache::add('ruc:failure', true, now()->addMinutes(10))) {
                IntegrationLog::write(null, self::KIND, $config['provider'], 'lookup', false, $result['message'] . ' Las facturas siguen saliendo sin esa consulta.');
            }

            return $result;
        }

        Cache::put($key, $result, $result['state'] === 'found' ? now()->addDay() : now()->addMinutes(10));

        return $result;
    }

    public static function ask(array $config, string $ruc): array
    {
        $label = self::PROVIDERS[$config['provider']];
        $http = Http::withToken($config['token'])->acceptJson()->connectTimeout(4)->timeout(7);

        try {
            $response = $config['provider'] === 'apiperu'
                ? $http->asJson()->post('https://api.apiperu.dev/ruc', ['ruc' => $ruc])
                : $http->get('https://api.decolecta.com/v1/sunat/ruc', ['numero' => $ruc]);
        } catch (\Throwable) {
            return ['state' => 'unavailable', 'message' => "{$label} no respondió."];
        }

        return self::read($config['provider'], $label, $ruc, $response);
    }

    private static function read(string $provider, string $label, string $ruc, Response $response): array
    {
        $body = (array) $response->json();
        $data = $provider === 'apiperu' ? (array) ($body['data'] ?? []) : $body;
        $name = trim((string) ($data['nombre_o_razon_social'] ?? $data['razon_social'] ?? ''));
        $number = (string) ($data['ruc'] ?? $data['numero_documento'] ?? '');

        if ($response->successful() && $name !== '' && $number === $ruc) {
            $address = trim((string) ($data['direccion'] ?? ''), " -\t\r\n");
            $place = $address === '' ? '' : implode(' - ', array_filter(array_map(fn ($key) => trim((string) ($data[$key] ?? ''), " -\t\r\n"), ['distrito', 'provincia', 'departamento'])));

            return [
                'state'     => 'found',
                'name'      => mb_substr($name, 0, 255),
                'address'   => $address === '' ? null : mb_substr($address . ($place !== '' ? " - {$place}" : ''), 0, 255),
                'status'    => mb_strtoupper(trim((string) ($data['estado'] ?? ''))) ?: null,
                'condition' => mb_strtoupper(trim((string) ($data['condicion'] ?? ''))) ?: null,
            ];
        }

        $missing = $provider === 'apiperu'
            ? ($body['code'] ?? null) === 'document_not_found'
            : $response->status() === 422 && str_contains(mb_strtolower((string) ($body['message'] ?? '')), 'ruc no valido');

        if ($missing) {
            return ['state' => 'not_found'];
        }

        return ['state' => 'unavailable', 'message' => match (true) {
            in_array($response->status(), [401, 403], true) => "{$label} no aceptó el token.",
            $response->status() === 429                     => "{$label} dice que se acabaron las consultas del plan.",
            default                                         => "{$label} no dio una respuesta válida ({$response->status()}).",
        }];
    }

    public static function warning(array $result): ?string
    {
        if ($result['state'] !== 'found') {
            return null;
        }

        $notes = array_filter([
            $result['status'] && $result['status'] !== 'ACTIVO' ? "estado {$result['status']}" : null,
            $result['condition'] && $result['condition'] !== 'HABIDO' ? "condición {$result['condition']}" : null,
        ]);

        return $notes ? 'SUNAT lo tiene con ' . implode(' y ', $notes) . '. Puedes emitir la factura, pero avísale a tu cliente: quizá no pueda usarla para sus impuestos.' : null;
    }

    public static function assertUsable(string $ruc): void
    {
        if (!InventoryController::validRuc($ruc)) {
            throw ValidationException::withMessages(['ruc' => self::BAD_DIGIT]);
        }

        if (self::find($ruc)['state'] === 'not_found') {
            throw ValidationException::withMessages(['ruc' => self::NOT_FOUND]);
        }
    }
}
