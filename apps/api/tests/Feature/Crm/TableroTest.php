<?php

use App\Models\PlatformSetting;
use App\Support\LeadCrm;
use App\Support\LeadTasks;
use App\Support\Subscriptions;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    $this->admin = crmUser('Ana');
});

it('cada columna muestra 50 tarjetas y «Ver más» trae las que faltan sin repetir ninguna', function () {
    foreach (range(1, 53) as $n) {
        crmLead(['name' => "Persona {$n}", 'phone' => '9' . str_pad((string) $n, 8, '0', STR_PAD_LEFT), 'monthly_value' => 10]);
    }

    $board = $this->as($this->admin)->getJson('/api/admin/web/leads')->assertOk()->json();
    $new = collect($board['columns'])->firstWhere('stage', 'new');
    expect(array_column($board['columns'], 'stage'))->toBe(['new', 'contacted', 'demo', 'trial', 'paid', 'lost'])
        ->and($new['items'])->toHaveCount(50)->and($new['count'])->toBe(53)->and($new['value'])->toBe('530.00');

    $more = $this->getJson('/api/admin/web/leads?stage=new&cursor=' . urlencode($new['next_cursor']))->assertOk()->json('columns.0');
    expect($more['items'])->toHaveCount(3)->and($more['next_cursor'])->toBeNull()
        ->and(array_unique(array_merge(array_column($new['items'], 'id'), array_column($more['items'], 'id'))))->toHaveCount(53);

    $this->getJson('/api/admin/web/leads?stage=new&cursor=basura')->assertOk();
});

it('dos personas que mueven la misma tarjeta no pisan el cambio', function () {
    $id = crmLead();
    $this->as($this->admin)->putJson("/api/admin/web/leads/{$id}/stage", ['stage' => 'contacted', 'from' => 'new'])->assertOk();
    $this->as(crmUser('Beto'))->putJson("/api/admin/web/leads/{$id}/stage", ['stage' => 'demo', 'from' => 'new'])
        ->assertStatus(409)->assertJsonPath('code', 'STAGE_CHANGED')->assertJsonPath('lead.stage', 'contacted');

    expect(crmRow($id)->stage)->toBe('contacted');
});

it('«En prueba» y «Pagó» no se eligen a mano y quien está en prueba solo puede pasar a perdido', function () {
    $id = crmLead();
    $this->as($this->admin)->putJson("/api/admin/web/leads/{$id}/stage", ['stage' => 'trial'])->assertUnprocessable();
    $this->putJson("/api/admin/web/leads/{$id}/stage", ['stage' => 'paid'])->assertUnprocessable();

    $co = $this->company(['trial' => true]);
    DB::table('web_leads')->where('id', $id)->update(['tenant_id' => $co->tenant->id, 'stage' => 'trial', 'trial_at' => now()]);
    $this->putJson("/api/admin/web/leads/{$id}/stage", ['stage' => 'contacted'])->assertUnprocessable();
    $this->putJson("/api/admin/web/leads/{$id}/stage", ['stage' => 'lost', 'reason' => 'Precio'])->assertOk()->assertJsonPath('lead.moves', ['trial']);
    $this->putJson("/api/admin/web/leads/{$id}/stage", ['stage' => 'trial'])->assertOk();

    DB::table('web_leads')->where('id', $id)->update(['stage' => 'paid', 'paid_at' => now()]);
    $this->putJson("/api/admin/web/leads/{$id}/stage", ['stage' => 'lost', 'reason' => 'Precio'])->assertUnprocessable();
});

it('perder pide un motivo de la lista, cierra sus tareas y puede dejar un recordatorio a 60 días', function () {
    $id = crmLead();
    LeadTasks::create($id, 'Llamar', now()->addDay(), $this->admin->id, $this->admin);
    $this->as($this->admin)->putJson("/api/admin/web/leads/{$id}/stage", ['stage' => 'lost'])->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->putJson("/api/admin/web/leads/{$id}/stage", ['stage' => 'lost', 'reason' => 'Porque sí'])->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->putJson("/api/admin/web/leads/{$id}/stage", ['stage' => 'lost', 'reason' => 'Precio', 'remind' => true])->assertOk();

    $open = DB::table('web_lead_tasks')->where('lead_id', $id)->whereNull('done_at')->get();
    expect($open)->toHaveCount(1)->and($open[0]->title)->toBe(LeadTasks::COME_BACK)
        ->and(\Illuminate\Support\Carbon::parse($open[0]->due_at)->setTimezone(LeadCrm::ZONE)->toDateString())->toBe(now(LeadCrm::ZONE)->addDays(60)->toDateString());
});

it('mover a Demostración sin fecha deja la tarea de fijarla y, con fecha, la de hacerla', function () {
    $id = crmLead(['owner_id' => $this->admin->id]);
    $this->as($this->admin)->putJson("/api/admin/web/leads/{$id}/stage", ['stage' => 'demo'])->assertOk();
    expect(DB::table('web_lead_tasks')->where('lead_id', $id)->whereNull('done_at')->pluck('title')->all())->toBe([LeadTasks::SET_DEMO]);

    $this->putJson("/api/admin/web/leads/{$id}", ['demo_at' => now(LeadCrm::ZONE)->addDays(2)->format('Y-m-d') . 'T16:00'])->assertOk();
    $task = DB::table('web_lead_tasks')->where('lead_id', $id)->whereNull('done_at')->get();
    expect($task)->toHaveCount(1)->and($task[0]->title)->toBe(LeadTasks::DO_DEMO)
        ->and(\Illuminate\Support\Carbon::parse($task[0]->due_at)->setTimezone(LeadCrm::ZONE)->format('H:i'))->toBe('16:00');

    $otro = crmLead(['phone' => '911222333']);
    $this->putJson("/api/admin/web/leads/{$otro}", ['demo_at' => now(LeadCrm::ZONE)->addDay()->format('Y-m-d') . 'T10:00'])->assertOk()->assertJsonPath('lead.stage', 'demo');
});

it('el interés sale de señales reales, trae sus motivos y los puntajes se cambian desde la consola', function () {
    $id = crmLead(['source' => 'demo', 'professionals' => 5, 'monthly_value' => 299]);
    $lead = $this->as($this->admin)->getJson("/api/admin/web/leads/{$id}")->assertOk()->json('lead');
    expect($lead['score'])->toBe(65)->and($lead['interest'])->toBe('hot')
        ->and($lead['score_reasons'])->toBe(['Pidió una demostración', 'Tiene 3 o más personas atendiendo', 'Le interesa un plan de S/ 299 o más']);

    crmIncoming($id);
    DB::table('web_leads')->where('id', $id)->update(['updated_at' => now()->subDays(8)]);
    expect($this->getJson("/api/admin/web/leads/{$id}")->json('lead.score'))->toBe(60);

    $this->putJson('/api/admin/web/leads/settings', ['settings' => ['points' => ['demo' => 0]]])->assertOk();
    $lead = $this->getJson("/api/admin/web/leads/{$id}")->json('lead');
    expect($lead['score'])->toBe(30)->and($lead['interest'])->toBe('cold')->and($lead['score_reasons'])->not->toContain('Pidió una demostración');
});

it('los filtros buscan por nombre, celular, rubro, canal, responsable y vencimiento', function () {
    $a = crmLead(['name' => 'Lucía', 'phone' => '+51 999 111 222', 'owner_id' => $this->admin->id, 'utm' => ['source' => 'ig']]);
    $b = crmLead(['name' => 'Marcos', 'phone' => '988777666', 'business_type' => 'dental', 'source' => 'demo']);
    LeadTasks::create($a, 'Llamar', now()->subDays(2), $this->admin->id, $this->admin);
    $ids = fn (string $query) => collect($this->as($this->admin)->getJson("/api/admin/web/leads?view=list&{$query}")->assertOk()->json('data'))->pluck('id')->all();

    expect($ids('q=luc%C3%ADa'))->toBe([$a])->and($ids('q=999111'))->toBe([$a])->and($ids('q=%25'))->toBe([])
        ->and($ids('business_type=dental'))->toBe([$b])->and($ids('channel=instagram'))->toBe([$a])->and($ids('channel=demo'))->toBe([$b])
        ->and($ids("owner_id={$this->admin->id}"))->toBe([$a])->and($ids('owner_id=none'))->toBe([$b])
        ->and($ids('due=late'))->toBe([$a])->and($ids('due=none'))->toBe([$b])->and($ids('due=today'))->toBe([])
        ->and($ids('sort=name&dir=asc'))->toBe([$a, $b]);
});

it('las cifras y los resultados cuadran con el embudo de siempre', function () {
    foreach ([['source' => 'demo'], ['source' => 'registro', 'phone' => '911111111'], ['source' => 'contacto', 'phone' => '922222222', 'utm' => ['source' => 'facebook']]] as $values) {
        crmLead($values + ['monthly_value' => 100]);
    }
    $lost = crmLead(['phone' => '933333333']);
    $this->as($this->admin)->putJson("/api/admin/web/leads/{$lost}/stage", ['stage' => 'lost', 'reason' => 'Precio'])->assertOk();
    DB::table('web_leads')->where('source', 'registro')->update(['stage' => 'paid', 'trial_at' => now(), 'paid_at' => now()]);

    $summary = $this->getJson('/api/admin/web/leads')->json('summary');
    expect($summary['open'])->toBe(2)->and($summary['monthly_value'])->toBe('200.00')->and($summary['without_task'])->toBe(2)->and($summary['paid_rate'])->toEqual(25.0);

    $results = $this->getJson('/api/admin/web/leads/results')->assertOk()->json();
    $funnel = $this->getJson("/api/admin/web/funnel?from={$results['from']}&to={$results['to']}")->assertOk()->json();
    expect($results['funnel'])->toBe($funnel['steps'])
        ->and(array_sum(array_column($results['channels'], 'leads')))->toBe($funnel['steps'][1]['value'])
        ->and(array_sum(array_column($results['channels'], 'paid')))->toBe($funnel['steps'][3]['value'])
        ->and($results['lost_reasons'])->toBe([['reason' => 'Precio', 'total' => 1]])
        ->and(collect($results['durations'])->pluck('label')->all())->toContain('Responder');
});

it('exportar es solo de administradores, respeta los filtros y queda en la bitácora', function () {
    crmLead(['name' => 'Lucía']);
    crmLead(['name' => '=2+2', 'phone' => '911222333', 'business_type' => 'dental']);
    $this->as(crmUser('Sara', true))->getJson('/api/admin/web/leads')->assertOk();
    $this->getJson('/api/admin/web/leads/export')->assertForbidden();
    $this->putJson('/api/admin/web/leads/settings', ['settings' => ['idle_days' => 3]])->assertForbidden();
    expect(DB::table('audit_events')->where('action', 'data.export')->count())->toBe(0);

    $this->as($this->admin)->get('/api/admin/web/leads/export?business_type=dental')->assertOk()->assertHeader('content-disposition', 'attachment; filename="Interesados.xlsx"');
    $event = DB::table('audit_events')->where('action', 'data.export')->first();
    expect(json_decode($event->after_data, true)['rows'] ?? null)->toBe(1)->and($event->after_data)->not->toContain('911222333');

    app('auth')->forgetGuards();
    $this->as($this->company()->owner)->getJson('/api/admin/web/leads/export')->assertForbidden();
});

it('quien recibe los pedidos se guarda con al menos una forma de aviso y solo con alguien del equipo', function () {
    $owner = $this->company()->owner;
    $save = fn (array $values) => $this->as($this->admin)->putJson('/api/admin/web/leads/settings', ['recipients' => $values]);
    $save(['mode' => 'person', 'user_id' => $owner->id, 'whatsapp' => true, 'email' => true])->assertUnprocessable();
    $save(['mode' => 'person', 'whatsapp' => true, 'email' => true])->assertUnprocessable()->assertJsonValidationErrors('recipients.user_id');
    $save(['mode' => 'turns', 'whatsapp' => false, 'email' => false])->assertUnprocessable()->assertJsonValidationErrors('recipients.email');
    $save(['mode' => 'person', 'user_id' => $this->admin->id, 'whatsapp' => false, 'email' => true])->assertOk()->assertJsonPath('recipients.user_id', $this->admin->id);
    expect(PlatformSetting::value('crm.demo_recipients')['mode'])->toBe('person')->and(DB::table('audit_events')->where('action', 'web.crm_settings')->count())->toBe(1);
});

it('al pagar, el interesado pasa solo a Pagó con el valor real de su plan', function () {
    $id = crmLead(['email' => 'nuevo@correo.test']);
    crmSignup($this, ['email' => 'nuevo@correo.test'])->assertCreated();
    expect(crmRow($id)->stage)->toBe('trial');
    Subscriptions::recordPayment(Subscriptions::latest(crmRow($id)->tenant_id), []);
    expect(crmRow($id)->stage)->toBe('paid')->and((float) crmRow($id)->monthly_value)->toBe(299.0);
});
