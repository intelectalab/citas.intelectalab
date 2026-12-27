<?php

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    config(['services.turnstile.site_key' => null, 'services.turnstile.secret_key' => null]);
    $this->admin = User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Admin', 'last_name' => 'Contrato', 'email' => 'contrato.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
    $this->rubro = DB::table('business_types')->orderBy('sort_order')->value('slug');
});

it('las páginas públicas del sitio siguen el contrato', function () {
    $this->as($this->admin)->postJson('/api/admin/web/posts', [
        'title' => 'Cómo llenar tu agenda', 'slug' => 'como-llenar-tu-agenda', 'excerpt' => 'Ideas simples', 'body' => '<p>Texto del artículo con ideas.</p>',
        'business_type' => $this->rubro, 'status' => 'published',
    ])->assertCreated();
    $this->app['auth']->forgetGuards();

    $sitio = $this->getJson('/api/web/site')->assertOk()->json();
    expect($sitio['plans'])->not->toBeEmpty()->and($sitio['business_types'])->not->toBeEmpty()->and($sitio['posts'])->toHaveCount(1);
    $this->assertContrato($sitio, 'sitio', 'SiteData');

    $this->assertContrato($this->getJson("/api/web/rubros/{$this->rubro}")->assertOk()->json(), 'sitio', 'BusinessTypePage');
    $this->assertContrato($this->getJson('/api/web/posts')->assertOk()->json(), 'sitio', 'BlogPostsPage');
    $this->assertContrato($this->getJson('/api/web/blog/como-llenar-tu-agenda')->assertOk()->json(), 'sitio', 'BlogPostPage');
    $this->assertContrato($this->getJson('/api/web/sitemap')->assertOk()->json(), 'sitio', 'SitemapData');
    $this->assertContrato($this->getJson('/api/web/legal/terminos')->assertOk()->json(), 'sitio', 'LegalPage');
    $this->assertContrato($this->postJson('/api/web/leads', ['name' => 'Luis', 'phone' => '987654321', 'consent' => true, 'business_type' => $this->rubro])->assertCreated()->json(), 'sitio', 'WebMessage');
});

it('los ajustes y el blog de la consola siguen el contrato', function () {
    Storage::fake(config('filesystems.default'));
    $this->as($this->admin);

    $ajustes = $this->getJson('/api/admin/web/settings')->assertOk()->json();
    $this->assertContrato($ajustes, 'sitio', 'SiteSettingsData');
    $this->assertContrato($this->putJson('/api/admin/web/settings', ['phone' => '987654321', 'whatsapp' => '+51 987 654 321', 'faq' => [['q' => '¿Tiene prueba?', 'a' => 'Sí, gratis.']]] + $ajustes['values'])->assertOk()->json(), 'sitio', 'SiteSettingsData');

    $borrador = $this->postJson('/api/admin/web/posts', ['title' => 'Borrador', 'slug' => 'borrador-de-prueba', 'body' => '<p>Por escribir.</p>', 'status' => 'draft'])->assertCreated()->json();
    $this->assertContrato($borrador, 'sitio', 'AdminPostItem');
    $id = $borrador['item']['id'];
    $this->assertContrato($this->putJson("/api/admin/web/posts/{$id}", ['title' => 'Ya publicado', 'slug' => 'ya-publicado', 'body' => '<p>Listo.</p>', 'status' => 'published', 'business_type' => $this->rubro])->assertOk()->json(), 'sitio', 'AdminPostItem');
    $this->assertContrato($this->post("/api/admin/web/posts/{$id}/cover", ['file' => UploadedFile::fake()->image('portada.png', 1200, 630)], ['Accept' => 'application/json'])->assertOk()->json(), 'sitio', 'AdminPostItem');
    $this->assertContrato($this->deleteJson("/api/admin/web/posts/{$id}/cover")->assertOk()->json(), 'sitio', 'AdminPostItem');

    $lista = $this->getJson('/api/admin/web/posts')->assertOk()->json();
    expect($lista['items'])->toHaveCount(1 + 5);
    $this->assertContrato($lista, 'sitio', 'AdminPostsList');
});

it('las páginas de rubro de la consola siguen el contrato', function () {
    Storage::fake(config('filesystems.default'));
    $this->as($this->admin);
    $this->assertContrato($this->getJson('/api/admin/web/rubros')->assertOk()->json(), 'sitio', 'RubroPagesList');
    $pagina = $this->getJson('/api/admin/web/rubros/salon')->assertOk()->json();
    $this->assertContrato($pagina, 'sitio', 'RubroPageData');
    $this->assertContrato($this->putJson('/api/admin/web/rubros/salon', ['h1' => 'Otro título'] + $pagina['values'])->assertOk()->json(), 'sitio', 'RubroPageData');
    $this->assertContrato($this->post('/api/admin/web/rubros/salon/image', ['file' => UploadedFile::fake()->image('salon.png', 1200, 630)], ['Accept' => 'application/json'])->assertOk()->json(), 'sitio', 'RubroPageData');
    $this->assertContrato($this->getJson('/api/web/rubros/salon')->assertOk()->json(), 'sitio', 'BusinessTypePage');
});

it('los cupones de planes, el embudo y los interesados de la consola siguen el contrato', function () {
    $this->as($this->admin);

    $cupon = $this->postJson('/api/admin/web/coupons', ['code' => 'FERIA20', 'kind' => 'percent', 'value' => 20, 'months' => 3, 'max_uses' => 10])->assertCreated()->json();
    $this->assertContrato($cupon, 'sitio', 'PlanCouponItem');
    $this->assertContrato($this->putJson("/api/admin/web/coupons/{$cupon['item']['id']}", ['code' => 'FERIA20', 'kind' => 'amount', 'value' => 15, 'months' => 2, 'valid_until' => now()->addMonth()->format('Y-m-d')])->assertOk()->json(), 'sitio', 'PlanCouponItem');
    $this->assertContrato($this->getJson('/api/admin/web/coupons')->assertOk()->json(), 'sitio', 'PlanCouponsList');

    $this->app['auth']->forgetGuards();
    $this->assertContrato($this->postJson('/api/web/coupon', ['code' => 'FERIA20'])->assertOk()->json(), 'sitio', 'WebCouponCheck');
    $this->postJson('/api/web/visit', ['page' => 'home', 'utm_source' => 'Facebook'])->assertNoContent();
    $this->postJson('/api/web/leads', ['name' => 'Luis', 'phone' => '987654321', 'consent' => true])->assertCreated();
    $this->as($this->admin);

    $interesado = $this->postJson('/api/admin/web/leads', ['name' => 'Clínica Sonrisa', 'phone' => '999111222', 'business_type' => $this->rubro])->assertCreated()->json();
    $this->assertContrato($interesado, 'sitio', 'WebLeadDetail');
    $id = $interesado['lead']['id'];
    $this->assertContrato($this->putJson("/api/admin/web/leads/{$id}/stage", ['stage' => 'contacted'])->assertOk()->json(), 'sitio', 'WebLeadDetail');
    $this->assertContrato($this->postJson("/api/admin/web/leads/{$id}/notes", ['body' => 'Llamar el lunes'])->assertOk()->json(), 'sitio', 'WebLeadDetail');
    $this->assertContrato($this->getJson("/api/admin/web/leads/{$id}")->assertOk()->json(), 'sitio', 'WebLeadDetail');

    $interesados = $this->getJson('/api/admin/web/leads')->assertOk()->json();
    expect(array_sum(array_column($interesados['columns'], 'count')))->toBe(2);
    $this->assertContrato($interesados, 'sitio', 'WebLeadsList');
    $this->assertContrato($this->getJson('/api/admin/web/leads?view=list')->assertOk()->json(), 'sitio', 'WebLeadsPage');
    $this->assertContrato($this->putJson("/api/admin/web/leads/{$id}/stage", ['stage' => 'demo', 'from' => 'new'])->assertStatus(409)->json(), 'sitio', 'LeadStageConflict');
    $this->assertContrato($this->postJson("/api/admin/web/leads/{$id}/activity", ['kind' => 'call', 'answered' => true])->assertCreated()->json(), 'sitio', 'WebLeadDetail');
    $this->assertContrato($this->getJson("/api/admin/web/leads/{$id}/activity")->assertOk()->json(), 'sitio', 'LeadActivityList');
    $tarea = $this->postJson("/api/admin/web/leads/{$id}/tasks", ['title' => 'Llamar', 'due_at' => now()->addDay()->toIso8601String()])->assertCreated()->json();
    $this->assertContrato($tarea, 'sitio', 'LeadTask');
    $this->assertContrato($this->putJson("/api/admin/web/lead-tasks/{$tarea['id']}", ['done' => true])->assertOk()->json(), 'sitio', 'LeadTask');
    $this->assertContrato($this->getJson('/api/admin/web/lead-tasks?due=done')->assertOk()->json(), 'sitio', 'LeadTasksList');
    $this->assertContrato($this->getJson("/api/admin/web/leads/{$id}/tasks")->assertOk()->json(), 'sitio', 'LeadTaskItems');
    $propuesta = ['plan_id' => self::PLAN_PROFESIONAL, 'cycle' => 'monthly', 'channel' => 'link'];
    $this->assertContrato($this->postJson("/api/admin/web/leads/{$id}/proposals", $propuesta + ['preview' => true])->assertOk()->json(), 'sitio', 'LeadProposalQuote');
    $creada = $this->postJson("/api/admin/web/leads/{$id}/proposals", $propuesta)->assertCreated()->json();
    $this->assertContrato($creada, 'sitio', 'LeadProposalCreated');
    $this->assertContrato($this->getJson("/api/admin/web/leads/{$id}/proposals")->assertOk()->json(), 'sitio', 'LeadProposalItems');
    $this->assertContrato($this->getJson('/api/web/proposals/' . explode('propuesta=', $creada['url'])[1])->assertOk()->json(), 'sitio', 'WebProposal');
    $this->assertContrato($this->getJson("/api/admin/web/leads/{$id}")->assertOk()->json(), 'sitio', 'WebLeadDetail');
    $this->assertContrato($this->getJson('/api/admin/web/leads/results')->assertOk()->json(), 'sitio', 'LeadResults');
    $this->assertContrato($this->getJson('/api/admin/web/leads/settings')->assertOk()->json(), 'sitio', 'LeadSettingsData');
    $this->assertContrato($this->getJson('/api/admin/web/funnel')->assertOk()->json(), 'sitio', 'WebFunnel');
    $this->assertContrato($this->getJson('/api/admin/funnel/extras')->assertOk()->json(), 'sitio', 'FunnelExtras');
});

it('el contrato del sitio está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/sitio.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
