<?php

use Illuminate\Support\Facades\DB;
use Symfony\Component\Yaml\Yaml;

beforeEach(function () {
    $this->co = $this->company();
    $this->servicio = $this->servicePriced($this->co->tenant, 60, 'Corte');
    DB::table('services')->where('id', $this->servicio->id)->update(['online_booking' => true]);
    $this->ana = $this->professional($this->co, 'Ana Presentada');
    $this->beto = $this->professional($this->co, 'Beto Sin Texto');
    DB::table('professionals')->where('id', $this->ana->id)->update(['bio' => '  Colorista con 10 años de experiencia.  ']);
});

it('la reserva pública muestra la presentación del profesional', function () {
    $pros = collect($this->getJson("/api/public/booking/{$this->co->tenant->slug}/catalog")->assertOk()->json('professionals'))->keyBy('id');

    expect($pros[$this->ana->id]['bio'])->toBe('Colorista con 10 años de experiencia.')
        ->and($pros[$this->beto->id]['bio'])->toBeNull();
});

it('el portal también la muestra y la corta a 200 letras', function () {
    DB::table('professionals')->where('id', $this->beto->id)->update(['bio' => str_repeat('a', 400)]);
    $clienta = $this->customer($this->co->tenant, 'Rosa', 'Quispe');
    $pros = collect($this->as($clienta)->getJson('/api/portal/catalog')->assertOk()->json('professionals'))->keyBy('id');

    expect($pros[$this->ana->id]['bio'])->toBe('Colorista con 10 años de experiencia.')
        ->and(mb_strlen($pros[$this->beto->id]['bio']))->toBe(200);
});

it('otra empresa no ve la presentación de estos profesionales', function () {
    $otra = $this->company();
    $ids = collect($this->getJson("/api/public/booking/{$otra->tenant->slug}/catalog")->json('professionals') ?? [])->pluck('id')->all();

    expect($ids)->not->toContain($this->ana->id);
});

it('las novedades responden con la forma del contrato del panel', function () {
    DB::table('saas_announcements')->insert([
        'title' => 'Nuevo reporte', 'body' => '<p>Ya puedes verlo.</p>', 'kind' => 'news', 'audience' => 'all',
        'starts_at' => now()->subHour(),
    ]);
    if (\Illuminate\Support\Facades\Schema::hasColumn('saas_announcements', 'published')) {
        DB::table('saas_announcements')->update(['published' => true]);
    }

    $contrato = Yaml::parseFile(base_path('../../packages/contracts/openapi/panel.yaml'));
    $esquema = $contrato['components']['schemas']['AnnouncementFeedItem'];
    $respuesta = $this->as($this->co->owner)->getJson('/api/announcements?all=1')->assertOk()->json();

    expect(array_keys($respuesta))->toContain(...$contrato['components']['schemas']['AnnouncementFeed']['required'])
        ->and($respuesta['items'])->toHaveCount(1);
    $item = $respuesta['items'][0];
    expect(array_keys($item))->toContain(...$esquema['required'])
        ->and($contrato['components']['schemas']['AnnouncementKind']['enum'])->toContain($item['kind'])
        ->and(array_keys($contrato['paths']))->toContain('/announcements');
});

it('quien no entró no ve las novedades', function () {
    $this->getJson('/api/announcements')->assertUnauthorized();
});
