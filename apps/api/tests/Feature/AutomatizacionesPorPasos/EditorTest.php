<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    config(['promotions.from' => 0, 'promotions.until' => 24]);
    pasosOn();
    $this->co = $this->company(['modules_off' => []]);
    $this->travelTo(Carbon::parse('2027-01-20 10:30', 'America/Lima'));
    pasosCorreo($this->co->tenant->id);
    $this->clienta = $this->customer($this->co->tenant, 'Rosa');
    pasosPermiso($this->clienta);
    $this->as($this->co->owner);
});

it('el editor recibe las opciones, calcula personas y costo por paso y guarda, según el contrato', function () {
    $this->assertContrato($this->getJson('/api/automations/options')->assertOk()->json(), 'automatizaciones', 'FlowOptions');
    $pasos = [pasoEnvio(), pasoEspera(1440), pasoEnvio('promo', 'Seguimos aquí')];
    $costo = $this->postJson('/api/automations/estimate', ['trigger_event' => 'appointment_done', 'steps' => $pasos])->assertOk()->json();
    $this->assertContrato($costo, 'automatizaciones', 'FlowEstimate');
    expect($costo['steps'])->toHaveCount(3);

    $creada = $this->postJson('/api/automations', ['name' => 'Volver', 'trigger_event' => 'appointment_done', 'steps' => $pasos])->assertCreated()->json();
    $this->assertContrato($creada, 'automatizaciones', 'AutomationFlow');
    expect($creada['active'])->toBeFalse();
    $this->assertContrato($this->getJson("/api/automations/{$creada['id']}")->assertOk()->json(), 'automatizaciones', 'AutomationFlow');
    $this->assertContrato($this->getJson("/api/automations/{$creada['id']}/stats")->assertOk()->json(), 'automatizaciones', 'FlowStats');
    $this->assertContrato($this->getJson('/api/automations')->assertOk()->json(), 'automatizaciones', 'AutomationsPayload');
});

it('no se enciende sin un mensaje o una tarea, y no hay más de doce pasos', function () {
    $id = $this->postJson('/api/automations', ['name' => 'Vacía', 'trigger_event' => 'appointment_done'])->assertCreated()->json('id');
    $this->putJson("/api/automations/{$id}/steps", ['steps' => [pasoEspera(60)], 'active' => true])->assertUnprocessable()->assertJsonValidationErrors(['active']);
    $this->putJson("/api/automations/{$id}/steps", ['steps' => array_fill(0, 13, pasoEspera(60))])->assertUnprocessable()->assertJsonValidationErrors(['steps']);
    expect((bool) DB::table('automation_rules')->where('id', $id)->value('is_active'))->toBeFalse();
});

it('al cambiar cuándo empieza, no alcanza a quienes ya habían pasado por eso', function () {
    $id = pasosRegla($this, $this->co, 'appointment_done', [pasoEnvio()]);
    $antes = DB::table('automation_rules')->where('id', $id)->value('enabled_at');
    $this->travel(1)->hours();
    $this->putJson("/api/automations/{$id}/steps", ['trigger_event' => 'appointment_booked', 'steps' => [pasoEnvio('notice')]])->assertOk()->assertJsonPath('trigger_event', 'appointment_booked')->assertJsonPath('active', true);
    expect(Carbon::parse(DB::table('automation_rules')->where('id', $id)->value('enabled_at'))->gt(Carbon::parse($antes)))->toBeTrue();
});

it('la prueba llega solo a quien la pide y no deja a nadie dentro', function () {
    $id = pasosRegla($this, $this->co, 'appointment_done', [pasoEnvio(), pasoEspera(1440), pasoEnvio('promo', 'Seguimos aquí')], [], false);
    $this->assertContrato($this->postJson("/api/automations/{$id}/test")->assertStatus(202)->json(), 'automatizaciones', 'FlowTestStarted');
    $mensajes = DB::table('messages')->where('tenant_id', $this->co->tenant->id)->get();
    expect($mensajes)->toHaveCount(2)->and($mensajes->pluck('to_address')->unique()->all())->toBe([$this->co->owner->email])
        ->and($mensajes->pluck('customer_id')->filter()->all())->toBe([])->and(DB::table('automation_runs')->count())->toBe(0);
});

it('las tareas se ven por cliente, cada quien marca las suyas y las propias se borran con aviso de quienes estaban dentro', function () {
    $recepcion = $this->staff($this->co, 'reception', $this->co->branch, 'Rita Recepción');
    $otra = $this->staff($this->co, 'reception', $this->co->branch, 'Olga Otra');
    $id = pasosRegla($this, $this->co, 'appointment_done', [['type' => 'task', 'title' => 'Llamar', 'assigned_to' => $recepcion->id, 'due_hours' => 24], pasoEspera(1440), pasoEnvio()]);
    $this->professional($this->co);
    pasosAtendida($this->co, $this->clienta);
    pasosCorre($this->co);

    $lista = $this->as($recepcion)->getJson('/api/tasks?customer_id=' . $this->clienta->id)->assertOk()->json();
    $this->assertContrato($lista, 'automatizaciones', 'TeamTasks');
    expect($lista['items'])->toHaveCount(1)->and($lista['items'][0]['can_edit'])->toBeTrue();
    $tarea = $lista['items'][0]['id'];
    $this->as($otra)->putJson("/api/tasks/{$tarea}", ['done' => true])->assertStatus($otra->allows('automations.view') ? 403 : 404);
    $this->assertContrato($this->as($recepcion)->putJson("/api/tasks/{$tarea}", ['done' => true])->assertOk()->json(), 'automatizaciones', 'TeamTaskSaved');
    expect(DB::table('team_tasks')->where('id', $tarea)->value('done_by'))->toBe($recepcion->id);

    $this->as($this->co->owner)->getJson("/api/automations/{$id}")->assertJsonPath('inside', 1);
    $this->deleteJson("/api/automations/{$id}")->assertNoContent();
    expect(DB::table('automation_runs')->where('automation_rule_id', $id)->value('status'))->toBe('stopped');
    $this->getJson("/api/automations/{$id}")->assertNotFound();
});

it('otra empresa no ve ni cambia las automatizaciones ni las tareas', function () {
    $id = pasosRegla($this, $this->co, 'appointment_done', [pasoEnvio()]);
    $tarea = \App\Support\Flows\TeamTasks::create($this->co->tenant, ['title' => 'Llamar', 'customer_id' => $this->clienta->id]);
    $vecina = $this->company(['modules_off' => []]);
    $this->as($vecina->owner)->getJson("/api/automations/{$id}")->assertNotFound();
    $this->putJson("/api/automations/{$id}/steps", ['active' => false])->assertNotFound();
    $this->putJson("/api/tasks/{$tarea}", ['done' => true])->assertNotFound();
    expect($this->getJson('/api/tasks')->assertOk()->json('items'))->toBe([]);
});
