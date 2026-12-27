<?php

use App\Models\PlatformSetting;
use App\Models\User;
use App\Support\HomePage;
use App\Support\PlatformLook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->admin = User::forceCreate([
        'id' => (string) Str::uuid(), 'first_name' => 'Admin', 'last_name' => 'Portada', 'email' => 'portada.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
    $this->home = fn () => $this->as($this->admin)->getJson('/api/admin/site/home')->assertOk()->json();
    $this->guardar = fn (array $cambios) => $this->as($this->admin)->putJson('/api/admin/site/home', $cambios + ($this->home)()['values']);
    $this->publicar = fn () => $this->as($this->admin)->postJson('/api/admin/site/home/publish');
    $this->sitio = fn () => $this->getJson('/api/web/site')->assertOk()->json('site');
});

it('la portada nace con sus textos nuevos y todas sus secciones en orden', function () {
    $site = ($this->sitio)();

    expect($site['landing']['title'])->toBe('Tú atiendes. Tu agenda se llena sola.')
        ->and($site['landing']['secondary_button'])->toBe('Pedir una demostración')
        ->and(array_column($site['home']['sections'], 'id'))->toBe(array_keys(HomePage::SECTIONS))
        ->and($site['home']['big_rubros'])->toBe(['salon', 'barber', 'dental', 'vet'])
        ->and($site['home']['texts']['blog']['title'])->toBe('Ideas para llenar tu agenda');
});

it('ocultar, ordenar y cambiar textos solo se ve después de publicar', function () {
    $sections = ($this->home)()['values']['sections'];
    $moved = array_merge([['id' => 'preguntas', 'on' => true]], array_values(array_filter($sections, fn ($s) => $s['id'] !== 'preguntas')));
    $moved = array_map(fn ($s) => $s['id'] === 'agenda' ? ['id' => 'agenda', 'on' => false] : $s, $moved);
    $values = ($this->home)()['values'];
    ($this->guardar)(['sections' => $moved, 'landing' => ['title' => 'Título en borrador'] + $values['landing']])->assertOk()->assertJsonPath('has_draft', true);

    expect(($this->sitio)()['landing']['title'])->toBe('Tú atiendes. Tu agenda se llena sola.');

    ($this->publicar)()->assertOk()->assertJsonPath('has_draft', false);
    $site = ($this->sitio)();
    expect($site['landing']['title'])->toBe('Título en borrador')
        ->and($site['home']['sections'][0]['id'])->toBe('preguntas')
        ->and(collect($site['home']['sections'])->firstWhere('id', 'agenda')['on'])->toBeFalse()
        ->and(DB::table('audit_events')->where('action', 'web.home_published')->count())->toBe(1);

    ($this->publicar)()->assertUnprocessable();
});

it('volver a una versión restaura todo, también las preguntas y los testimonios', function () {
    PlatformSetting::put(['site' => ['faq' => [['q' => 'Antes', 'a' => 'Sí']], 'testimonials' => [['text' => 'Bien', 'name' => 'Rosa', 'business' => null, 'rubro' => null, 'result' => null]]]]);
    $before = ($this->sitio)();
    $values = ($this->home)()['values'];
    ($this->guardar)(['landing' => ['title' => 'Otro título'] + $values['landing'], 'pricing_title' => 'Otros precios'])->assertOk();
    ($this->publicar)()->assertOk();
    PlatformSetting::put(['site' => ['faq' => [], 'testimonials' => []] + PlatformSetting::value('site')]);

    $versions = ($this->home)()['versions'];
    expect($versions)->toHaveCount(2)->and($versions[1]['note'])->toBe('Como estaba antes de publicar');
    $this->as($this->admin)->postJson("/api/admin/site/home/versions/{$versions[1]['id']}/restore")->assertOk();

    $after = ($this->sitio)();
    expect($after['landing'])->toEqual($before['landing'])->and($after['texts'])->toBe($before['texts'])->and($after['faq'])->toBe($before['faq'])
        ->and($after['content'])->toEqual($before['content'])->and($after['home'])->toEqual($before['home']);
    $this->as($this->admin)->postJson('/api/admin/site/home/versions/' . Str::uuid() . '/restore')->assertNotFound();
});

it('guarda solo las últimas 10 versiones y marca la que está puesta', function () {
    foreach (range(1, 12) as $n) {
        ($this->guardar)(['pricing_title' => "Precios {$n}"])->assertOk();
        ($this->publicar)()->assertOk();
    }

    $versions = ($this->home)()['versions'];
    expect($versions)->toHaveCount(10)->and($versions[0]['current'])->toBeTrue()->and(array_filter(array_column($versions, 'current')))->toHaveCount(1);
});

it('un id desconocido se ignora y una sección nueva sale en su lugar original', function () {
    $ids = array_column(HomePage::sections([['id' => 'inventada', 'on' => true], ['id' => 'demo', 'on' => false], ['id' => 'rubros', 'on' => true], ['id' => 'funciones', 'on' => true]]), 'id');

    expect($ids)->not->toContain('inventada')->toHaveCount(13)
        ->and($ids[0])->toBe('demo')->and(array_slice($ids, 1, 4))->toBe(['rubros', 'agenda', 'funciones', 'propia']);
});

it('avisa qué secciones no tienen contenido', function () {
    $filled = collect(($this->home)()['sections'])->pluck('filled', 'id');
    expect($filled['testimonials'])->toBeFalse()->and($filled['results'])->toBeFalse()->and($filled['blog'])->toBeFalse()->and($filled['planes'])->toBeTrue();
});

it('la vista previa muestra el borrador una hora y nadie más lo ve', function () {
    $values = ($this->home)()['values'];
    ($this->guardar)(['landing' => ['title' => 'Solo en borrador'] + $values['landing']])->assertOk();
    $token = ($this->home)()['token'];

    $this->getJson("/api/web/preview/{$token}")->assertOk()->assertJsonPath('data.site.landing.title', 'Solo en borrador')->assertHeader('Cache-Control', 'no-store, private');
    expect(($this->sitio)()['landing']['title'])->not->toBe('Solo en borrador');
    $this->getJson('/api/web/preview/' . strrev($token))->assertStatus(410);
    $this->travel(61)->minutes();
    $this->getJson("/api/web/preview/{$token}")->assertStatus(410);
});

it('respeta los topes de letras y pide el texto de la promoción encendida', function () {
    $values = ($this->home)()['values'];
    ($this->guardar)(['landing' => ['title' => str_repeat('a', 121)] + $values['landing']])->assertUnprocessable()->assertJsonValidationErrors('landing.title');
    ($this->guardar)(['promo_enabled' => true, 'promo_text' => ''])->assertUnprocessable()->assertJsonValidationErrors('promo_text');
    ($this->guardar)(['big_rubros' => ['salon', 'barber', 'dental', 'vet', 'nails']])->assertUnprocessable()->assertJsonValidationErrors('big_rubros');
});

it('descartar el borrador deja todo como está publicado', function () {
    ($this->guardar)(['pricing_title' => 'No va'])->assertOk();
    $this->as($this->admin)->deleteJson('/api/admin/site/home')->assertOk()->assertJsonPath('has_draft', false)->assertJsonPath('values.pricing_title', 'Paga por el tamaño que tiene tu negocio hoy');
});

it('solo entra el administrador de la plataforma', function () {
    $co = $this->company();
    $this->as($co->owner)->getJson('/api/admin/site/home')->assertForbidden();
    $this->as($co->owner)->postJson('/api/admin/site/home/publish')->assertForbidden();
    $this->as($co->owner)->putJson('/api/admin/site/demo', [])->assertForbidden();
});

it('la página de demostración entrega sus días, horarios y textos editables', function () {
    $demo = $this->getJson('/api/web/demo')->assertOk()->json();
    expect($demo['days'])->toHaveCount(4)->and($demo['page']['text'])->toContain('20 minutos')->and($demo['page']['title'])->toContain('CitasPro360')->and(array_column($demo['days'][0]['slots'], 'value'))->toContain('morning');

    $values = $this->as($this->admin)->getJson('/api/admin/site/demo')->assertOk()->json('values');
    $this->putJson('/api/admin/site/demo', ['minutes' => 30, 'slots' => ['morning' => ['from' => '10:00', 'to' => '11:30'], 'noon' => ['from' => '12:00', 'to' => '14:00'], 'afternoon' => ['from' => '16:00', 'to' => '18:00']]] + $values)->assertOk();
    expect($this->getJson('/api/web/demo')->json('page.text'))->toContain('30 minutos')->and($this->getJson('/api/web/demo')->json('days.0.slots.0.label'))->toBe('10 a 11:30');

    $this->as($this->admin)->deleteJson('/api/admin/site/demo')->assertOk()->assertJsonPath('values.minutes', 20);
});

it('cada rubro lleva su frase y su nombre propio, y se cambian desde la consola', function () {
    $types = collect($this->getJson('/api/web/site')->json('business_types'))->keyBy('slug');
    expect($types)->toHaveCount(16);
    $types->each(fn ($type) => expect(mb_strlen($type['tagline']))->toBeLessThanOrEqual(45)->and($type['own_name'])->toStartWith('tu '));
    expect($types['nails']['own_name'])->toBe('tu estudio de uñas')->and($types['vet']['examples'])->toHaveCount(3);

    $this->as($this->admin)->putJson('/api/admin/web/rubros/nails/sign', ['tagline' => 'Uñas a tu manera', 'own_name' => null])->assertOk()->assertJsonPath('rubro.tagline', 'Uñas a tu manera')->assertJsonPath('rubro.own_name', 'tu estudio de uñas');
    $this->putJson('/api/admin/web/rubros/nails/sign', ['tagline' => str_repeat('a', 46)])->assertUnprocessable();
});

it('el ingreso y el registro tienen su foto cambiable', function () {
    $images = $this->getJson('/api/web/site')->json('images');
    expect($images['ingreso']['url'])->toContain('/sitio/')->and($images['registro']['url'])->toContain('/sitio/')
        ->and(PlatformLook::publicPayload()['look']['login']['photo_url'])->toBe($images['ingreso']['url'])
        ->and(PlatformLook::section('login')['background'])->toBe('image');
});

it('la migración olvida solo los textos de fábrica anteriores y se puede deshacer', function () {
    $migration = require database_path('migrations/2026_12_26_0701_01_portada_editable_y_blog.php');
    $migration->down();
    expect(Schema::hasTable('site_home_versions'))->toBeFalse()->and(Schema::hasColumn('business_types', 'tagline'))->toBeFalse();

    PlatformSetting::updateOrCreate(['key' => 'look.landing'], ['value' => ['title' => 'Mi título propio', 'primary_button' => 'Ver planes']]);
    $migration->up();
    $landing = PlatformLook::section('landing');
    expect($landing['title'])->toBe('Mi título propio')->and($landing['primary_button'])->toBe('Empieza gratis')->and(Schema::hasTable('site_home_versions'))->toBeTrue();
});
