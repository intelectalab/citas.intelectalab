<?php

require_once __DIR__ . '/helpers.php';

use App\Support\MetaApp;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    cwFake($this);
    $this->admin = ctAdminPlataforma();
    $this->datos = ['app_id' => CW_APP, 'config_id' => '400500600', 'app_secret' => CW_SECRET, 'active' => true, 'coexistence' => false, 'weekly_limit' => 10];
});

it('nace apagada y guarda la clave cifrada sin volver a mostrarla en ningún lado', function () {
    expect(MetaApp::ready())->toBeFalse();
    $this->as($this->admin)->getJson('/api/admin/integrations/meta-app')->assertOk()->assertJson(['configured' => false, 'active' => false, 'secret_saved' => false]);

    $saved = $this->putJson('/api/admin/integrations/meta-app', $this->datos)->assertOk()->assertJson(['configured' => true, 'active' => true, 'secret_saved' => true]);
    $shown = $this->getJson('/api/admin/integrations/meta-app')->assertOk();
    $this->assertContrato($shown->json(), 'plataforma', 'PlatformMetaApp');
    expect($saved->json('verify_token'))->toBeString()->and($shown->json('verify_token'))->toBeNull();
    $nueva = $this->postJson('/api/admin/integrations/meta-app/verify-token')->assertOk()->json('verify_token');
    expect($nueva)->toBe(MetaApp::config()['verify_token'])->not->toBe($saved->json('verify_token'));
    $row = DB::table('platform_integrations')->where('kind', 'meta_app')->first();

    foreach ([$saved->getContent(), $shown->getContent(), $row->credentials, $row->settings,
        DB::table('audit_events')->get()->toJson(), DB::table('integration_logs')->get()->toJson()] as $texto) {
        expect($texto)->not->toContain(CW_SECRET)->not->toContain(substr(CW_SECRET, -4));
    }

    expect(MetaApp::secret())->toBe(CW_SECRET)->and(MetaApp::ready())->toBeTrue();
});

it('un error no muestra la clave ni guarda nada', function () {
    $res = $this->as($this->admin)->putJson('/api/admin/integrations/meta-app', ['app_secret' => 'otra-clave-mala'] + $this->datos)->assertUnprocessable();

    expect($res->getContent())->not->toContain('otra-clave-mala')
        ->and(DB::table('integration_logs')->get()->toJson())->not->toContain('otra-clave-mala')
        ->and(DB::table('platform_integrations')->where('kind', 'meta_app')->exists())->toBeFalse();
});

it('se puede cambiar un dato sin volver a pegar la clave', function () {
    cwApp();
    $this->as($this->admin)->putJson('/api/admin/integrations/meta-app', ['app_secret' => null, 'active' => false] + $this->datos)->assertOk()->assertJson(['active' => false]);

    expect(MetaApp::secret())->toBe(CW_SECRET);
});

it('no deja quitar las claves ni cambiar de aplicación con negocios conectados', function () {
    cwApp();
    $co = $this->company();
    cwFinish($this, $co)->assertOk();

    $this->as($this->admin)->deleteJson('/api/admin/integrations/meta-app')->assertStatus(409);
    $this->putJson('/api/admin/integrations/meta-app', ['app_id' => '999'] + $this->datos)->assertUnprocessable()->assertJsonValidationErrors('app_id');
    $this->assertContrato($this->getJson('/api/admin/whatsapp-connections')->assertOk()->json(), 'plataforma', 'WhatsAppConnections');
    $this->getJson('/api/admin/whatsapp-connections')->assertOk()
        ->assertJson(['week_used' => 1, 'week_limit' => 10])->assertJsonPath('items.0.state', 'needs_card')->assertJsonPath('items.0.connection', 'embedded');

    expect(MetaApp::ready())->toBeTrue();
});

it('solo la ve la plataforma', function () {
    $co = $this->company();
    $this->as($co->owner)->getJson('/api/admin/integrations/meta-app')->assertForbidden();
    $this->getJson('/api/admin/whatsapp-connections')->assertForbidden();
});
