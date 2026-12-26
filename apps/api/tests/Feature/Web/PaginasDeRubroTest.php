<?php

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->admin = User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Admin', 'last_name' => 'Rubros', 'email' => 'rubros.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
    $this->guardar = function (array $cambios, string $slug = 'salon') {
        $values = $this->as($this->admin)->getJson("/api/admin/web/rubros/{$slug}")->assertOk()->json('values');

        return $this->as($this->admin)->putJson("/api/admin/web/rubros/{$slug}", $cambios + $values);
    };
    $this->pagina = fn (string $slug = 'salon') => $this->getJson("/api/web/rubros/{$slug}")->assertOk()->json('business_type');
});

it('los textos de la página de un rubro se cambian desde la consola sin tocar los demás', function () {
    $barberia = ($this->pagina)('barber')['content'];
    ($this->guardar)(['h1' => 'Tu salón, <b>sin cuaderno</b>', 'feats' => [], 'faq' => [['q' => '¿Sirve para spa?', 'a' => 'Sí.']]])->assertOk()->assertJsonPath('rubro.edited', true);

    $content = ($this->pagina)()['content'];
    expect($content['h1'])->toBe('Tu salón, sin cuaderno')
        ->and($content['feats'])->toBe([])
        ->and($content['pains'])->not->toBeEmpty()
        ->and($content['faq'])->toEqual([['q' => '¿Sirve para spa?', 'a' => 'Sí.']])
        ->and(($this->pagina)('barber')['content'])->toBe($barberia)
        ->and(DB::table('audit_events')->where('action', 'web.rubro_updated')->count())->toBe(1);
});

it('volver a los textos originales conserva los datos para buscadores', function () {
    $original = ($this->pagina)()['content'];
    ($this->guardar)(['h1' => 'Otro', 'seo_title' => 'Programa para salones'])->assertOk();
    $this->as($this->admin)->deleteJson('/api/admin/web/rubros/salon/texts')->assertOk()->assertJsonPath('rubro.edited', false);

    expect(($this->pagina)()['content'])->toBe($original)->and(($this->pagina)()['seo']['title'])->toBe('Programa para salones');
});

it('guardar solo los datos para buscadores no marca los textos como editados', function () {
    ($this->guardar)(['seo_description' => 'Agenda para salones en Perú.'])->assertOk()->assertJsonPath('rubro.edited', false);
    expect(($this->pagina)()['seo']['description'])->toBe('Agenda para salones en Perú.');
});

it('sin datos propios usa un título y una descripción armados con el rubro', function () {
    $seo = ($this->pagina)('dental')['seo'];
    expect($seo['title'])->toContain('pacientes')->and(mb_strlen($seo['description']))->toBeLessThanOrEqual(160)->and($seo['noindex'])->toBeFalse();
});

it('una página fuera de Google o con otra dirección oficial sale del mapa del sitio', function () {
    $slugs = fn () => collect($this->getJson('/api/web/sitemap')->assertOk()->json('business_types'))->pluck('slug');
    expect($slugs())->toContain('salon');

    ($this->guardar)(['noindex' => true])->assertOk();
    expect($slugs())->not->toContain('salon')->toContain('barber');

    ($this->guardar)(['noindex' => false, 'canonical' => 'https://otro.pe/salones'])->assertOk();
    expect($slugs())->not->toContain('salon');

    ($this->guardar)(['canonical' => null])->assertOk();
    expect($slugs())->toContain('salon');
});

it('un rubro sin textos propios se puede escribir desde cero', function () {
    $id = DB::table('business_types')->where('slug', 'salon')->value('id');
    DB::table('business_types')->where('id', $id)->update(['slug' => 'rubro_nuevo']);

    expect(($this->pagina)('rubro_nuevo')['content'])->toBeNull();
    ($this->guardar)(['h1' => 'Para tu negocio'], 'rubro_nuevo')->assertOk();
    expect(($this->pagina)('rubro_nuevo')['content']['h1'])->toBe('Para tu negocio');
});

it('la imagen se sube, se ve en público y se quita', function () {
    Storage::fake(config('filesystems.default'));
    $subir = fn (int $w, int $h) => $this->as($this->admin)->post('/api/admin/web/rubros/salon/image', ['file' => UploadedFile::fake()->image('salon.png', $w, $h)], ['Accept' => 'application/json']);
    expect($subir(200, 100)->assertOk()->json('notice'))->toContain('200×100');
    $subir(1200, 900)->assertOk()->assertJsonPath('notice', null);

    $url = ($this->pagina)()['seo']['image_url'];
    expect($url)->toContain('/api/site/images/rubro-salon-');
    $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/webp');
    $this->get('/api/web/rubros/salon/image')->assertRedirect($url);

    ($this->guardar)(['h1' => 'Con imagen'])->assertOk();
    expect(($this->pagina)()['seo']['image_url'])->not->toBeNull();

    $this->as($this->admin)->deleteJson('/api/admin/web/rubros/salon/image')->assertOk()->assertJsonPath('image_url', null);
    $this->get('/api/web/rubros/salon/image')->assertNotFound();
});

it('valida lo que falta y solo entra el administrador de la plataforma', function () {
    ($this->guardar)(['h1' => ''])->assertUnprocessable()->assertJsonValidationErrors('h1');
    ($this->guardar)(['canonical' => 'http://sin-candado.pe'])->assertUnprocessable()->assertJsonValidationErrors('canonical');
    ($this->guardar)(['seo_title' => str_repeat('a', 71)])->assertUnprocessable()->assertJsonValidationErrors('seo_title');
    $this->as($this->admin)->getJson('/api/admin/web/rubros/no-existe')->assertNotFound();
    $this->as($this->company()->owner)->getJson('/api/admin/web/rubros')->assertForbidden();
});

it('el código de Search Console acepta la etiqueta completa', function () {
    $values = $this->as($this->admin)->getJson('/api/admin/web/settings')->json('values');
    $codigo = 'abcDEF123_456-ghiJKL789mnoPQR';
    $this->as($this->admin)->putJson('/api/admin/web/settings', ['google_verification' => "<meta name=\"google-site-verification\" content=\"{$codigo}\" />"] + $values)->assertOk();
    expect($this->getJson('/api/web/site')->json('site.google_verification'))->toBe($codigo);
    $this->as($this->admin)->putJson('/api/admin/web/settings', ['google_verification' => 'no es un código'] + $values)->assertUnprocessable()->assertJsonValidationErrors('google_verification');
});
