<?php

use App\Support\LeadCrm;
use App\Support\LeadTasks;
use App\Support\PlatformMail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    $this->admin = crmUser('Ana');
});

it('quien escribió por WhatsApp y luego se registra queda en una sola tarjeta', function () {
    $id = crmLead(['name' => 'Rosa', 'phone' => '51987654321', 'source' => 'whatsapp', 'email' => null, 'business' => null]);
    crmIncoming($id);
    crmSignup($this, ['email' => 'rosa.nueva@correo.test', 'phone' => '987 654 321'])->assertCreated();

    expect(DB::table('web_leads')->count())->toBe(1)->and(crmRow($id)->stage)->toBe('trial')->and(crmRow($id)->tenant_id)->not->toBeNull()
        ->and(crmRow($id)->email)->toBe('rosa.nueva@correo.test')->and(crmRow($id)->source)->toBe('whatsapp');
});

it('una segunda empresa con el mismo celular no se roba la tarjeta de la primera', function () {
    crmSignup($this, ['phone' => '987654321'])->assertCreated();
    crmSignup($this, ['phone' => '987654321'])->assertCreated();
    expect(DB::table('web_leads')->count())->toBe(2)->and(DB::table('web_leads')->distinct()->count('tenant_id'))->toBe(2);
});

it('una llamada contestada o un correo pasan de Nuevo a Contactado; una no contestada y una nota no', function () {
    $id = crmLead(['email' => 'rosa@correo.test']);
    $this->as($this->admin)->postJson("/api/admin/web/leads/{$id}/activity", ['kind' => 'note', 'body' => 'Interesada en salas'])->assertCreated()->assertJsonPath('lead.stage', 'new');
    $this->postJson("/api/admin/web/leads/{$id}/activity", ['kind' => 'call', 'answered' => false])->assertCreated()->assertJsonPath('lead.stage', 'new');
    $this->postJson("/api/admin/web/leads/{$id}/activity", ['kind' => 'call', 'answered' => true, 'body' => 'Pidió precios'])->assertCreated()->assertJsonPath('lead.stage', 'contacted');

    $otro = crmLead(['email' => 'luis@correo.test', 'phone' => '911222333']);
    $this->postJson("/api/admin/web/leads/{$otro}/activity", ['kind' => 'email', 'subject' => 'Hola', 'body' => 'Te cuento <b>más</b>'])->assertCreated()->assertJsonPath('lead.stage', 'contacted');
    expect(PlatformMail::$outbox)->toHaveCount(1)->and(PlatformMail::$outbox[0]['to'])->toBe('luis@correo.test')->and(PlatformMail::$outbox[0]['body'])->toContain('&lt;b&gt;');
});

it('por WhatsApp fuera de las 24 horas exige plantilla; dentro, texto libre', function () {
    crmWhatsApp();
    $id = crmLead();
    $this->as($this->admin);
    $this->postJson("/api/admin/web/leads/{$id}/activity", ['kind' => 'whatsapp', 'body' => 'Hola Rosa'])->assertUnprocessable()->assertJsonPath('code', 'WINDOW_CLOSED');
    expect(crmRow($id)->stage)->toBe('new');

    crmIncoming($id);
    $this->postJson("/api/admin/web/leads/{$id}/activity", ['kind' => 'whatsapp', 'body' => 'Hola Rosa'])->assertCreated()->assertJsonPath('lead.stage', 'contacted')->assertJsonPath('writing.window', true);

    $otro = crmLead(['phone' => '911222333']);
    $this->postJson("/api/admin/web/leads/{$otro}/activity", ['kind' => 'whatsapp', 'template' => ['name' => 'saludo', 'params' => ['Rosa']]])->assertCreated();
});

it('sin WhatsApp conectado no envía nada, pero deja anotar lo que se escribió a mano', function () {
    $id = crmLead();
    crmIncoming($id);
    $this->as($this->admin)->postJson("/api/admin/web/leads/{$id}/activity", ['kind' => 'whatsapp', 'body' => 'Hola'])->assertUnprocessable()->assertJsonValidationErrors('body');
    $this->postJson("/api/admin/web/leads/{$id}/activity", ['kind' => 'whatsapp', 'body' => 'Hola', 'manual' => true])->assertCreated()->assertJsonPath('lead.stage', 'contacted');
});

it('las tareas se separan en vencidas, de hoy y próximas, se marcan hechas y se corrigen', function () {
    $this->travelTo(Carbon::parse('2026-12-28 11:00', LeadCrm::ZONE));
    $id = crmLead();
    $this->as($this->admin);
    $late = $this->postJson("/api/admin/web/leads/{$id}/tasks", ['title' => 'Llamar', 'due_at' => '2026-12-27T23:30'])->assertCreated()->json();
    $this->postJson("/api/admin/web/leads/{$id}/tasks", ['title' => 'Escribir', 'due_at' => '2026-12-28T09:00'])->assertCreated();
    $this->postJson("/api/admin/web/leads/{$id}/tasks", ['title' => 'Visitar', 'due_at' => '2026-12-29T00:30'])->assertCreated();
    $this->postJson("/api/admin/web/leads/{$id}/tasks", ['title' => str_repeat('a', 81), 'due_at' => '2026-12-29'])->assertUnprocessable();

    $list = $this->getJson('/api/admin/web/lead-tasks')->assertOk()->json();
    expect($list['counts'])->toBe(['overdue' => 1, 'today' => 1, 'next' => 1])->and(array_column($list['items'], 'title'))->toBe(['Llamar', 'Escribir', 'Visitar'])
        ->and($late['owner_id'])->toBe($this->admin->id)->and($this->getJson("/api/admin/web/leads/{$id}")->json('lead.next_task.title'))->toBe('Llamar');

    $this->putJson("/api/admin/web/lead-tasks/{$late['id']}", ['done' => true])->assertOk();
    expect($this->getJson('/api/admin/web/lead-tasks?due=overdue')->json('items'))->toBe([])->and($this->getJson('/api/admin/web/lead-tasks?due=done')->json('items'))->toHaveCount(1);
    $this->putJson("/api/admin/web/lead-tasks/{$late['id']}", ['done' => false, 'due_at' => '2026-12-30T10:00'])->assertOk();
    $this->deleteJson("/api/admin/web/lead-tasks/{$late['id']}")->assertNoContent();
    $this->putJson("/api/admin/web/lead-tasks/{$late['id']}", ['done' => true])->assertNotFound();
});

it('la tarea vencida avisa a su responsable una sola vez al día; las sin responsable, a los administradores', function () {
    $this->travelTo(Carbon::parse('2026-12-28 08:00', LeadCrm::ZONE));
    $sara = crmUser('Sara', true);
    $id = crmLead();
    LeadTasks::create($id, 'Llamar', now()->subDay(), $sara->id);
    LeadTasks::create($id, 'Suelta', now()->addHour());
    LeadTasks::create($id, 'Mañana', now()->addDay(), $sara->id);

    $this->artisan('crm:tareas')->assertSuccessful();
    $this->artisan('crm:tareas')->assertSuccessful();

    $mine = fn ($user) => DB::table('user_notifications')->where('user_id', $user->id)->where('type', 'lead.tasks')->get();
    expect($mine($sara))->toHaveCount(1)->and($mine($sara)[0]->title)->toBe('Interesados: 1 tarea vencida')->and($mine($sara)[0]->body)->toContain('Llamar')
        ->and($mine($this->admin))->toHaveCount(1)->and($mine($this->admin)[0]->body)->toContain('Suelta')->not->toContain('Llamar');
});

it('cambiar de responsable le pasa sus tareas abiertas y no acepta a gente de una empresa', function () {
    $beto = crmUser('Beto');
    $id = crmLead(['owner_id' => $this->admin->id]);
    LeadTasks::create($id, 'Llamar', now()->addDay(), $this->admin->id);
    $this->as($this->admin)->putJson("/api/admin/web/leads/{$id}", ['owner_id' => $this->company()->owner->id])->assertUnprocessable();
    $this->putJson("/api/admin/web/leads/{$id}", ['owner_id' => $beto->id])->assertOk()->assertJsonPath('lead.owner_name', 'Beto Equipo')->assertJsonPath('tasks.0.owner_id', $beto->id);
    $this->putJson("/api/admin/web/leads/{$id}", ['phone' => null])->assertUnprocessable();
});

it('las tareas y las propuestas no se ven desde una empresa', function () {
    require_once __DIR__ . '/../Rls/helpers.php';
    $co = $this->company();
    $id = crmLead();
    LeadTasks::create($id, 'Llamar', now()->addDay());
    appRole();
    \App\Support\Rls::tenant($co->tenant->id);
    $seen = DB::table('web_lead_tasks')->count();
    superRole();
    expect($seen)->toBe(0)->and(DB::table('web_lead_tasks')->count())->toBe(1);
});
