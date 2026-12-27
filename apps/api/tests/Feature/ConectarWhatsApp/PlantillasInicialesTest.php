<?php

require_once __DIR__ . '/helpers.php';

use App\Models\BusinessType;
use App\Support\WhatsApp;
use App\Support\WhatsApp\StarterTemplates;
use App\Support\WhatsAppTemplates;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    cwFake($this);
    cwApp();
});

it('todas las plantillas de todos los rubros cumplen las reglas de Meta y usan sus palabras', function () {
    $co = $this->company();

    foreach (BusinessType::all() as $rubro) {
        DB::table('tenants')->where('id', $co->tenant->id)->update(['business_type_id' => $rubro->id]);
        \Tests\TestCase::forgetCaches();
        $tenant = \App\Models\Tenant::find($co->tenant->id);

        foreach (StarterTemplates::DEFINITIONS as $key => $def) {
            $body = StarterTemplates::body($tenant, $key);
            $listo = StarterTemplates::compile($key, $body);
            $donde = "{$rubro->slug}/{$key}: {$body}";

            expect($listo['vars'])->not->toBeEmpty($donde)
                ->and(preg_match('/^\s*\{\{|\}\}\s*$/', $listo['body']))->toBe(0, $donde)
                ->and(preg_match('/\}\}\s*\{\{/', $listo['body']))->toBe(0, $donde)
                ->and(mb_strlen($listo['body']))->toBeLessThan(900, $donde)
                ->and(str_word_count($listo['body']))->toBeGreaterThan(count($listo['vars']) * 3, $donde)
                ->and(str_contains($body, 'BAJA'))->toBe($def['category'] === 'MARKETING', $donde);
        }
    }
});

it('la mascota y los rubros de salud se nombran con cuidado', function () {
    $vet = $this->company(['business' => 'vet']);
    $psico = $this->company(['business' => 'psychology']);

    expect(StarterTemplates::body($vet->tenant, 'reminder'))->toContain('[Paciente]')
        ->and(StarterTemplates::body($psico->tenant, 'reminder'))->toContain('sesión')->not->toContain('[Servicio]')
        ->and(StarterTemplates::body($psico->tenant, 'waitlist'))->not->toContain('[Servicio]');
});

it('nada se envía solo: el negocio la revisa, la cambia y la manda', function () {
    $co = $this->company();
    cwFinish($this, $co)->assertOk();
    $lista = $this->as($co->owner)->getJson('/api/messaging/whatsapp/templates/starters')->assertOk()->json();
    $this->assertContrato($lista, 'canales', 'WhatsAppStarterTemplates');
    $items = $lista['items'];
    $enviadas = fn () => collect($this->calls)->filter(fn ($c) => $c['method'] === 'POST' && str_ends_with($c['path'], '/message_templates'));

    expect($items)->toHaveCount(6)->and(collect($items)->pluck('template')->filter())->toBeEmpty()->and($enviadas())->toBeEmpty();

    $res = $this->postJson('/api/messaging/whatsapp/templates/starters', ['key' => 'reminder', 'name' => 'mi_recordatorio', 'body' => 'Hola, [Nombre]. Tu cita es el [Fecha] a las [Hora]. Te esperamos.'])->assertOk();
    $envio = $enviadas()->first()['data'];

    expect($enviadas())->toHaveCount(1)
        ->and($envio)->toMatchArray(['name' => 'mi_recordatorio', 'category' => 'UTILITY'])
        ->and($envio['components'][0]['text'])->toBe('Hola, {{1}}. Tu cita es el {{2}} a las {{3}}. Te esperamos.')
        ->and($envio['components'][0]['example']['body_text'][0])->toHaveCount(3)
        ->and(WhatsAppTemplates::vars($co->tenant->id, 'mi_recordatorio', 'es'))->toBe(['Nombre', 'Fecha', 'Hora'])
        ->and(cwSettings($co)['templates']['reminder']['name'])->toBe('mi_recordatorio')
        ->and(collect($res->json('items'))->firstWhere('key', 'reminder')['template']['status'])->toBe('PENDING');

    $message = (object) ['tenant_id' => $co->tenant->id, 'kind' => 'reminder', 'meta' => json_encode(['vars' => ['Nombre' => 'Lucía', 'Paciente' => 'Lucía', 'Fecha' => 'lunes', 'Hora' => '9:00']])];
    expect(WhatsApp::templateParams($message, ['name' => 'mi_recordatorio', 'language' => 'es']))->toBe(['Lucía', 'lunes', '9:00'])
        ->and(WhatsApp::templateParams($message, ['name' => 'hecha_a_mano', 'language' => 'es']))->toHaveCount(count(\App\Support\Messaging::KINDS['reminder']['vars']));
});

it('rechaza datos que ese mensaje no tiene, llaves y a quien no puede configurar', function () {
    $co = $this->company();
    cwFinish($this, $co)->assertOk();
    $url = '/api/messaging/whatsapp/templates/starters';

    $this->as($co->owner)->postJson($url, ['key' => 'survey', 'name' => 'x_uno', 'body' => 'Hola, [Nombre]. Tu [Hora] llegó. Gracias.'])->assertUnprocessable()->assertJsonValidationErrors('body');
    $this->postJson($url, ['key' => 'survey', 'name' => 'x_uno', 'body' => 'Hola, {{1}}. Cuéntanos cómo te fue.'])->assertUnprocessable();
    $this->as($this->staff($co, 'professional'))->postJson($url, ['key' => 'survey', 'name' => 'x_uno', 'body' => 'Hola, [Nombre]. Cuéntanos.'])->assertForbidden();
});

it('no reemplaza una plantilla que el negocio ya usa', function () {
    $co = $this->company();
    cwManual($this, $co, ['templates' => ['reminder' => ['name' => 'la_de_siempre', 'language' => 'es']]])->assertOk();
    $this->postJson('/api/messaging/whatsapp/templates/starters', ['key' => 'reminder', 'name' => 'nueva', 'body' => StarterTemplates::body($co->tenant, 'reminder')])->assertOk();

    expect(cwSettings($co)['templates']['reminder']['name'])->toBe('la_de_siempre');
});

it('la de cumpleaños queda en su automatización sin encenderla, y el motivo de Meta se entiende', function () {
    $co = $this->company();
    cwFinish($this, $co)->assertOk();
    $this->as($co->owner)->postJson('/api/messaging/whatsapp/templates/starters', ['key' => 'birthday', 'name' => 'feliz_dia', 'body' => StarterTemplates::body($co->tenant, 'birthday')])->assertOk();
    $regla = DB::table('automation_rules')->where('tenant_id', $co->tenant->id)->where('trigger_event', 'birthday')->first();
    expect(json_decode($regla->whatsapp, true)['template'])->toBe('feliz_dia')->and((bool) $regla->is_active)->toBeFalse();

    cwEvent($this, ['event' => 'REJECTED', 'message_template_id' => 55, 'message_template_name' => 'feliz_dia', 'message_template_language' => 'es', 'reason' => 'INCORRECT_CATEGORY'], 'message_template_status_update')->assertOk()->assertJson(['handled' => 1]);
    $item = collect($this->as($co->owner)->getJson('/api/messaging/whatsapp/templates/starters')->json('items'))->firstWhere('key', 'birthday');
    expect($item['template'])->toMatchArray(['status' => 'REJECTED', 'reason_label' => WhatsAppTemplates::REASONS['INCORRECT_CATEGORY']]);

    cwEvent($this, ['message_template_name' => 'feliz_dia', 'message_template_language' => 'es', 'new_category' => 'UTILITY'], 'template_category_update')->assertOk();
    expect(DB::table('whatsapp_templates')->where('name', 'feliz_dia')->value('category'))->toBe('UTILITY');
});
