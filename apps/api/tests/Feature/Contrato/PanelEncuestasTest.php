<?php

use App\Support\Surveys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company();
    DB::table('tenant_integrations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'kind' => 'email', 'provider' => 'simulated', 'mode' => 'simulated',
        'settings' => json_encode(['from_address' => 'hola@empresa.test', 'from_name' => 'Empresa']), 'status' => 'active',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Limpieza facial');
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    DB::table('customer_consents')->insert([
        'tenant_id' => $this->co->tenant->id, 'customer_id' => $this->clienta->id, 'channel' => 'email', 'granted' => true, 'granted_at' => now(),
    ]);

    $this->as($this->co->owner)->putJson('/api/surveys/settings', [
        'enabled' => true, 'delay_hours' => 0, 'google_min' => 9, 'publish_reviews' => true, 'valid_days' => 7,
        'google_url' => 'https://g.page/r/empresa-de-prueba/review',
    ])->assertOk();

    $cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated()->json('id');
    foreach (['confirmed', 'checked_in', 'completed'] as $fase) {
        $this->as($this->co->owner)->postJson("/api/appointments/{$cita}/status", ['status' => $fase])->assertOk();
    }
    Surveys::sendDue($this->co->tenant->id);
    $this->encuesta = DB::table('surveys')->where('appointment_id', $cita)->first();
});

it('la encuesta pendiente en el portal y la página pública siguen el contrato', function () {
    $portal = $this->as($this->clienta)->getJson('/api/portal/surveys')->assertOk()->json();
    expect($portal['surveys'])->toHaveCount(1);
    $this->assertContrato($portal, 'encuestas', 'PortalSurveysData');

    $this->assertContrato($this->getJson("/api/public/surveys/{$this->encuesta->token}")->assertOk()->json(), 'encuestas', 'PublicSurvey');
    $this->assertContrato(
        $this->postJson("/api/public/surveys/{$this->encuesta->token}", ['score' => 10, 'comment' => 'Me encantó la atención', 'publish_consent' => true])->assertOk()->json(),
        'encuestas',
        'PublicSurvey',
    );
    $this->assertContrato($this->postJson("/api/public/surveys/{$this->encuesta->token}/google")->assertOk()->json(), 'encuestas', 'PublicSurveyGoogle');
});

it('el tablero, el detalle y las acciones de encuestas siguen el contrato', function () {
    $this->postJson("/api/public/surveys/{$this->encuesta->token}", ['score' => 3, 'comment' => 'Me hicieron esperar mucho', 'publish_consent' => true])->assertOk();
    $this->as($this->co->owner);

    $tablero = $this->getJson('/api/surveys')->assertOk()->json();
    expect($tablero['surveys'])->toHaveCount(1)->and($tablero['by_professional'])->not->toBeEmpty();
    $this->assertContrato($tablero, 'encuestas', 'SurveysBoard');
    $this->assertContrato($this->getJson('/api/surveys/settings')->assertOk()->json(), 'encuestas', 'SurveySettingsData');

    $id = $this->encuesta->id;
    $this->assertContrato($this->getJson("/api/surveys/{$id}")->assertOk()->json(), 'encuestas', 'SurveyDetailData');
    $this->assertContrato($this->putJson("/api/surveys/{$id}/recovery", ['follow_up' => 'contacted', 'note' => 'La llamamos y le ofrecimos otra cita'])->assertOk()->json(), 'encuestas', 'SurveyDetailData');
    $this->assertContrato($this->putJson("/api/surveys/{$id}/publish", ['published' => true])->assertOk()->json(), 'encuestas', 'SurveyDetailData');
    $this->assertContrato($this->putJson("/api/surveys/{$id}/reply", ['reply' => 'Gracias, ya lo estamos mejorando.'])->assertOk()->json(), 'encuestas', 'SurveyDetailData');
});

it('el contrato de encuestas está completo y sus rutas existen', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(base_path('../../packages/contracts/openapi/panel/encuestas.yaml'));
    $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => '/' . preg_replace('#^api/#', '', $r->uri()))->all();

    foreach (array_keys($doc['paths']) as $ruta) {
        expect($rutas)->toContain($ruta);
    }
});
