<?php

use App\Models\PlatformSetting;
use App\Models\User;
use App\Support\PlanConversion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

function sitioAdmin(): User
{
    return User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Admin', 'last_name' => 'Sitio', 'email' => 'sitio.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

function fichaDesde($test, array $server, array $headers = [])
{
    TestCase::forgetCaches();

    return $test->withServerVariables($server)->getJson('/api/public/marketplace/listings/no-existe', $headers);
}

function primerPago(object $co, array $values = []): string
{
    $id = (string) Str::uuid();
    $subscription = DB::table('subscriptions')->where('tenant_id', $co->tenant->id)->first();
    DB::table('plan_payments')->insert($values + [
        'id' => $id, 'tenant_id' => $co->tenant->id, 'subscription_id' => $subscription->id, 'plan_id' => $subscription->plan_id, 'billing_cycle' => 'monthly',
        'kind' => 'link', 'status' => 'paid', 'amount' => 299, 'currency' => 'PEN', 'provider' => 'culqi', 'paid_at' => now()->utc(), 'created_at' => now()->utc(), 'updated_at' => now()->utc(),
    ]);

    return $id;
}

describe('Cupo de consultas por visitante', function () {
    beforeEach(function () {
        $this->web = ['REMOTE_ADDR' => '203.0.113.10', 'SERVER_ADDR' => '203.0.113.10'];
    });

    it('cada visitante que llega por la web tiene su propio cupo', function () {
        for ($i = 0; $i < 90; $i++) {
            fichaDesde($this, $this->web, ['X-Visitor-Ip' => '198.51.100.1'])->assertNotFound();
        }

        fichaDesde($this, $this->web, ['X-Visitor-Ip' => '198.51.100.1'])->assertStatus(429);
        fichaDesde($this, $this->web, ['X-Visitor-Ip' => '198.51.100.2'])->assertNotFound();
        fichaDesde($this, $this->web, ['X-Visitor-Ip' => '2001:db8::7'])->assertNotFound();
    });

    it('un visitante no salta el límite escribiendo otra dirección', function () {
        $direct = ['REMOTE_ADDR' => '198.51.100.9', 'SERVER_ADDR' => '203.0.113.10'];

        for ($i = 0; $i < 90; $i++) {
            fichaDesde($this, $direct, ['X-Visitor-Ip' => "192.0.2.{$i}"])->assertNotFound();
        }

        fichaDesde($this, $direct, ['X-Visitor-Ip' => '192.0.2.200'])->assertStatus(429);
        fichaDesde($this, $direct, ['X-Forwarded-For' => '192.0.2.201'])->assertStatus(429);
        fichaDesde($this, $this->web, ['X-Visitor-Ip' => '198.51.100.9'])->assertStatus(429);
    });

    it('no se fía si hay otro intermediario delante o si la dirección no es válida', function () {
        $request = fn (array $server, array $headers) => tap(\Illuminate\Http\Request::create('/api', 'GET', [], [], [], $server), fn ($r) => $r->headers->add($headers));

        expect(\App\Support\VisitorIp::of($request($this->web, ['X-Visitor-Ip' => '198.51.100.3'])))->toBe('198.51.100.3')
            ->and(\App\Support\VisitorIp::of($request($this->web, ['X-Visitor-Ip' => '198.51.100.3', 'X-Forwarded-For' => '198.51.100.4'])))->toBe('203.0.113.10')
            ->and(\App\Support\VisitorIp::of($request($this->web, ['X-Visitor-Ip' => 'cualquier-cosa'])))->toBe('203.0.113.10')
            ->and(\App\Support\VisitorIp::of($request(['REMOTE_ADDR' => '198.51.100.9', 'SERVER_ADDR' => ''], ['X-Visitor-Ip' => '198.51.100.3'])))->toBe('198.51.100.9');
    });
});

describe('Portada en buscadores', function () {
    it('nace visible, sin redes ni otra dirección principal', function () {
        $site = $this->getJson('/api/web/site')->assertOk()->json('site');

        expect($site['noindex'])->toBeFalse()->and($site['canonical'])->toBeNull()->and($site['socials'])->toBe([])->and($site['legal_address'])->toBeNull();
    });

    it('la dirección principal, el no mostrar y las redes se guardan y solo sale lo que está lleno', function () {
        PlatformSetting::put(['legal_address' => 'Av. Larco 123, Miraflores, Lima']);
        $this->as(sitioAdmin());
        $values = $this->getJson('/api/admin/web/settings')->assertOk()->json('values');

        $this->putJson('/api/admin/web/settings', ['canonical' => 'https://www.citaspro360.com/', 'noindex' => true, 'socials' => ['facebook' => 'https://www.facebook.com/citaspro360', 'instagram' => '']] + $values)
            ->assertOk()->assertJsonPath('values.canonical', 'https://www.citaspro360.com')->assertJsonPath('values.socials.instagram', null)->assertJsonPath('values.socials.x', null);

        $site = $this->getJson('/api/web/site')->json('site');
        expect($site['canonical'])->toBe('https://www.citaspro360.com')
            ->and($site['noindex'])->toBeTrue()
            ->and($site['socials'])->toBe(['https://www.facebook.com/citaspro360'])
            ->and($site['legal_address'])->toBe('Av. Larco 123, Miraflores, Lima')
            ->and(DB::table('audit_events')->where('action', 'web.settings_changed')->latest('created_at')->value('after_data'))->toContain('noindex');
    });

    it('rechaza direcciones y redes que no corresponden', function (array $bad, string $field) {
        $this->as(sitioAdmin());
        $values = $this->getJson('/api/admin/web/settings')->json('values');
        $this->putJson('/api/admin/web/settings', $bad + $values)->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'sin https'          => [['canonical' => 'http://citaspro360.com'], 'canonical'],
        'no es dirección'    => [['canonical' => 'citaspro360'], 'canonical'],
        'red equivocada'     => [['socials' => ['facebook' => 'https://www.instagram.com/citaspro360']], 'socials.facebook'],
        'dominio parecido'   => [['socials' => ['x' => 'https://notx.com/citaspro360']], 'socials.x'],
        'red sin https'      => [['socials' => ['tiktok' => 'http://www.tiktok.com/@citaspro360']], 'socials.tiktok'],
        'red desconocida'    => [['socials' => ['otra' => 'https://otra.com']], 'socials'],
    ]);
});

describe('Medición del primer pago del plan', function () {
    beforeEach(function () {
        PlatformSetting::put(['site' => ['ga4_id' => 'G-AB12CD34EF']]);
    });

    it('se entrega una sola vez, sin datos de la empresa ni de la persona', function () {
        $co = $this->company();
        $id = primerPago($co, ['meta' => json_encode(['label' => 'algo'])]);

        $data = $this->as($co->owner)->postJson('/api/billing/conversion')->assertOk()->json();
        $this->assertContrato($data, 'facturacion', 'PlanConversionPayload');
        expect($data['conversion'])->toBe([
            'analytics' => ['ga4_id' => 'G-AB12CD34EF', 'meta_pixel_id' => null], 'transaction_id' => $id, 'value' => 299, 'currency' => 'PEN', 'plan' => $data['conversion']['plan'], 'billing_cycle' => 'monthly',
        ])->and($data['conversion']['plan'])->not->toBeEmpty()
            ->and(json_decode(DB::table('plan_payments')->where('id', $id)->value('meta'), true)['label'])->toBe('algo');

        $again = $this->as($co->owner)->postJson('/api/billing/conversion')->assertOk()->json('conversion');
        expect($again['transaction_id'])->toBe($id);

        $this->travel(11)->minutes();
        $this->as($co->owner)->postJson('/api/billing/conversion')->assertOk()->assertExactJson(['conversion' => null]);
    });

    it('no cuenta renovaciones, simulaciones, tarjetas guardadas, complementos ni pagos viejos', function (array $row, bool $second = false) {
        $co = $this->company();
        primerPago($co, $row);

        if ($second) {
            primerPago($co);
        }

        $this->as($co->owner)->postJson('/api/billing/conversion')->assertOk()->assertExactJson(['conversion' => null]);
    })->with([
        'simulado'    => fn () => [['provider' => 'simulated']],
        'tarjeta'     => fn () => [['kind' => 'card']],
        'complemento' => fn () => [['meta' => json_encode(['addon_id' => 'x'])]],
        'pendiente'   => fn () => [['status' => 'pending', 'paid_at' => null]],
        'viejo'       => fn () => [['paid_at' => now()->subDays(40)->utc()]],
        'renovación'  => fn () => [['paid_at' => now()->subDays(40)->utc()], true],
    ]);

    it('no se entrega si no hay medición configurada ni a quien no maneja el plan', function () {
        $co = $this->company();
        primerPago($co);
        $staff = $this->staff($co, 'reception', $co->branch, 'Recepción');
        $this->as($staff)->postJson('/api/billing/conversion')->assertOk()->assertExactJson(['conversion' => null]);

        PlatformSetting::put(['site' => []]);
        expect(PlanConversion::claim($co->tenant->id))->toBeNull();
        PlatformSetting::put(['site' => ['ga4_id' => 'G-AB12CD34EF']]);
        expect(PlanConversion::claim($co->tenant->id))->not->toBeNull();
    });
});
