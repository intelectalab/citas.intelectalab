<?php

use App\Models\User;
use App\Support\Assistant;
use App\Support\Assistant\FakeProvider;
use App\Support\Assistant\NoneProvider;
use App\Support\BlogStudio;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->admin = User::forceCreate([
        'id' => (string) Str::uuid(), 'first_name' => 'Admin', 'last_name' => 'Blog', 'email' => 'blog.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
    $this->articulo = fn (array $values = []) => $this->as($this->admin)->postJson('/api/admin/web/posts', $values + ['title' => 'Cómo ordenar la agenda', 'body' => '<p>Texto del artículo.</p>', 'status' => 'published', 'business_type' => 'salon']);
    FakeProvider::$texts = [];
    FakeProvider::$prompts = [];
});

afterEach(fn () => Assistant::$provider = null);

it('los cinco artículos de arranque nacen en borrador y nadie los ve', function () {
    $rows = DB::table('web_posts')->orderBy('created_at')->get();
    expect($rows)->toHaveCount(5)->and($rows->pluck('status')->unique()->all())->toBe(['draft'])->and($rows->pluck('business_type')->sort()->values()->all())->toBe(['barber', 'dental', 'nails', 'salon', 'vet']);
    $this->getJson('/api/web/posts')->assertOk()->assertJsonCount(0, 'items')->assertJsonPath('with_posts', []);
    $this->getJson('/api/web/blog/' . $rows[0]->slug)->assertNotFound();
});

it('cargar los artículos dos veces no los repite y deshacer respeta los que ya se editaron', function () {
    $migration = require database_path('migrations/2026_12_26_0702_01_articulos_de_arranque_en_borrador.php');
    $migration->up();
    expect(DB::table('web_posts')->count())->toBe(5);
    DB::table('web_posts')->where('business_type', 'vet')->update(['body' => '<p>Editado</p>']);
    DB::table('web_posts')->where('business_type', 'salon')->update(['status' => 'published', 'published_at' => now()]);
    $migration->down();
    expect(DB::table('web_posts')->pluck('business_type')->sort()->values()->all())->toBe(['salon', 'vet']);
});

it('un artículo programado sale solo en su fecha y antes responde 404', function () {
    ($this->articulo)(['published_at' => now()->subHour()->toIso8601String()])->assertUnprocessable()->assertJsonValidationErrors('published_at');
    $item = ($this->articulo)(['published_at' => now()->addDays(2)->toIso8601String()])->assertCreated()->assertJsonPath('item.state', 'scheduled')->json('item');

    $url = "/api/web/blog/{$item['slug']}";
    $this->getJson($url)->assertNotFound();
    $this->postJson('/api/web/visit', ['page' => 'post', 'post' => $item['slug']])->assertNoContent();
    expect(collect($this->getJson('/api/web/sitemap')->json('posts'))->pluck('slug')->all())->not->toContain($item['slug'])
        ->and(DB::table('web_posts')->where('id', $item['id'])->value('views'))->toBe(0);

    $this->travel(3)->days();
    $this->getJson($url)->assertOk()->assertJsonPath('post.state', 'published')->assertJsonPath('business_type.slug', 'salon');
    expect(collect($this->getJson('/api/web/sitemap')->json('posts'))->pluck('slug')->all())->toContain($item['slug'])
        ->and($this->getJson('/api/web/posts')->json('with_posts'))->toBe(['salon']);
});

it('se puede adelantar un artículo programado o devolverlo a borrador', function () {
    $item = ($this->articulo)(['published_at' => now()->addDays(2)->toIso8601String()])->json('item');
    $send = fn (array $values) => $this->as($this->admin)->putJson("/api/admin/web/posts/{$item['id']}", $values + ['title' => $item['title'], 'slug' => $item['slug'], 'body' => $item['body'], 'status' => 'published'])->assertOk();

    $send(['status' => 'draft'])->assertJsonPath('item.state', 'draft')->assertJsonPath('item.published_at', null);
    $send([])->assertJsonPath('item.state', 'published');
    $this->getJson("/api/web/blog/{$item['slug']}")->assertOk();
});

it('guarda solo los borradores y crea el artículo desde la primera letra', function () {
    $new = $this->as($this->admin)->postJson('/api/admin/web/posts/autosave', ['title' => '', 'body' => '<p>Hola<script>alert(1)</script></p>'])->assertCreated()->json('item');
    expect($new['status'])->toBe('draft')->and($new['title'])->toBe('Artículo sin título')->and($new['body'])->not->toContain('script');

    $saved = $this->putJson("/api/admin/web/posts/{$new['id']}/autosave", ['title' => 'Cómo ordenar la agenda', 'body' => '<p>Más</p>'])->assertOk()->json('item');
    expect($saved['slug'])->toBe('como-ordenar-la-agenda')->and($saved['revision'])->toBeNull();
});

it('lo escrito en un artículo publicado se guarda aparte hasta actualizar', function () {
    $item = ($this->articulo)()->json('item');
    $data = $this->as($this->admin)->putJson("/api/admin/web/posts/{$item['id']}/autosave", ['title' => 'Título nuevo', 'slug' => $item['slug'], 'body' => '<p>Texto nuevo</p>'])->assertOk()->json();
    expect($data['item']['title'])->toBe('Cómo ordenar la agenda')->and($data['item']['revision']['title'])->toBe('Título nuevo');

    $this->getJson("/api/web/blog/{$item['slug']}")->assertJsonPath('post.title', 'Cómo ordenar la agenda');
    $this->getJson("/api/web/preview/{$data['token']}")->assertOk()->assertJsonPath('data.post.title', 'Título nuevo');

    $this->as($this->admin)->putJson("/api/admin/web/posts/{$item['id']}", ['title' => 'Título nuevo', 'slug' => $item['slug'], 'body' => '<p>Texto nuevo</p>', 'status' => 'published'])->assertOk()->assertJsonPath('item.revision', null);
    $this->getJson("/api/web/blog/{$item['slug']}")->assertJsonPath('post.title', 'Título nuevo');

    $this->as($this->admin)->putJson("/api/admin/web/posts/{$item['id']}/autosave", ['title' => 'Otra vez'])->assertOk();
    $this->deleteJson("/api/admin/web/posts/{$item['id']}/revision")->assertOk()->assertJsonPath('item.revision', null);
});

it('la IA siempre deja un borrador limpio y avisa qué cifras revisar', function () {
    $this->as($this->admin);
    Assistant::$provider = new FakeProvider();
    FakeProvider::$texts = ['```json' . "\n" . json_encode(['title' => 'Controles que no se olvidan', 'keyword' => 'Control Dental', 'body' => '<h2>Uno</h2><p onclick="x()">El 40% de las personas falta. Avisa antes.</p><script>x</script>', 'status' => 'published']) . "\n```"];
    $data = $this->postJson('/api/admin/web/posts/ai', ['topic' => 'Controles dentales', 'business_type' => 'dental'])->assertCreated()->json();

    expect($data['item']['status'])->toBe('draft')->and($data['item']['state'])->toBe('draft')->and($data['item']['body'])->not->toContain('script')->not->toContain('onclick')
        ->and($data['item']['keyword'])->toBe('control dental')->and($data['doubts'])->toBe(['El 40% de las personas falta.'])
        ->and(FakeProvider::$prompts[0]['system'])->toContain('Prohibido inventar')->toContain('No des indicaciones')
        ->and(BlogStudio::instructions('barber'))->not->toContain('No des indicaciones');
    $this->getJson("/api/web/blog/{$data['item']['slug']}")->assertNotFound();
});

it('sin inteligencia artificial conectada o con una respuesta rota lo dice y no crea nada', function () {
    $count = DB::table('web_posts')->count();
    Assistant::$provider = new NoneProvider();
    $this->as($this->admin)->postJson('/api/admin/web/posts/ai', ['topic' => 'Controles dentales'])->assertUnprocessable();
    Assistant::$provider = new FakeProvider();
    FakeProvider::$texts = ['No puedo ayudarte.'];
    $this->postJson('/api/admin/web/posts/ai', ['topic' => 'Controles dentales'])->assertUnprocessable();
    expect(DB::table('web_posts')->count())->toBe($count);
});

it('las ideas de temas vienen por rubro y se editan', function () {
    $items = $this->as($this->admin)->getJson('/api/admin/web/blog-ideas')->assertOk()->json('items');
    expect(collect($items)->pluck('business_type')->unique())->toHaveCount(16);
    $this->putJson('/api/admin/web/blog-ideas', ['items' => [['business_type' => 'vet', 'topic' => 'Recordar vacunas sin llamar uno por uno', 'keyword' => null], ['business_type' => null, 'topic' => 'Otra idea', 'keyword' => 'Idea']]])
        ->assertOk()->assertJsonCount(2, 'items')->assertJsonPath('items.0.used', true)->assertJsonPath('items.1.used', false)->assertJsonPath('items.1.keyword', 'idea');
    $this->putJson('/api/admin/web/blog-ideas', ['items' => [['topic' => '']]])->assertUnprocessable();
});

it('solo el administrador de la plataforma escribe en el blog', function () {
    $co = $this->company();
    $this->as($co->owner)->postJson('/api/admin/web/posts/ai', ['topic' => 'Controles dentales'])->assertForbidden();
    $this->as($co->owner)->postJson('/api/admin/web/posts/autosave', ['title' => 'x'])->assertForbidden();
});
