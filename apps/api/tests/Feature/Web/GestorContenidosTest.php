<?php

use App\Models\User;
use Illuminate\Support\Str;

function cmsAdmin(): User
{
    return User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Admin', 'last_name' => 'Contenidos', 'email' => 'contenidos.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

function cmsTicketData(string $ticket, string $secret): ?array
{
    [$body, $mac] = explode('.', $ticket);
    $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $body, $secret, true)), '+/', '-_'), '=');

    return hash_equals($expected, $mac) ? json_decode(base64_decode(strtr($body, '-_', '+/')), true) : null;
}

const CMS_TEST_SECRET = 'clave-de-prueba-del-gestor-de-contenidos-1234567890';

describe('gestor de contenidos del sitio', function () {
    it('sin clave configurada no da pases y la consola sigue con sus editores', function () {
        config(['services.cms.secret' => null]);
        $admin = cmsAdmin();

        $this->as($admin)->postJson('/api/admin/cms/ticket')->assertNotFound();
        $this->as($admin)->getJson('/api/admin/web/settings')->assertOk()->assertJsonPath('cms_enabled', false);
        $this->as($admin)->getJson('/api/admin/personalization')->assertOk()->assertJsonPath('cms_enabled', false);
    });

    it('da al administrador un pase firmado de un minuto con su correo y lo deja en la auditoría', function () {
        config(['services.cms.secret' => CMS_TEST_SECRET]);
        $admin = cmsAdmin();

        $res = $this->as($admin)->postJson('/api/admin/cms/ticket')->assertOk()->assertJsonPath('url', '/cms/entrar');
        $data = cmsTicketData($res->json('ticket'), CMS_TEST_SECRET);

        expect($data)->not->toBeNull()
            ->and($data['email'])->toBe(mb_strtolower($admin->email))
            ->and($data['exp'])->toBeGreaterThan(time())->toBeLessThanOrEqual(time() + 60);
        expect(cmsTicketData($res->json('ticket'), 'otra-clave-cualquiera-de-32-caracteres-o-mas'))->toBeNull();
        $this->assertDatabaseHas('audit_events', ['action' => 'platform.cms_entered', 'entity_label' => $admin->email]);
        $this->as($admin)->getJson('/api/admin/web/settings')->assertJsonPath('cms_enabled', true);
    });

    it('no da pases a quien no es de la plataforma', function () {
        config(['services.cms.secret' => CMS_TEST_SECRET]);
        $company = $this->company();
        $owner = $this->staff($company, 'manager');

        $this->as($owner)->postJson('/api/admin/cms/ticket')->assertForbidden();
    });

    it('no da pases sin iniciar sesión', function () {
        config(['services.cms.secret' => CMS_TEST_SECRET]);

        $this->postJson('/api/admin/cms/ticket')->assertUnauthorized();
    });

    it('entrega el contenido actual solo con la clave correcta', function () {
        config(['services.cms.secret' => CMS_TEST_SECRET]);

        $this->getJson('/api/web/cms-export')->assertNotFound();
        $this->getJson('/api/web/cms-export', ['X-Cms-Key' => 'equivocada'])->assertNotFound();

        $res = $this->getJson('/api/web/cms-export', ['X-Cms-Key' => CMS_TEST_SECRET])->assertOk();
        expect($res->json('landing.title'))->toBeString()->not->toBe('')
            ->and($res->json('landing'))->toHaveKeys(['tag', 'description', 'cards', 'faq', 'testimonials', 'meta', 'partners', 'video'])
            ->and($res->json('rubros'))->toBeArray()
            ->and($res->json())->not->toHaveKey('posts');

        $rubro = collect($res->json('rubros'))->first();
        if ($rubro) {
            expect($rubro)->toHaveKeys(['rubro', 'name', 'h1', 'sub', 'pains', 'feats', 'faq']);
        }
    });
});
