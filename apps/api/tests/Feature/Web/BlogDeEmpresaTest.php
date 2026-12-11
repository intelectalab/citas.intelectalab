<?php

use App\Support\RichText;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->co = $this->company();
    $this->slug = $this->co->tenant->slug;
    $this->articulo = [
        'title' => 'Cómo cuidar tu barba entre visitas', 'excerpt' => 'Tres hábitos simples',
        'body' => '<h2>Lava y peina</h2><p>Texto del artículo con consejos.</p>', 'status' => 'published',
    ];
});

it('viene encendido: el dueño escribe, publica y el artículo se lee en la página pública', function () {
    $item = $this->as($this->co->owner)->postJson('/api/blog-posts', $this->articulo)->assertCreated()->json('item');

    expect($item['slug'])->toBe('como-cuidar-tu-barba-entre-visitas')
        ->and($item['public_url'])->toEndWith("/reservar/{$this->slug}/blog/como-cuidar-tu-barba-entre-visitas")
        ->and($this->as($this->co->owner)->getJson('/api/blog-posts')->assertOk()->json('items'))->toHaveCount(1);

    $this->app['auth']->forgetGuards();
    $lista = $this->getJson("/api/public/booking/{$this->slug}/blog")->assertOk();
    expect($lista->json('items'))->toHaveCount(1)->and($lista->json('company.name'))->toBe($this->co->tenant->name);

    $this->getJson("/api/public/booking/{$this->slug}/blog/{$item['slug']}")->assertOk()->assertJsonPath('post.title', $this->articulo['title']);
    $this->postJson("/api/public/booking/{$this->slug}/blog/{$item['slug']}/view")->assertNoContent();
    expect(DB::table('blog_posts')->where('id', $item['id'])->value('views'))->toBe(1)
        ->and($this->getJson("/api/public/booking/{$this->slug}")->assertOk()->json('blog'))->toBeTrue();
});

it('un borrador solo lo ve el equipo, no la página pública', function () {
    $item = $this->as($this->co->owner)->postJson('/api/blog-posts', ['status' => 'draft'] + $this->articulo)->assertCreated()->json('item');
    $this->app['auth']->forgetGuards();

    expect($this->getJson("/api/public/booking/{$this->slug}/blog")->assertOk()->json('items'))->toBe([])
        ->and($this->getJson("/api/public/booking/{$this->slug}")->json('blog'))->toBeFalse();
    $this->getJson("/api/public/booking/{$this->slug}/blog/{$item['slug']}")->assertNotFound();
});

it('recepción puede no tener el permiso; marketing escribe y gerente solo mira', function () {
    $recepcion = $this->staff($this->co, 'reception');
    $marketing = $this->staff($this->co, 'marketing');
    $gerente = $this->staff($this->co, 'manager', $this->co->branch ?? null);

    $this->as($recepcion)->getJson('/api/blog-posts')->assertForbidden();
    $this->as($marketing)->postJson('/api/blog-posts', $this->articulo)->assertCreated();
    $this->as($gerente)->getJson('/api/blog-posts')->assertOk();
    $this->as($gerente)->postJson('/api/blog-posts', ['title' => 'Otro artículo distinto'] + $this->articulo)->assertForbidden();
});

it('una empresa no ve ni toca los artículos de otra', function () {
    $item = $this->as($this->co->owner)->postJson('/api/blog-posts', $this->articulo)->assertCreated()->json('item');
    $otra = $this->company();

    expect($this->as($otra->owner)->getJson('/api/blog-posts')->assertOk()->json('items'))->toBe([]);
    $this->as($otra->owner)->putJson("/api/blog-posts/{$item['id']}", $this->articulo)->assertNotFound();
    $this->as($otra->owner)->deleteJson("/api/blog-posts/{$item['id']}")->assertNotFound();
    $this->as($otra->owner)->postJson('/api/blog-posts', $this->articulo)->assertCreated();
});

it('si la empresa apaga el módulo, el blog deja de verse y de editarse', function () {
    $this->as($this->co->owner)->postJson('/api/blog-posts', $this->articulo)->assertCreated();
    DB::table('tenant_settings')->where('tenant_id', $this->co->tenant->id)->update(['modules_off' => json_encode(['blog'])]);
    $this->app['auth']->forgetGuards();

    $this->getJson("/api/public/booking/{$this->slug}/blog")->assertNotFound();
    expect($this->getJson("/api/public/booking/{$this->slug}")->json('blog'))->toBeFalse();
    $this->as($this->co->owner->fresh())->getJson('/api/blog-posts')->assertForbidden();
});

it('las imágenes del texto se suben o van por enlace https; lo demás se quita', function () {
    Storage::fake(config('filesystems.default'));
    Storage::fake('local');
    $url = $this->as($this->co->owner)->post('/api/blog-posts/images', ['file' => UploadedFile::fake()->image('sillon.jpg', 800, 500)], ['Accept' => 'application/json'])->assertCreated()->json('url');

    expect($url)->toMatch('#/api/blog-images/[a-f0-9-]{36}\.jpg$#');
    $this->get(parse_url($url, PHP_URL_PATH))->assertOk();

    $limpio = RichText::cleanForSite("<p>Hola</p><img src=\"{$url}\" alt=\"Sillón\"><img src=\"https://fotos.ejemplo.pe/barba.jpg\" alt=\"Barba\"><img src=\"http://inseguro.pe/a.png\"><img src=\"javascript:alert(1)\"><img src=\"data:image/png;base64,AAAA\">");
    expect($limpio)->toBe("<p>Hola</p><img src=\"{$url}\" alt=\"Sillón\"><img src=\"https://fotos.ejemplo.pe/barba.jpg\" alt=\"Barba\">")
        ->and(RichText::clean("<p>Hola</p><img src=\"{$url}\">"))->toBe('<p>Hola</p>');
});

it('el blog de la plataforma también acepta imágenes en el texto', function () {
    Storage::fake(config('filesystems.default'));
    Storage::fake('local');
    $admin = \App\Models\User::forceCreate([
        'id' => (string) \Illuminate\Support\Str::uuid(), 'first_name' => 'Admin', 'last_name' => 'Blog', 'email' => 'blog.' . \Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);

    $this->as($admin)->post('/api/admin/web/images', ['file' => UploadedFile::fake()->image('portada.png', 800, 500)], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('url', fn ($url) => str_ends_with($url, '.png'));
    $this->as($this->co->owner)->post('/api/admin/web/images', ['file' => UploadedFile::fake()->image('x.png', 800, 500)], ['Accept' => 'application/json'])->assertForbidden();
});
