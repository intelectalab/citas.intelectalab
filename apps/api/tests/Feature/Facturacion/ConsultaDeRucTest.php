<?php

use App\Models\User;
use App\Support\IntegrationStatus;
use App\Support\RucLookup;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

const RUC_BUENO = '20123456786';

function rucAdmin(): User
{
    return User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Gerente', 'last_name' => 'Plataforma', 'email' => 'copia.' . Str::lower(Str::random(5)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

beforeEach(function () {
    Cache::flush();
    $this->co = $this->company();
    $this->admin = rucAdmin();
    $this->datos = ['estado' => 'ACTIVO', 'condicion' => 'HABIDO'];
    $this->falla = null;
    Http::fake(function (Request $request) {
        if ($this->falla) {
            return Http::response(...$this->falla);
        }

        if (str_contains($request->url(), 'decolecta')) {
            return Http::response(['razon_social' => 'CLIENTE SAC', 'numero_documento' => $request->data()['numero'], 'direccion' => 'AV. SOL 123 ', 'distrito' => 'LIMA', 'provincia' => 'LIMA', 'departamento' => 'LIMA'] + $this->datos);
        }

        return Http::response(['success' => true, 'code' => 'found', 'data' => ['ruc' => $request->data()['ruc'], 'nombre_o_razon_social' => 'CLIENTE SAC', 'direccion' => 'AV. SOL 123', 'departamento' => 'LIMA'] + $this->datos]);
    });
    $this->conectar = fn (string $provider = 'apiperu') => $this->as($this->admin)->putJson('/api/admin/integrations/ruc', ['provider' => $provider, 'token' => 'token-ruc-4321']);
    $this->consultar = fn (string $ruc = RUC_BUENO) => $this->as($this->co->owner)->getJson("/api/ruc/{$ruc}")->assertOk();
    $this->cobrar = function (string $ruc = RUC_BUENO) {
        $this->openCash($this->co);
        $servicio = $this->servicePriced($this->co->tenant, 118, 'Limpieza');
        $venta = $this->sell($this->co, [['type' => 'service', 'id' => $servicio->id]]);

        return $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => 118, 'doc_type' => 'factura', 'ruc' => $ruc, 'business_name' => 'Cliente SAC']);
    };
});

it('sin token no llama a nadie, pero igual avisa y bloquea un RUC mal escrito', function () {
    ($this->consultar)()->assertJsonPath('state', 'off');
    ($this->consultar)('20123456789')->assertJsonPath('state', 'invalid');
    ($this->cobrar)('20123456789')->assertStatus(422)->assertJsonValidationErrors('ruc');
    Http::assertNothingSent();
});

it('guarda el token cifrado después de probarlo y cambia de servicio sin dejar dos', function (string $provider) {
    $json = ($this->conectar)($provider)->assertOk()->assertJsonPath('ruc.on', true)->assertJsonPath('ruc.token_saved', '••••••••4321')->json();
    $this->assertContrato($this->as($this->admin)->getJson('/api/admin/integrations')->json(), 'plataforma', 'PlatformIntegrations');
    expect(DB::table('platform_integrations')->where('kind', 'ruc')->value('credentials'))->not->toContain('token-ruc')
        ->and($json['message'])->toContain('CLIENTE SAC')
        ->and(collect(IntegrationStatus::platform())->firstWhere('key', 'ruc')['state'])->toBe('on');

    $datos = ($this->consultar)()->assertJsonPath('state', 'found')->assertJsonPath('name', 'CLIENTE SAC')->assertJsonPath('message', null)->json();
    $this->assertContrato($datos, 'ventas', 'RucLookup');
    expect($datos['address'])->toStartWith('AV. SOL 123 - ');

    ($this->conectar)($provider === 'apiperu' ? 'decolecta' : 'apiperu')->assertOk();
    expect(DB::table('platform_integrations')->where('kind', 'ruc')->count())->toBe(1);
    $this->as($this->admin)->deleteJson('/api/admin/integrations/ruc')->assertOk()->assertJsonPath('ruc.on', false);
})->with(['apiperu', 'decolecta']);

it('un token que el servicio no acepta no se guarda', function () {
    $this->falla = [[], 401];
    ($this->conectar)()->assertStatus(422)->assertJsonValidationErrors('token');
    expect(RucLookup::config())->toBeNull();
});

it('un RUC que no existe en SUNAT no deja emitir la factura', function () {
    ($this->conectar)()->assertOk();
    $this->falla = [['success' => false, 'code' => 'document_not_found', 'message' => 'El RUC no existe'], 404];

    ($this->consultar)()->assertJsonPath('state', 'not_found');
    ($this->cobrar)()->assertStatus(422)->assertJsonValidationErrors('ruc');
    expect(DB::table('invoices')->count())->toBe(0);
});

it('si el servicio se cae o se acaban las consultas, la factura sale igual y queda anotado', function () {
    ($this->conectar)()->assertOk();
    $this->falla = [[], 429];

    ($this->cobrar)()->assertOk();
    expect(DB::table('invoices')->where('doc_type', 'factura')->count())->toBe(1)
        ->and(DB::table('platform_integration_logs')->where('kind', 'ruc')->where('ok', false)->count())->toBe(1);
});

it('un RUC de baja o no habido solo avisa', function () {
    ($this->conectar)()->assertOk();
    $this->datos = ['estado' => 'BAJA DE OFICIO', 'condicion' => 'NO HABIDO'];

    expect(($this->consultar)()->json('message'))->toContain('BAJA DE OFICIO')->toContain('NO HABIDO');
    ($this->cobrar)()->assertOk();
});

it('la consulta se guarda un día y solo la ve quien puede cobrar', function () {
    ($this->conectar)()->assertOk();
    ($this->consultar)();
    ($this->consultar)();
    Http::assertSentCount(2);

    $this->as($this->co->owner)->putJson('/api/admin/integrations/ruc', ['provider' => 'apiperu', 'token' => 'x'])->assertForbidden();
});
