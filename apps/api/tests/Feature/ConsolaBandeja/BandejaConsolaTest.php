<?php

use App\Support\PlatformInbox\Conversations;
use App\Support\PlatformInbox\Settings;
use App\Support\PlatformInbox\Share;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/helpers.php';

function cbSettings(array $change = []): array
{
    $now = Settings::all();

    return $change + ['categories' => array_map(fn ($c) => ['id' => $c['id'], 'name' => $c['name'], 'color' => $c['color']], $now['categories']), 'quick_replies' => [], 'rules' => [], 'share' => 'none'];
}

it('responde dentro de las 24 horas, toma la conversación y lo anota en el CRM', function () {
    cbConnect();
    $lead = crmLead();
    $row = cbWrites($this, 'Hola');
    cbSimulate();
    $ana = crmUser('Ana', true);
    $out = cbAs($this, $ana)->postJson("/api/admin/inbox/{$row->id}/messages", ['body' => 'Hola, soy Ana'])->assertCreated()->assertJsonPath('sent', true)->assertJsonPath('conversation.assignee.id', $ana->id);
    expect($out->json('messages'))->toHaveCount(2)->and($out->json('messages.1.by'))->toBe('Ana Equipo')
        ->and(DB::table('web_lead_events')->where('lead_id', $lead)->where('kind', 'whatsapp')->count())->toBe(2)
        ->and(DB::table('platform_conversations')->value('first_reply_at'))->not->toBeNull();
    expect(cbAs($this, $ana)->getJson('/api/admin/inbox?view=unanswered')->json('conversations'))->toHaveCount(0);
});

it('pasadas las 24 horas solo deja escribir con una plantilla aprobada', function () {
    cbConnect();
    $row = cbWrites($this, 'Hola');
    cbSimulate([cbTemplate(), ['status' => 'PENDING'] + cbTemplate('en_revision')]);
    $this->travel(25)->hours();
    $ana = crmUser();
    $url = "/api/admin/inbox/{$row->id}/messages";
    cbAs($this, $ana)->postJson($url, ['body' => 'Hola'])->assertUnprocessable()->assertJsonPath('code', 'WINDOW_CLOSED');
    cbAs($this, $ana)->postJson($url, ['template' => ['name' => 'en_revision', 'params' => ['Rosa']]])->assertUnprocessable();
    cbAs($this, $ana)->postJson($url, ['template' => ['name' => 'seguimiento', 'params' => []]])->assertUnprocessable();
    cbAs($this, $ana)->postJson($url, ['template' => ['name' => 'seguimiento', 'language' => 'es', 'params' => ['Rosa']]])->assertCreated();
    expect(DB::table('platform_messages')->where('direction', 'out')->value('body'))->toBe('Hola Rosa, seguimos en contacto.');
});

it('las notas y los movimientos no se envían a nadie', function () {
    cbConnect();
    $row = cbWrites($this, 'Hola');
    cbAs($this, crmUser())->postJson("/api/admin/inbox/{$row->id}/notes", ['body' => 'Llamar el lunes'])->assertCreated();
    expect(DB::table('platform_messages')->where('direction', 'out')->count())->toBe(0)
        ->and(cbAs($this, crmUser('Eva'))->getJson("/api/admin/inbox/{$row->id}")->json('notes.0.body'))->toBe('Llamar el lunes');
});

it('reparte por reglas en orden, por turnos y sin reasignar lo que ya tiene responsable', function () {
    cbConnect();
    DB::table('users')->whereNull('tenant_id')->update(['status' => 'inactive']);
    $ana = crmUser('Ana');
    $eva = crmUser('Eva', true);
    cbAs($this, $ana)->putJson('/api/admin/inbox/settings', cbSettings(['share' => 'turns', 'rules' => [['match_field' => 'source', 'match_value' => 'ad', 'assign_to' => $eva->id]]]))->assertOk();

    $ad = cbWrites($this, 'Anuncio', '51900000001', ['referral' => ['source_type' => 'ad', 'source_id' => '1', 'headline' => 'X']]);
    expect($ad->assigned_to)->toBe($eva->id);

    $given = collect(['51900000002', '51900000003', '51900000004'])->map(fn ($from) => cbWrites($this, 'Hola', $from)->assigned_to);
    expect($given->unique()->count())->toBe(2)->and($given[0])->toBe($given[2])->not->toBe($given[1]);
    expect(cbWrites($this, 'Sigo aquí', '51900000002')->assigned_to)->toBe($given[0]);
    expect(DB::table('platform_conversation_notes')->where('kind', 'event')->count())->toBe(4);
});

it('soporte ve la bandeja pero no cambia el reparto ni enciende nada', function () {
    $eva = crmUser('Eva', true);
    cbAs($this, $eva)->getJson('/api/admin/inbox/settings')->assertOk()->assertJsonPath('can_edit', false);
    cbAs($this, $eva)->putJson('/api/admin/inbox/settings', cbSettings())->assertForbidden();
    cbAs($this, $eva)->putJson('/api/admin/inbox/switches', ['sending' => true])->assertForbidden();
    cbAs($this, $eva)->getJson('/api/admin/inbox/channels')->assertForbidden();
});

it('una categoría en uso se archiva, no se borra', function () {
    cbConnect();
    $row = cbWrites($this, 'Hola');
    $ana = crmUser();
    $names = cbAs($this, $ana)->getJson('/api/admin/inbox/settings')->assertOk()->json('categories');
    expect(array_column($names, 'name'))->toBe(['Interesado', 'Soporte', 'Cobranza', 'Reclamo']);
    cbAs($this, $ana)->putJson("/api/admin/inbox/{$row->id}", ['category' => 'soporte'])->assertOk()->assertJsonPath('conversation.category.name', 'Soporte');
    $left = array_values(array_filter(cbSettings()['categories'], fn ($c) => !in_array($c['id'], ['soporte', 'cobranza'], true)));
    cbAs($this, $ana)->putJson('/api/admin/inbox/settings', cbSettings(['categories' => $left]))->assertOk();
    expect(collect(Settings::all()['categories'])->pluck('archived', 'id')->all())->toBe(['interesado' => false, 'reclamo' => false, 'soporte' => true]);
    cbAs($this, $ana)->getJson("/api/admin/inbox/{$row->id}")->assertJsonPath('conversation.category.name', 'Soporte');
});

it('un reclamo lo atiende una persona y la IA se detiene', function () {
    cbConnect();
    $row = cbWrites($this, 'Quiero reclamar');
    $ana = crmUser();
    cbAs($this, $ana)->putJson("/api/admin/inbox/{$row->id}", ['category' => 'reclamo'])->assertOk()->assertJsonPath('conversation.status', 'needs_human')->assertJsonPath('conversation.ai_enabled', false);
    cbAs($this, $ana)->putJson("/api/admin/inbox/{$row->id}", ['ai_enabled' => true])->assertUnprocessable();
});

it('pasa la conversación al CRM una sola vez', function () {
    cbPage();
    cbMeta($this, ['text' => 'Tengo un spa'])->assertOk();
    $row = DB::table('platform_conversations')->first();
    $ana = crmUser();
    cbAs($this, $ana)->postJson("/api/admin/inbox/{$row->id}/lead", ['name' => 'Rosa'])->assertUnprocessable()->assertJsonValidationErrors('phone');
    $id = cbAs($this, $ana)->postJson("/api/admin/inbox/{$row->id}/lead", ['name' => 'Rosa', 'phone' => '987654321', 'business' => 'Spa Rosa'])->assertCreated()->json('lead_id');
    cbAs($this, $ana)->postJson("/api/admin/inbox/{$row->id}/lead", ['name' => 'Rosa', 'phone' => '987654321'])->assertStatus(409);
    expect(DB::table('web_lead_events')->where('lead_id', $id)->where('kind', 'chat')->value('body'))->toContain('Tengo un spa');
});

it('lo que se escribe desde el CRM también queda en la bandeja', function () {
    cbConnect();
    $lead = crmLead();
    cbWrites($this, 'Hola');
    cbSimulate();
    DB::table('web_lead_events')->delete();
    cbAs($this, crmUser())->postJson("/api/admin/web/leads/{$lead}/activity", ['kind' => 'whatsapp', 'body' => 'Te escribo desde el CRM'])->assertSuccessful();
    expect(DB::table('platform_messages')->where('direction', 'out')->value('body'))->toBe('Te escribo desde el CRM');
});

it('al desactivar a alguien del equipo sus conversaciones quedan libres', function () {
    cbConnect();
    $row = cbWrites($this, 'Hola');
    $ana = crmUser('Ana');
    $eva = crmUser('Eva', true);
    Share::assign($row, $eva, $ana);
    cbAs($this, $ana)->putJson("/api/admin/platform-users/{$eva->id}", ['first_name' => 'Eva', 'last_name' => 'Equipo', 'email' => $eva->email, 'role' => 'saas_support', 'status' => 'inactive'])->assertOk();
    expect(DB::table('platform_conversations')->value('assigned_to'))->toBeNull();
});

it('entrega las conversaciones sin responder para el inicio de la consola', function () {
    cbConnect();
    cbWrites($this, 'Hola', '51900000001');
    cbWrites($this, 'Hola', '51900000002');
    cbAs($this, crmUser('Eva', true))->getJson('/api/admin/inbox/waiting')->assertOk()->assertJsonPath('total', 2)->assertJsonPath('items.0.name', 'Persona 001');
    expect(Conversations::waiting(1)['items'])->toHaveCount(1);
});

it('busca, filtra y pagina', function () {
    cbConnect();
    config(['inbox.page_size' => 2]);

    foreach (range(1, 5) as $n) {
        cbWrites($this, "Hola {$n}", "5190000000{$n}");
    }

    $ana = crmUser();
    $seen = [];
    $cursor = null;

    do {
        $page = cbAs($this, $ana)->getJson('/api/admin/inbox?' . http_build_query(array_filter(['cursor' => $cursor])))->assertOk();
        $seen = [...$seen, ...array_column($page->json('conversations'), 'id')];
        $cursor = $page->json('next_cursor');
    } while ($cursor);

    expect($seen)->toHaveCount(5)->and(array_unique($seen))->toHaveCount(5);
    expect(cbAs($this, $ana)->getJson('/api/admin/inbox?q=900000003')->json('conversations'))->toHaveCount(1);
    expect(cbAs($this, $ana)->getJson('/api/admin/inbox?channel=web')->json('conversations'))->toHaveCount(0);
});
