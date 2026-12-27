<?php

use App\Support\Inbox\InboxSettings;
use App\Support\Inbox\Refs;
use App\Support\Inbox\Share;
use App\Support\Rls;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    Http::preventStrayRequests();
    \Illuminate\Support\Facades\Storage::fake(\App\Support\Files::name());
    $this->co = $this->company();
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    DB::table('customers')->where('id', $this->clienta->id)->update(['phone' => '987654321', 'heard_from' => null]);
});

describe('categorías, respuestas y reglas', function () {
    it('trae las cinco de fábrica, guarda cambios juntos y archiva la que tiene uso', function () {
        $first = $this->as($this->co->owner)->getJson('/api/inbox/settings')->assertOk()->json();
        expect(collect($first['categories'])->pluck('name')->all())->toBe(['Quiere reservar', 'Pregunta precio', 'Cambiar cita', 'Reclamo', 'Después de atención'])
            ->and($first['share'])->toBe('none');
        $used = $first['categories'][1]['id'];
        $conversation = bdConversation($this, ['category_id' => $used]);
        $keep = [['id' => $first['categories'][3]['id'], 'name' => 'Queja', 'color' => '#FFD0CA'], ['id' => 'nueva-1', 'name' => 'Convenios', 'color' => '#cdf1fa']];

        $saved = $this->as($this->co->owner)->putJson('/api/inbox/settings', ['categories' => $keep, 'quick_replies' => [['shortcut' => '/horario', 'body' => 'Atendemos de 9 a 7.']], 'rules' => [['match_field' => 'category', 'match_value' => 'nueva-1', 'assign_to' => null]], 'share' => 'turns'])->assertOk()->json();

        expect(collect($saved['categories'])->pluck('name')->all())->toBe(['Queja', 'Convenios'])
            ->and($saved['categories'][0]['is_complaint'])->toBeTrue()
            ->and($saved['quick_replies'][0]['shortcut'])->toBe('horario')
            ->and($saved['rules'][0]['match_value'])->toBe($saved['categories'][1]['id'])
            ->and($saved['share'])->toBe('turns')
            ->and(DB::table('conversation_categories')->where('id', $used)->value('archived_at'))->not->toBeNull()
            ->and(DB::table('conversation_categories')->where('id', $first['categories'][0]['id'])->exists())->toBeFalse()
            ->and(bdRow($conversation)->category_id)->toBe($used);
    });

    it('no pasa de 20 categorías ni de 50 respuestas y no deja cambiar sin permiso', function () {
        $many = fn (int $n) => array_map(fn ($i) => ['name' => "C{$i}", 'color' => '#CDF1FA'], range(1, $n));
        $quick = fn (int $n) => array_map(fn ($i) => ['shortcut' => "r{$i}", 'body' => 'x'], range(1, $n));
        $body = ['quick_replies' => [], 'rules' => [], 'share' => 'none'];
        $this->as($this->co->owner)->putJson('/api/inbox/settings', ['categories' => $many(20)] + $body)->assertOk();
        $this->as($this->co->owner)->putJson('/api/inbox/settings', ['categories' => $many(21)] + $body)->assertUnprocessable()->assertJsonValidationErrors('categories');
        $this->as($this->co->owner)->putJson('/api/inbox/settings', ['categories' => [], 'quick_replies' => $quick(51)] + $body)->assertUnprocessable()->assertJsonValidationErrors('quick_replies');
        $this->as($this->co->owner)->putJson('/api/inbox/settings', ['categories' => [['name' => 'Uno'], ['name' => 'uno']]] + $body)->assertUnprocessable();
        $this->as($this->staff($this->co, 'cashier'))->putJson('/api/inbox/settings', ['categories' => []] + $body)->assertForbidden();
    });
});

describe('origen', function () {
    beforeEach(fn () => bdWhatsApp($this));

    it('un aviso con referral muestra «Anuncio de Meta» y su título; sin él, «Escribió directo»', function () {
        $ad = bdInbound($this, 'Hola', ['referral' => ['source_type' => 'ad', 'source_id' => '120', 'source_url' => 'https://fb.me/x', 'headline' => 'Limpieza a S/ 80', 'ctwa_clid' => 'clid']]);
        $direct = bdInbound($this, 'Buenas', [], '51911111111');
        $list = collect($this->as($this->co->owner)->getJson('/api/whatsapp/conversations')->assertOk()->json('conversations'))->keyBy('id');

        expect($list[$ad->id]['source_label'])->toBe('Anuncio de Meta')
            ->and($list[$ad->id]['source_detail']['headline'])->toBe('Limpieza a S/ 80')
            ->and($list[$direct->id]['source_label'])->toBe('Escribió directo')
            ->and(DB::table('customers')->where('id', $this->clienta->id)->value('heard_from'))->toBe('Anuncio de Meta');
    });

    it('reconoce la referencia del micrositio y del QR, y no adivina si la borran', function () {
        $qr = bdInbound($this, Refs::text($this->co->tenant, 'qr'), [], '51911111112');
        $site = bdInbound($this, Refs::text($this->co->tenant, 'microsite'), [], '51911111113');
        $none = bdInbound($this, 'Hola, vengo de su página web y quiero más información.', [], '51911111114');
        $wrong = bdInbound($this, 'Hola (ref ZZZZ9)', [], '51911111115');

        expect([$qr->source, $site->source, $none->source, $wrong->source])->toBe(['qr', 'microsite', 'direct', 'direct']);
    });

    it('se fija con el primer mensaje y no cambia, ni pisa «Cómo nos conoció»', function () {
        DB::table('customers')->where('id', $this->clienta->id)->update(['heard_from' => 'Por una amiga']);
        $first = bdInbound($this, Refs::text($this->co->tenant, 'qr'));
        DB::table('whatsapp_conversations')->where('id', $first->id)->update(['status' => 'closed']);
        $again = bdInbound($this, 'Otra vez', ['referral' => ['source_type' => 'ad', 'source_id' => '9', 'headline' => 'Otro']]);

        expect($again->source)->toBe('qr')->and($again->status)->toBe('open')
            ->and(DB::table('customers')->where('id', $this->clienta->id)->value('heard_from'))->toBe('Por una amiga');
    });

    it('cuenta como campaña si responde ese mensaje o escribe hasta 72 horas después', function () {
        $campaign = (string) Str::uuid();
        $message = fn (string $phone, string $provider, $at) => DB::table('messages')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'kind' => 'campaign', 'channel' => 'whatsapp', 'to_address' => $phone, 'body' => 'Promo', 'status' => 'sent', 'provider_message_id' => $provider, 'entity_type' => 'campaign', 'entity_id' => $campaign, 'sent_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
        $message('51922222221', 'wamid.C1', now()->subDays(10));
        $message('51922222222', 'wamid.C2', now()->subHours(71));
        $message('51922222223', 'wamid.C3', now()->subHours(73));

        expect(bdInbound($this, 'Sí', ['context' => ['id' => 'wamid.C1']], '51922222221')->source)->toBe('campaign')
            ->and(bdInbound($this, 'Hola', [], '51922222222')->source)->toBe('campaign')
            ->and(bdInbound($this, 'Hola', [], '51922222223')->source)->toBe('direct');
    });

    it('el mismo aviso repetido deja un solo mensaje', function () {
        bdInbound($this, 'Hola', [], '51987654321', 'wamid.REPETIDO');
        $row = bdInbound($this, 'Hola', [], '51987654321', 'wamid.REPETIDO');
        expect(DB::table('whatsapp_messages')->where('conversation_id', $row->id)->count())->toBe(1)->and($row->unread)->toBe(1);
    });
});

describe('responsable y reparto', function () {
    it('por turnos, por regla y a quien tiene menos abiertas', function () {
        bdWhatsApp($this);
        $a = $this->staff($this->co, 'reception', null, 'Rosa Uno');
        $b = $this->staff($this->co, 'reception', null, 'Rita Dos');
        bdShare($this, 'turns', [['match_field' => 'source', 'match_value' => 'qr', 'assign_to' => $b->id]]);
        $ids = collect([$this->co->owner->id, $a->id, $b->id])->sort()->values()->all();

        $turns = array_map(fn ($i) => bdInbound($this, 'Hola', [], "5193333330{$i}")->assigned_to, [1, 2, 3, 4]);
        expect($turns)->toBe([$ids[0], $ids[1], $ids[2], $ids[0]])
            ->and(bdInbound($this, Refs::text($this->co->tenant, 'qr'), [], '51933333309')->assigned_to)->toBe($b->id);

        DB::table('whatsapp_conversations')->where('tenant_id', $this->co->tenant->id)->update(['assigned_to' => $a->id]);
        bdConversation($this, ['assigned_to' => $b->id]);
        bdShare($this, 'least');
        expect(bdInbound($this, 'Hola', [], '51933333310')->assigned_to)->toBe($this->co->owner->id)
            ->and(DB::table('user_notifications')->where('user_id', $b->id)->where('type', 'inbox.assigned')->exists())->toBeTrue()
            ->and(DB::table('conversation_notes')->where('kind', 'event')->where('body', 'like', '%por turnos%')->count())->toBe(4);
    });

    it('no reparte de nuevo lo asignado y de fábrica deja sin responsable', function () {
        bdWhatsApp($this);
        $row = bdInbound($this, 'Hola');
        expect($row->assigned_to)->toBeNull();
        bdShare($this);
        $row = bdInbound($this, 'Sigo aquí');
        $first = $row->assigned_to;
        $this->staff($this->co, 'reception');
        expect($first)->toBe($this->co->owner->id)->and(bdInbound($this, 'Hola de nuevo')->assigned_to)->toBe($first);
    });

    it('solo reparte a quien está en su horario y trabaja en la sede', function () {
        bdWhatsApp($this);
        DB::table('users')->where('id', $this->co->owner->id)->update(['status' => 'inactive']);
        $other = $this->branch($this->co, 'Sede Dos');
        $this->staff($this->co, 'reception', $other, 'De Otra Sede');
        $here = $this->staff($this->co, 'reception', $this->co->branch, 'De Esta Sede');
        $service = $this->servicePriced($this->co->tenant, 50);
        $pro = $this->professional($this->co);
        DB::table('users')->where('id', $this->co->owner->id)->update(['status' => 'active']);
        $this->book($this->co, $this->clienta, $service, $pro, $this->at($this->co->tenant))->assertSuccessful();
        DB::table('users')->where('id', $this->co->owner->id)->update(['status' => 'inactive']);
        $id = bdConversation($this, ['customer_id' => $this->clienta->id]);
        InboxSettings::put($this->co->tenant->id, ['inbox.share' => 'turns']);
        expect(Share::run($this->co->tenant, $id))->toBe($here->id);

        DB::table('holidays')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'branch_id' => null, 'date' => now($this->co->tenant->zone())->toDateString(), 'name' => 'Feriado', 'closed' => true]);
        expect(Share::run($this->co->tenant, bdConversation($this)))->toBeNull();
    });

    it('quien responde primero queda como responsable y confirma la categoría sugerida', function () {
        bdWhatsApp($this);
        $row = bdInbound($this, 'Hola');
        DB::table('whatsapp_conversations')->where('id', $row->id)->update(['category_id' => bdCategory($this, 'Pregunta precio'), 'category_suggested' => true]);
        $rosa = $this->staff($this->co, 'reception', null, 'Rosa Uno');
        $this->as($rosa)->postJson("/api/whatsapp/conversations/{$row->id}/reply", ['body' => 'Hola, dime.'])->assertOk();
        $this->as($this->co->owner)->postJson("/api/whatsapp/conversations/{$row->id}/reply", ['body' => 'Yo también.'])->assertOk();
        $fresh = bdRow($row->id);
        expect($fresh->assigned_to)->toBe($rosa->id)->and($fresh->first_reply_at)->not->toBeNull()->and($fresh->category_suggested)->toBeFalse();
    });

    it('asignar a otro pide permiso y avisa; tomar una libre no', function () {
        $rosa = $this->staff($this->co, 'reception', null, 'Rosa Uno');
        $rita = $this->staff($this->co, 'reception', null, 'Rita Dos');
        DB::table('role_permissions')->whereIn('role_id', $rosa->roles()->pluck('roles.id'))->whereIn('permission_id', DB::table('permissions')->where('name', 'messages.edit')->pluck('id'))->delete();
        $id = bdConversation($this);
        $this->as($rosa)->putJson("/api/whatsapp/conversations/{$id}", ['assigned_to' => $rita->id])->assertForbidden();
        $this->as($rosa)->putJson("/api/whatsapp/conversations/{$id}", ['assigned_to' => $rosa->id])->assertOk()->assertJsonPath('conversation.assignee.name', 'Rosa Uno');
        $this->as($this->co->owner)->putJson("/api/whatsapp/conversations/{$id}", ['assigned_to' => $rita->id])->assertOk();
        expect(bdRow($id)->assigned_to)->toBe($rita->id)
            ->and(DB::table('user_notifications')->where('user_id', $rita->id)->where('type', 'inbox.assigned')->count())->toBe(1);
    });

    it('al desactivar a una persona, sus abiertas se reparten de nuevo', function () {
        $rosa = $this->staff($this->co, 'reception');
        $open = bdConversation($this, ['assigned_to' => $rosa->id]);
        $closed = bdConversation($this, ['assigned_to' => $rosa->id, 'status' => 'closed']);
        bdShare($this);
        $this->as($this->co->owner);
        $rosa->fresh()->forceFill(['status' => 'inactive'])->save();
        expect(bdRow($open)->assigned_to)->toBe($this->co->owner->id)->and(bdRow($closed)->assigned_to)->toBe($rosa->id);
    });
});

describe('quién ve qué', function () {
    it('con «solo las suyas», una ajena responde 404 en todas las rutas', function () {
        $pro = $this->staff($this->co, 'professional');
        $mine = bdConversation($this, ['assigned_to' => $pro->id]);
        $free = bdConversation($this);
        $foreign = bdConversation($this, ['assigned_to' => $this->co->owner->id]);
        $message = (string) Str::uuid();
        DB::table('whatsapp_messages')->insert(['id' => $message, 'tenant_id' => $this->co->tenant->id, 'conversation_id' => $foreign, 'direction' => 'in', 'type' => 'other', 'body' => '[Imagen]', 'status' => 'received', 'media_path' => 'whatsapp/x.jpg', 'media_mime' => 'image/jpeg']);
        \App\Support\Files::disk()->put('whatsapp/x.jpg', 'x');
        $role = $pro->roles()->value('roles.id');
        DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('name', 'messages.reply')->value('id')]);

        $seen = collect($this->as($pro->fresh())->getJson('/api/whatsapp/conversations')->assertOk()->json('conversations'))->pluck('id')->sort()->values()->all();
        expect($seen)->toBe(collect([$mine, $free])->sort()->values()->all());
        $this->as($pro->fresh())->getJson("/api/whatsapp/conversations/{$mine}")->assertOk();
        $this->as($pro->fresh())->getJson("/api/whatsapp/conversations/{$foreign}")->assertNotFound();
        $this->as($pro->fresh())->putJson("/api/whatsapp/conversations/{$foreign}", ['category_id' => null])->assertNotFound();
        $this->as($pro->fresh())->postJson("/api/whatsapp/conversations/{$foreign}/notes", ['body' => 'x'])->assertNotFound();
        $this->as($pro->fresh())->postJson("/api/whatsapp/conversations/{$foreign}/reply", ['body' => 'x'])->assertNotFound();
        $this->as($pro->fresh())->postJson("/api/whatsapp/conversations/{$foreign}/resolve")->assertNotFound();
        $this->as($pro->fresh())->postJson("/api/whatsapp/conversations/{$foreign}/assistant")->assertNotFound();
        $this->as($pro->fresh())->getJson("/api/whatsapp/messages/{$message}/media")->assertNotFound();
        $this->as($this->staff($this->co, 'warehouse'))->getJson('/api/whatsapp/conversations')->assertForbidden();
    });

    it('otra empresa no ve nada y las tablas nuevas tienen su candado por empresa', function () {
        $id = bdConversation($this);
        $other = $this->company();
        $this->as($other->owner)->getJson("/api/whatsapp/conversations/{$id}")->assertNotFound();
        foreach (['conversation_categories', 'conversation_notes', 'quick_replies', 'conversation_rules'] as $table) {
            expect(DB::selectOne('SELECT relrowsecurity AS on FROM pg_class WHERE relname = ?', [$table])->on)->toBeTrue();
        }
    });

    it('filtra por vista, categoría, origen y persona, y pagina sin repetir', function () {
        config(['inbox.page_size' => 2]);
        $owner = $this->co->owner;
        $category = bdCategory($this, 'Quiere reservar');
        $mine = bdConversation($this, ['assigned_to' => $owner->id, 'category_id' => $category, 'source' => 'qr', 'last_inbound_at' => now()]);
        $free = bdConversation($this, ['channel' => 'instagram', 'phone' => null, 'external_id' => '1', 'contact_name' => 'Zoe']);
        $closed = bdConversation($this, ['status' => 'closed']);
        $third = bdConversation($this, ['assigned_to' => $this->staff($this->co, 'reception')->id]);
        $get = fn (string $query) => $this->as($owner)->getJson('/api/whatsapp/conversations?' . $query)->assertOk()->json();
        $ids = fn (string $query) => collect($get($query)['conversations'])->pluck('id')->all();

        expect($ids('view=mine'))->toBe([$mine])->and($ids('view=unassigned'))->toBe([$free])->and($ids('view=closed'))->toBe([$closed])
            ->and($ids('view=unanswered'))->toBe([$mine])->and($ids("category_id={$category}"))->toBe([$mine])->and($ids('source=qr'))->toBe([$mine])
            ->and($ids('channel=instagram'))->toBe([$free])->and($ids('q=zoe'))->toBe([$free])
            ->and($get('')['counts'])->toBe(['all' => 3, 'mine' => 1, 'unassigned' => 1, 'unanswered' => 1, 'closed' => 1]);
        $page = $get('');
        $rest = $ids('cursor=' . urlencode($page['next_cursor']));
        expect([...collect($page['conversations'])->pluck('id')->all(), ...$rest])->toHaveCount(3)->toContain($mine, $free, $third);
    });
});

describe('notas internas', function () {
    it('una nota no genera ninguna llamada a Meta ni se vuelve mensaje', function () {
        bdWhatsApp($this, false);
        Http::fake(['https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.OUT']]])]);
        $row = bdInbound($this, 'Hola');
        $before = Http::recorded()->count();
        $note = $this->as($this->co->owner)->postJson("/api/whatsapp/conversations/{$row->id}/notes", ['body' => 'Ojo: siempre llega tarde.'])->assertCreated()->json();

        expect($note)->toHaveKeys(['id', 'body', 'user', 'created_at'])->and(Http::recorded()->count())->toBe($before)
            ->and(DB::table('whatsapp_messages')->where('conversation_id', $row->id)->where('direction', 'out')->count())->toBe(0)
            ->and(DB::table('messages')->where('tenant_id', $this->co->tenant->id)->where('body', 'like', '%tarde%')->exists())->toBeFalse();
        $thread = $this->as($this->co->owner)->getJson("/api/whatsapp/conversations/{$row->id}")->json();
        expect(collect($thread['notes'])->pluck('body')->all())->toContain('Ojo: siempre llega tarde.')
            ->and(collect($thread['messages'])->pluck('body')->all())->not->toContain('Ojo: siempre llega tarde.');
    });

    it('las de otra sede no se leen ni se escriben', function () {
        $service = $this->servicePriced($this->co->tenant, 50);
        $this->book($this->co, $this->clienta, $service, $this->professional($this->co), $this->at($this->co->tenant))->assertSuccessful();
        $id = bdConversation($this, ['customer_id' => $this->clienta->id]);
        $this->as($this->co->owner)->postJson("/api/whatsapp/conversations/{$id}/notes", ['body' => 'Privado de la sede'])->assertCreated();
        $far = $this->staff($this->co, 'reception', $this->branch($this->co));
        $thread = $this->as($far)->getJson("/api/whatsapp/conversations/{$id}")->assertOk()->json();
        expect(collect($thread['notes'])->where('kind', 'note')->all())->toBe([])->and($thread['can']['note'])->toBeFalse();
        $this->as($far)->postJson("/api/whatsapp/conversations/{$id}/notes", ['body' => 'x'])->assertForbidden();
    });

    it('al borrar los datos del cliente también se van las notas y el origen', function () {
        $id = bdConversation($this, ['customer_id' => $this->clienta->id, 'source_detail' => json_encode(['headline' => 'Anuncio'])]);
        $this->as($this->co->owner)->postJson("/api/whatsapp/conversations/{$id}/notes", ['body' => 'Dato personal'])->assertCreated();
        $erase = new ReflectionMethod(\App\Support\CustomerRecords::class, 'erasePersonalTrail');
        $erase->invoke(null, $this->clienta->fresh());
        expect(DB::table('conversation_notes')->where('conversation_id', $id)->where('kind', 'note')->value('body'))->not->toContain('Dato personal')
            ->and(bdRow($id)->source_detail)->toBeNull();
    });
});

it('cambiar la categoría queda anotado y un reclamo pasa a una persona', function () {
    $id = bdConversation($this);
    $this->as($this->co->owner)->putJson("/api/whatsapp/conversations/{$id}", ['category_id' => bdCategory($this, 'Reclamo')])->assertOk()->assertJsonPath('conversation.category.name', 'Reclamo');
    expect(bdRow($id)->status)->toBe('needs_human')->and(DB::table('audit_events')->where('action', 'inbox.categorized')->where('entity_id', $id)->exists())->toBeTrue();
    $this->as($this->co->owner)->putJson("/api/whatsapp/conversations/{$id}", ['status' => 'closed'])->assertOk();
    expect(bdRow($id)->status)->toBe('closed');
});

it('«De dónde llegan» suma conversaciones, reservas hasta 7 días, ventas e inversión, sin contar dos veces', function () {
    $owner = $this->co->owner;
    $service = $this->servicePriced($this->co->tenant, 100);
    $pro = $this->professional($this->co);
    $start = now($this->co->tenant->zone())->startOfMonth()->addHours(10);
    $this->travelTo(now()->max($start->copy()->addHours(2)));
    $at = now()->subHour();
    bdConversation($this, ['customer_id' => $this->clienta->id, 'source' => 'ad', 'source_detail' => json_encode(['source_id' => '77', 'headline' => 'Promo uñas']), 'first_inbound_at' => $at, 'created_at' => $at]);
    bdConversation($this, ['customer_id' => $this->clienta->id, 'channel' => 'email', 'phone' => null, 'email' => 'l@x.test', 'source' => 'direct', 'first_inbound_at' => $at->copy()->subMinutes(5), 'created_at' => $at]);
    bdConversation($this, ['source' => 'ad', 'source_detail' => json_encode(['source_id' => '77', 'headline' => 'Promo uñas']), 'first_inbound_at' => $at]);
    $this->book($this->co, $this->clienta, $service, $pro, $this->at($this->co->tenant))->assertSuccessful();
    $appointment = DB::table('appointments')->where('customer_id', $this->clienta->id)->first();
    $this->as($owner)->putJson('/api/inbox/spend', ['source' => 'ad', 'month' => now($this->co->tenant->zone())->format('Y-m'), 'amount' => '50.00'])->assertOk();
    DB::table('appointments')->where('id', $appointment->id)->update(['status' => 'completed']);

    $report = $this->as($owner)->getJson('/api/inbox/sources?period=month')->assertOk()->json();
    $ad = collect($report['sources'])->firstWhere('source', 'ad');
    $direct = collect($report['sources'])->firstWhere('source', 'direct');
    expect($ad)->toMatchArray(['conversations' => 2, 'bookings' => 1, 'attended' => 1])
        ->and((float) $ad['booked_rate'])->toBe(50.0)->and((float) $ad['invested'])->toBe(50.0)->and((float) $ad['cost_per_visit'])->toBe(50.0)
        ->and($direct['bookings'])->toBe(0)->and($direct['invested'])->toBeNull()
        ->and($report['ads'][0])->toMatchArray(['title' => 'Promo uñas', 'conversations' => 2, 'bookings' => 1])
        ->and(collect($report['sources'])->sum('bookings'))->toBe($report['totals']['bookings']);

    DB::table('appointments')->where('id', $appointment->id)->update(['created_at' => $at->copy()->addDays(8)]);
    expect($this->as($owner)->getJson('/api/inbox/sources')->json('totals.bookings'))->toBe(0);
    $this->as($this->staff($this->co, 'reception'))->getJson('/api/inbox/sources')->assertForbidden();
});

it('el tiempo de respuesta cuenta solo el horario de atención', function () {
    $calendar = ['zone' => 'America/Lima', 'hours' => ['a' => [1 => [['opens' => '09:00', 'closes' => '18:00']], 2 => [['opens' => '09:00', 'closes' => '18:00']]]], 'holidays' => []];
    $from = \Illuminate\Support\Carbon::parse('2026-12-28 17:30', 'America/Lima');
    $to = \Illuminate\Support\Carbon::parse('2026-12-29 09:15', 'America/Lima');
    expect(\App\Support\Inbox\Shifts::minutes($calendar, $from, $to))->toBe(45.0);
});

it('las dos migraciones se pueden deshacer y volver a hacer', function () {
    $files = array_map(fn ($name) => require database_path("migrations/{$name}.php"), ['2026_12_26_1001_01_bandeja_con_responsable_y_origen', '2026_12_26_1002_01_instagram_y_messenger']);
    $files[1]->down();
    $files[0]->down();
    expect(Schema::hasTable('conversation_notes'))->toBeFalse()->and(Schema::hasColumn('whatsapp_conversations', 'source'))->toBeFalse();
    $files[0]->up();
    $files[1]->up();
    expect(Schema::hasTable('conversation_rules'))->toBeTrue()->and(Schema::hasColumn('whatsapp_conversations', 'external_id'))->toBeTrue();
});
