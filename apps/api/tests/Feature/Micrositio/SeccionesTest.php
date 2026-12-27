<?php

use App\Support\Files;
use App\Support\Microsite;
use App\Support\PublicBooking;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/ayudas.php';

beforeEach(function () {
    Storage::fake(Files::name());
    $this->co = $this->company(['name' => 'Salón Brisa']);
    $this->slug = DB::table('tenants')->where('id', $this->co->tenant->id)->value('slug');
    $this->servicio = $this->servicePriced($this->co->tenant, 50, 'Corte');
    DB::table('services')->where('id', $this->servicio->id)->update(['online_booking' => true]);
    $this->ana = $this->professional($this->co, 'Ana Torres');
    encenderMicrositio($this->co);
    $this->sitio = fn () => $this->getJson("/api/public/booking/{$this->slug}/site");
    $this->guardar = fn (array $datos) => $this->as($this->co->owner)->putJson('/api/microsite', $datos);
});

it('guarda las secciones sin borrar la página de enlaces ni los datos de la reserva', function () {
    $this->as($this->co->owner)->putJson('/api/booking-page', ['title' => 'Brisa', 'description' => 'Cortes', 'socials' => ['whatsapp' => '987654321']])->assertOk();
    \App\Support\Microsite::writePage(negocio($this->co), fn (array $p) => $p + ['link_page' => ['enabled' => true, 'title' => 'Mis enlaces']]);

    ($this->guardar)(['about' => 'Somos un salón de barrio.', 'faq' => [['q' => '¿Atienden sábados?', 'a' => 'Sí, hasta las 6.']]])->assertOk();
    $this->as($this->co->owner)->putJson('/api/booking-page', ['title' => 'Brisa 2', 'description' => 'Cortes', 'socials' => ['whatsapp' => '987654321']])->assertOk();
    $this->as($this->co->owner)->putJson('/api/booking-page/publish', ['published' => true])->assertOk();

    $guardado = json_decode(DB::table('tenant_settings')->where('tenant_id', $this->co->tenant->id)->value('booking_page'), true);
    expect($guardado['link_page']['title'])->toBe('Mis enlaces')
        ->and($guardado['title'])->toBe('Brisa 2')
        ->and($guardado['socials']['whatsapp'])->toBe('987654321')
        ->and($guardado['site']['about'])->toBe('Somos un salón de barrio.')
        ->and($guardado['site']['faq'])->toHaveCount(1);
});

it('respeta los topes y rechaza claves que no conoce', function () {
    ($this->guardar)(['about' => str_repeat('a', 601)])->assertJsonValidationErrors('about');
    ($this->guardar)(['faq' => array_fill(0, 11, ['q' => 'a', 'a' => 'b'])])->assertJsonValidationErrors('faq');
    ($this->guardar)(['faq' => [['q' => str_repeat('a', 121), 'a' => str_repeat('b', 501)]]])->assertJsonValidationErrors(['faq.0.q', 'faq.0.a']);
    ($this->guardar)(['offer' => ['on' => true, 'title' => str_repeat('a', 81), 'text' => str_repeat('b', 161)]])->assertJsonValidationErrors(['offer.title', 'offer.text']);
    ($this->guardar)(['offer' => ['on' => true, 'title' => '']])->assertJsonValidationErrors('offer.title');
    ($this->guardar)(['sections' => [['key' => 'secreta', 'on' => true]]])->assertJsonValidationErrors('sections.0.key');
    ($this->guardar)(['otra' => 1])->assertStatus(422);
});

it('muestra solo las secciones encendidas y con contenido, en el orden elegido', function () {
    ($this->sitio)()->assertOk()->assertJsonPath('sections', ['team']);

    ($this->guardar)([
        'about' => 'Hola', 'faq' => [['q' => '¿Hay estacionamiento?', 'a' => 'Sí.']],
        'sections' => [['key' => 'faq', 'on' => true], ['key' => 'about', 'on' => true], ['key' => 'team', 'on' => false]],
    ])->assertOk();

    $this->assertContrato(($this->sitio)()->json(), 'micrositio', 'PublicSite');
    $this->assertContrato($this->as($this->co->owner)->getJson('/api/microsite')->json(), 'micrositio', 'MicrositeEditor');
    ($this->sitio)()->assertOk()->assertJsonPath('sections', ['faq', 'about'])->assertJsonPath('team', [])->assertJsonPath('about', 'Hola');
});

it('la oferta se ve hasta su último día y no enlaza un servicio que ya no se reserva', function () {
    $this->travelTo(now($this->co->tenant->zone())->setTime(12, 0));
    $hoy = now($this->co->tenant->zone())->toDateString();
    ($this->guardar)(['offer' => ['on' => true, 'title' => '20 % en cortes', 'text' => null, 'until' => $hoy, 'service_id' => $this->servicio->id]])->assertOk();
    ($this->sitio)()->assertJsonPath('offer.title', '20 % en cortes')->assertJsonPath('offer.service_id', $this->servicio->id);

    DB::table('services')->where('id', $this->servicio->id)->update(['online_booking' => false]);
    Microsite::forget($this->co->tenant->id);
    ($this->sitio)()->assertJsonPath('offer.service_id', null);

    $this->travel(1)->days();
    Microsite::forget($this->co->tenant->id);
    ($this->sitio)()->assertJsonPath('offer', null);
});

it('no existe si la página no está publicada y, con las reservas cerradas, el sitio se sigue viendo', function () {
    $this->setRules($this->co->tenant, ['booking.enabled' => false]);
    ($this->sitio)()->assertOk()->assertJsonPath('active', true);

    $this->as($this->co->owner)->putJson('/api/booking-page/publish', ['published' => false])->assertOk();
    ($this->sitio)()->assertNotFound();
    $this->getJson('/api/public/booking/no-existe-aqui/site')->assertNotFound();
});

it('apagado de fábrica: la página queda como antes y el editor se puede preparar', function () {
    Microsite::saveRollout('off', []);
    ($this->guardar)(['about' => 'Preparando'])->assertOk()->assertJsonPath('active', false)->assertJsonPath('preview.about', 'Preparando');
    expect(($this->sitio)()->assertOk()->json())->toHaveKey('active', false)->not->toHaveKey('about');
    $this->getJson("/api/public/booking/{$this->slug}/reviews")->assertNotFound();
    $this->getJson("/api/public/booking/{$this->slug}")->assertOk()->assertJsonPath('open', true);
});

it('la consola lo enciende en algunos negocios y después en todos', function () {
    $admin = \App\Models\User::where('email', 'admin@tusaas.com')->first() ?? \App\Models\User::whereNull('tenant_id')->first();
    $otra = $this->company(['name' => 'Otra']);
    $this->as($this->co->owner)->putJson('/api/admin/microsite', ['mode' => 'all', 'tenants' => []])->assertForbidden();

    $this->as($admin)->putJson('/api/admin/microsite', ['mode' => 'some', 'tenants' => [$otra->tenant->id]])->assertOk()->assertJsonPath('mode', 'some');
    expect(Microsite::active(negocio($this->co)))->toBeFalse()->and(Microsite::active(negocio($otra)))->toBeTrue();
    $this->as($admin)->putJson('/api/admin/microsite', ['mode' => 'all', 'tenants' => []])->assertOk();
    expect(Microsite::active(negocio($this->co)))->toBeTrue();
    $this->as($admin)->putJson('/api/admin/microsite', ['mode' => 'off', 'tenants' => []])->assertOk();
    expect(Microsite::active(negocio($this->co)))->toBeFalse();
    $this->assertContrato($this->as($admin)->getJson('/api/admin/microsite')->assertOk()->json(), 'micrositio', 'MicrositeRollout');
});

it('las fotos salen sin datos escondidos, en dos tamaños y con su descripción', function () {
    $this->as($this->co->owner)->post('/api/marketplace/photos', ['photo' => fotoConDatos()], ['Accept' => 'application/json'])->assertCreated();
    $id = ($this->sitio)()->json('photos.0.id');
    $this->as($this->co->owner)->putJson("/api/microsite/photos/{$id}", ['caption' => 'Nuestra sala'])->assertOk();
    $this->as($this->co->owner)->putJson("/api/microsite/photos/{$id}", ['caption' => str_repeat('a', 81)])->assertJsonValidationErrors('caption');
    ($this->sitio)()->assertJsonPath('photos.0.caption', 'Nuestra sala');

    foreach ([1600 => 1600, 640 => 640] as $size => $ancho) {
        $foto = $this->get("/api/public/booking/{$this->slug}/photos/{$id}?size={$size}")->assertOk();
        $bytes = $foto->streamedContent();
        expect($bytes)->not->toContain('GPS-LATITUD-SECRETA')->and(getimagesizefromstring($bytes)[0])->toBe($ancho)->and(getimagesizefromstring($bytes)['mime'])->toBe('image/webp')
            ->and($foto->headers->get('Cache-Control'))->toContain('public');
    }

    $this->as($this->co->owner)->deleteJson("/api/marketplace/photos/{$id}")->assertOk();
    $this->get("/api/public/booking/{$this->slug}/photos/{$id}")->assertNotFound();
    expect(Files::disk()->allFiles("branding/{$this->co->tenant->id}/marketplace"))->toBe([])->and(Microsite::captions(negocio($this->co)))->toBe([]);
});

it('una foto antigua se limpia al mostrarla y la portada también pierde sus datos', function () {
    $tenant = negocio($this->co);
    $id = (string) \Illuminate\Support\Str::uuid();
    $path = "branding/{$tenant->id}/marketplace/{$id}.jpg";
    Files::disk()->put($path, fotoConDatos()->getContent());
    DB::table('tenant_settings')->updateOrInsert(['tenant_id' => $tenant->id], ['marketplace' => json_encode(['photos' => [['id' => $id, 'path' => $path]]])]);
    expect($this->get("/api/public/booking/{$this->slug}/photos/{$id}?size=1600")->assertOk()->streamedContent())->not->toContain('GPS-LATITUD-SECRETA');
    expect(Files::disk()->exists($path))->toBeFalse();

    Files::disk()->put("branding/{$tenant->id}/booking-cover.jpg", fotoConDatos()->getContent());
    expect($this->get("/api/public/booking/{$this->slug}/cover")->assertOk()->streamedContent())->not->toContain('GPS-LATITUD-SECRETA');
    $this->as($this->co->owner)->post('/api/booking-page/cover', ['cover' => fotoConDatos()], ['Accept' => 'application/json'])->assertOk();
    expect(Files::disk()->get(PublicBooking::coverPath($tenant->id)))->not->toContain('GPS-LATITUD-SECRETA');
});

it('la vista previa muestra las fotos aunque el micrositio siga apagado', function () {
    Microsite::saveRollout('off', []);
    $this->as($this->co->owner)->post('/api/marketplace/photos', ['photo' => fotoConDatos()], ['Accept' => 'application/json'])->assertCreated();
    $url = $this->as($this->co->owner)->getJson('/api/microsite')->assertOk()->json('preview.photos.0.small');
    $ruta = parse_url($url, PHP_URL_PATH) . '?' . parse_url($url, PHP_URL_QUERY);
    $this->get($ruta)->assertOk();
    $this->get(explode('&preview=', $ruta)[0])->assertNotFound();
    $this->get(explode('&preview=', $ruta)[0] . '&preview=falso')->assertNotFound();
});

it('sin permiso de Personalización no se ve ni se guarda', function () {
    $caja = $this->staff($this->co, 'professional');
    $this->as($caja)->getJson('/api/microsite')->assertForbidden();
    $this->as($caja)->putJson('/api/microsite', ['about' => 'x'])->assertForbidden();
});

it('dice cuánto falta para completar la página', function () {
    $antes = $this->as($this->co->owner)->getJson('/api/microsite')->assertOk()->json();
    ($this->guardar)(['about' => 'Hola', 'faq' => [['q' => 'a', 'a' => 'b']]])->assertOk();
    $despues = $this->as($this->co->owner)->getJson('/api/microsite')->json();
    expect($despues['progress'])->toBeGreaterThan($antes['progress'])->and(collect($despues['checklist'])->firstWhere('key', 'about')['done'])->toBeTrue();
});

it('el sitemap lleva la dirección que manda y ninguna repetida', function () {
    $lista = fn () => collect(Microsite::sitemap()['businesses'])->pluck('slug');
    Microsite::forgetSitemap();
    expect($lista())->toContain($this->slug);

    DB::table('tenant_settings')->where('tenant_id', $this->co->tenant->id)->update(['marketplace' => json_encode(['published' => true])]);
    Microsite::forgetSitemap();
    expect($lista())->toContain($this->slug);
    Microsite::saveRollout('off', []);
    expect($lista())->not->toContain($this->slug);

    DB::table('tenant_settings')->where('tenant_id', $this->co->tenant->id)->update(['marketplace' => json_encode(['published' => false])]);
    Microsite::forgetSitemap();
    expect($lista())->toContain($this->slug);
    $this->as($this->co->owner)->putJson('/api/booking-page/publish', ['published' => false])->assertOk();
    expect($lista())->not->toContain($this->slug);
    $this->assertContrato($this->getJson('/api/public/sites/sitemap')->assertOk()->json(), 'micrositio', 'SitesSitemap');
});
