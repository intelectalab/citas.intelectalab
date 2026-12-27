<?php

use App\Support\AppointmentEvents;
use App\Support\Automations;
use App\Support\Flows\FlowEngine;
use App\Support\Flows\FlowSender;
use App\Support\Rls;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    config(['promotions.from' => 9, 'promotions.until' => 20]);
    pasosOn();
    $this->co = $this->company(['modules_off' => []]);
    $this->travelTo(Carbon::parse('2026-11-20 10:30', 'America/Lima'));
    $this->professional($this->co);
    pasosCorreo($this->co->tenant->id);
    $this->clienta = $this->customer($this->co->tenant, 'Rosa');
    pasosPermiso($this->clienta);
});

it('cambiar los pasos no cambia los de quien ya está dentro', function () {
    $id = pasosRegla($this, $this->co, 'appointment_done', [pasoEspera(60), pasoEnvio('promo', 'Texto de antes')]);
    pasosAtendida($this->co, $this->clienta);
    pasosCorre($this->co);

    $this->as($this->co->owner)->putJson("/api/automations/{$id}/steps", ['steps' => [pasoEspera(60), pasoEnvio('promo', 'Texto nuevo')]])->assertOk()->assertJsonPath('version', 2);
    $this->travel(61)->minutes();
    pasosCorre($this->co);

    expect(pasosMensajes($this->co)->pluck('subject')->all())->toBe(['Texto de antes']);

    $otra = $this->customer($this->co->tenant, 'Nora');
    pasosPermiso($otra);
    pasosAtendida($this->co, $otra);
    pasosCorre($this->co);
    $this->travel(61)->minutes();
    pasosCorre($this->co);
    expect(pasosMensajes($this->co, $otra)->pluck('subject')->all())->toBe(['Texto nuevo']);
});

it('si el proceso se cae entre el registro y el envío, el mensaje sale una sola vez', function () {
    pasosRegla($this, $this->co, 'appointment_done', [pasoEnvio('notice', 'Gracias')]);
    pasosAtendida($this->co, $this->clienta);
    $falla = true;
    DB::listen(function ($query) use (&$falla) {
        if ($falla && str_starts_with($query->sql, 'insert into "messages"')) {
            $falla = false;
            throw new RuntimeException('Se cortó la luz');
        }
    });

    pasosCorre($this->co);
    expect(pasosMensajes($this->co))->toHaveCount(0)->and(DB::table('automation_logs')->count())->toBe(0);

    $this->travel(6)->minutes();
    pasosCorre($this->co);
    pasosCorre($this->co);
    expect($falla)->toBeFalse()->and(pasosMensajes($this->co))->toHaveCount(1)->and(DB::table('automation_logs')->where('result', 'sent')->count())->toBe(1);
});

it('reservar entre el primer mensaje y el segundo detiene el segundo', function () {
    $id = pasosRegla($this, $this->co, 'days_without_visit', [pasoEnvio('promo', 'Uno'), pasoEspera(3 * 1440), ['type' => 'stop_if', 'what' => 'booked'], pasoEnvio('promo', 'Dos')], ['conditions' => ['days' => 30]]);
    $sigue = $this->customer($this->co->tenant, 'Carla');
    pasosPermiso($sigue);

    foreach ([$this->clienta, $sigue] as $persona) {
        pasosAtendida($this->co, $persona, now()->subDays(29)->subHours(20));
    }

    $this->travel(1)->days();
    pasosCorre($this->co);
    expect(pasosMensajes($this->co))->toHaveCount(2);

    $this->travel(1)->days();
    pasosCita($this->co, $this->clienta);
    $this->travel(2)->days();
    pasosCorre($this->co);

    expect(pasosMensajes($this->co, $this->clienta)->pluck('subject')->all())->toBe(['Uno'])
        ->and(pasosMensajes($this->co, $sigue)->pluck('subject')->all())->toBe(['Uno', 'Dos'])
        ->and(DB::table('automation_runs')->where('automation_rule_id', $id)->where('customer_id', $this->clienta->id)->value('stop_reason'))->toBe('booked');
});

it('mover la cita recalcula la espera y cancelarla detiene los avisos', function () {
    $id = pasosRegla($this, $this->co, 'appointment_booked', [pasoEspera(1440, 'appointment'), pasoEnvio('notice', 'Tu cita [Hora]')]);
    $cita = pasosCita($this->co, $this->clienta, ['starts_at' => now()->addDays(3)]);
    pasosCorre($this->co);
    expect(Carbon::parse(pasosDentro($id)->next_at)->equalTo(now()->addDays(2)))->toBeTrue();

    DB::table('appointments')->where('id', $cita)->update(['starts_at' => now()->addDays(5), 'ends_at' => now()->addDays(5)->addHour()]);
    pasosCorre($this->co);
    expect(Carbon::parse(pasosDentro($id)->next_at)->equalTo(now()->addDays(4)))->toBeTrue();

    $this->travel(4)->days();
    pasosCorre($this->co);
    expect(pasosMensajes($this->co))->toHaveCount(1);

    DB::table('appointments')->where('id', $cita)->update(['starts_at' => now()->addDays(4), 'ends_at' => now()->addDays(4)->addHour()]);
    pasosCorre($this->co);
    $this->travel(3)->days();
    pasosCorre($this->co);
    expect(pasosMensajes($this->co))->toHaveCount(2);

    $otra = $this->customer($this->co->tenant, 'Nora');
    $segunda = pasosCita($this->co, $otra, ['starts_at' => now()->addDays(3)]);
    pasosCorre($this->co);
    DB::table('appointments')->where('id', $segunda)->update(['status' => 'cancelled']);
    $this->travel(2)->days();
    pasosCorre($this->co);
    expect(pasosMensajes($this->co, $otra))->toHaveCount(0)
        ->and(DB::table('automation_runs')->where('appointment_id', $segunda)->value('stop_reason'))->toBe('appointment_cancelled');
});

it('una promoción nunca sale sin permiso, fuera de horario ni dos veces el mismo día', function () {
    pasosRegla($this, $this->co, 'appointment_done', [pasoEnvio('promo', 'Promo A')]);
    pasosRegla($this, $this->co, 'after_visit', [pasoEnvio('promo', 'Promo B')], ['conditions' => ['amount' => 1, 'unit' => 'hours']]);
    $sinPermiso = $this->customer($this->co->tenant, 'Sin permiso');

    $this->travelTo(Carbon::parse('2026-11-20 21:30', 'America/Lima'));
    pasosAtendida($this->co, $this->clienta);
    pasosAtendida($this->co, $sinPermiso);
    pasosCorre($this->co);
    expect(pasosMensajes($this->co))->toHaveCount(0);

    $this->travelTo(Carbon::parse('2026-11-21 08:59', 'America/Lima'));
    pasosCorre($this->co);
    expect(pasosMensajes($this->co))->toHaveCount(0);

    $this->travelTo(Carbon::parse('2026-11-21 09:01', 'America/Lima'));
    pasosCorre($this->co);
    pasosCorre($this->co);
    expect(pasosMensajes($this->co))->toHaveCount(1);

    $this->travelTo(Carbon::parse('2026-11-22 09:01', 'America/Lima'));
    pasosCorre($this->co);
    expect(pasosMensajes($this->co, $this->clienta))->toHaveCount(2)->and(pasosMensajes($this->co, $sinPermiso))->toHaveCount(0);
});

it('los avisos no esperan el horario de las promociones, pero no salen con más de 24 horas de atraso', function () {
    $id = pasosRegla($this, $this->co, 'appointment_done', [pasoEspera(600), pasoEnvio('notice', 'Aviso')]);
    pasosAtendida($this->co, $this->clienta);
    pasosCorre($this->co);
    $this->travelTo(Carbon::parse('2026-11-20 22:00', 'America/Lima'));
    pasosCorre($this->co);
    expect(pasosMensajes($this->co))->toHaveCount(1);

    $otra = $this->customer($this->co->tenant, 'Nora');
    pasosAtendida($this->co, $otra);
    pasosCorre($this->co);
    $this->travel(40)->hours();
    pasosCorre($this->co);
    expect(pasosMensajes($this->co, $otra))->toHaveCount(0)
        ->and(DB::table('automation_logs')->where('customer_id', $otra->id)->value('result'))->toBe('skipped')
        ->and(DB::table('automation_runs')->where('automation_rule_id', $id)->where('customer_id', $otra->id)->value('status'))->toBe('done');
});

it('pedir la baja y responder detienen las promociones que siguen', function () {
    $id = pasosRegla($this, $this->co, 'appointment_done', [pasoEnvio('promo', 'Uno'), pasoEspera(2880), pasoEnvio('promo', 'Dos')]);
    $responde = $this->customer($this->co->tenant, 'Carla');
    pasosPermiso($responde);
    pasosAtendida($this->co, $this->clienta);
    pasosAtendida($this->co, $responde);
    pasosCorre($this->co);

    \App\Support\Promotions::withdraw($this->co->tenant->id, [$this->clienta->id], 'unsubscribe');
    DB::table('whatsapp_conversations')->insert(['tenant_id' => $this->co->tenant->id, 'customer_id' => $responde->id, 'phone' => '51987654321', 'status' => 'open', 'last_inbound_at' => now()->addMinute(), 'created_at' => now(), 'updated_at' => now()]);
    $this->travel(2)->minutes();
    pasosCorre($this->co);

    expect(DB::table('automation_runs')->where('automation_rule_id', $id)->pluck('stop_reason', 'customer_id')->all())->toEqualCanonicalizing([$this->clienta->id => 'unsubscribed', $responde->id => 'replied']);
    $this->travel(3)->days();
    pasosCorre($this->co);
    expect(pasosMensajes($this->co))->toHaveCount(2);
});

it('apagarla detiene a quienes están dentro y encenderla no alcanza hechos pasados', function () {
    $id = pasosRegla($this, $this->co, 'appointment_done', [pasoEspera(60), pasoEnvio('notice')]);
    pasosAtendida($this->co, $this->clienta);
    pasosCorre($this->co);

    $this->as($this->co->owner)->getJson("/api/automations/{$id}")->assertOk()->assertJsonPath('inside', 1);
    $this->as($this->co->owner)->putJson("/api/automations/{$id}", ['active' => false])->assertOk()->assertJsonPath('message', 'Automatización apagada. Se detuvo para 1 persona que estaba dentro.');

    $otra = $this->customer($this->co->tenant, 'Nora');
    pasosAtendida($this->co, $otra);
    $this->travel(5)->minutes();
    $this->as($this->co->owner)->putJson("/api/automations/{$id}", ['active' => true])->assertOk();
    $this->travel(2)->hours();
    pasosCorre($this->co);
    expect(pasosMensajes($this->co))->toHaveCount(0)->and(DB::table('automation_runs')->where('automation_rule_id', $id)->count())->toBe(1);
});

it('crea la tarea, pone la etiqueta y respeta la condición', function () {
    $etiqueta = (string) \Illuminate\Support\Str::uuid();
    DB::table('customer_tags')->insert(['id' => $etiqueta, 'tenant_id' => $this->co->tenant->id, 'name' => 'Por llamar', 'color' => '#64748b', 'created_at' => now(), 'updated_at' => now()]);
    pasosRegla($this, $this->co, 'appointment_done', [
        ['type' => 'only_if', 'what' => 'condition', 'condition' => ['field' => 'visits', 'op' => 'gte', 'value' => 2]],
        ['type' => 'tag', 'action' => 'add', 'tag_id' => $etiqueta],
        ['type' => 'task', 'title' => 'Llamar para saber cómo le fue', 'assigned_to' => $this->co->owner->id, 'due_hours' => 24],
    ]);
    $nueva = $this->customer($this->co->tenant, 'Nueva');
    pasosAtendida($this->co, $this->clienta, now()->subDays(40));
    pasosAtendida($this->co, $this->clienta);
    pasosAtendida($this->co, $nueva);
    pasosCorre($this->co);
    pasosCorre($this->co);

    $tareas = DB::table('team_tasks')->get();
    expect($tareas)->toHaveCount(1)->and($tareas[0]->customer_id)->toBe($this->clienta->id)
        ->and(DB::table('customer_tag_assignments')->where('customer_tag_id', $etiqueta)->pluck('customer_id')->all())->toBe([$this->clienta->id])
        ->and(DB::table('user_notifications')->where('user_id', $this->co->owner->id)->where('type', 'customer.task')->count())->toBe(1);
});

it('las nueve de base siguen iguales sin pasos, y con pasos no salen dos veces', function () {
    $regla = fn () => DB::table('automation_rules')->where('tenant_id', $this->co->tenant->id)->where('trigger_event', 'no_show')->first();
    Automations::rules($this->co->tenant);
    $this->as($this->co->owner)->putJson('/api/automations/' . $regla()->id, ['active' => true])->assertOk();
    expect($regla()->steps)->toBeNull();

    $falta = function (object $persona) {
        $id = pasosCita($this->co, $persona, ['status' => 'no_show', 'starts_at' => now()->subDay()]);
        DB::table('appointment_status_history')->insert(['tenant_id' => $this->co->tenant->id, 'appointment_id' => $id, 'from_status' => 'confirmed', 'to_status' => 'no_show', 'created_at' => now()]);
    };
    $falta($this->clienta);
    $this->travel(2)->days();
    pasosCorre($this->co);
    expect(pasosMensajes($this->co))->toHaveCount(0);
    Automations::run($this->co->tenant->fresh(), true);
    expect(pasosMensajes($this->co))->toHaveCount(1);

    $detalle = $this->as($this->co->owner)->getJson('/api/automations/' . $regla()->id)->assertOk()->json();
    expect($detalle['by_steps'])->toBeFalse()->and(array_column($detalle['steps'], 'type'))->toBe($regla()->delay_minutes > 0 ? ['wait', 'send'] : ['send']);
    $this->as($this->co->owner)->putJson('/api/automations/' . $regla()->id . '/steps', ['steps' => [pasoEnvio('promo', 'Por pasos')]])->assertOk();

    $otra = $this->customer($this->co->tenant, 'Nora');
    pasosPermiso($otra);
    $falta($otra);
    $this->travel(5)->minutes();
    pasosCorre($this->co);
    Automations::run($this->co->tenant->fresh(), true);
    pasosCorre($this->co);
    expect(pasosMensajes($this->co, $otra)->pluck('subject')->all())->toBe(['Por pasos'])->and(pasosMensajes($this->co, $this->clienta))->toHaveCount(1);
});

it('con el interruptor apagado no hay pasos y las rutas nuevas no existen', function () {
    $id = pasosRegla($this, $this->co, 'appointment_done', [pasoEnvio('notice')]);
    pasosOn(false);
    pasosAtendida($this->co, $this->clienta);
    expect(FlowEngine::runDue())->toBe(['entered' => 0, 'steps' => 0]);
    $this->as($this->co->owner)->getJson("/api/automations/{$id}")->assertNotFound();
    $this->as($this->co->owner)->getJson('/api/automations')->assertOk()->assertJsonPath('flows', false);
});
