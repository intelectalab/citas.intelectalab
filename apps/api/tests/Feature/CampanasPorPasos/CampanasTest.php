<?php

use App\Support\Campaigns;
use App\Support\Messaging;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->travelTo(Carbon::parse('2026-11-20 10:30', 'America/Lima'));
    pasosCorreo($this->co->tenant->id);
});

it('excluidos más destinatarios da el grupo completo, con una sola razón por persona', function () {
    [$llega, $sinPermiso, $sinCorreo, $reciente, $conCita, $dosRazones] = campanaGente($this->co, 6);
    DB::table('customer_consents')->whereIn('customer_id', [$sinPermiso, $dosRazones])->update(['granted' => false]);
    DB::table('customers')->where('id', $sinCorreo)->update(['email' => null]);
    pasosCita($this->co, (object) ['id' => $conCita]);
    pasosCita($this->co, (object) ['id' => $dosRazones]);
    DB::table('messages')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'customer_id' => $reciente, 'channel' => 'email', 'kind' => 'campaign', 'status' => 'sent', 'sent_at' => now()->subDays(3), 'subject' => 'Otra', 'body' => 'x', 'created_at' => now()->subDays(3), 'updated_at' => now()]);

    $datos = ['group' => 'all', 'channel' => 'email', 'exclusions' => ['recent_days' => 7, 'has_next' => true]];
    $res = $this->as($this->co->owner)->postJson('/api/campaigns/audience', $datos)->assertOk()->json();

    expect($res['total'])->toBe(6)->and($res['eligible'])->toBe(1)
        ->and($res['excluded'])->toBe(['no_consent' => 2, 'no_contact' => 1, 'recent' => 1, 'has_next' => 1])
        ->and($res['eligible'] + array_sum($res['excluded']))->toBe($res['total'])
        ->and($res['quotes']['email'])->toBeNull();

    $id = $this->as($this->co->owner)->postJson('/api/campaigns', campanaDatos($datos))->assertCreated()->assertJsonPath('status', 'sent')->json('id');
    expect(DB::table('messages')->where('entity_id', $id)->pluck('customer_id')->all())->toBe([$llega])
        ->and(DB::table('marketing_campaign_recipients')->where('marketing_campaign_id', $id)->where('status', 'skipped')->count())->toBe(5)
        ->and(DB::table('marketing_campaign_recipients')->where('marketing_campaign_id', $id)->where('customer_id', $reciente)->value('skip_reason'))->toContain('otra promoción');

    $this->as($this->co->owner)->postJson('/api/campaigns/audience', ['group' => 'all', 'channel' => 'email'])->assertOk()->assertJsonPath('eligible', 3);
});

it('las condiciones se suman todas y se aceptan hasta 5', function () {
    [$una, $dos] = campanaGente($this->co, 2);
    pasosAtendida($this->co, (object) ['id' => $una], now()->subDays(50));
    pasosAtendida($this->co, (object) ['id' => $dos], now()->subDays(50));
    pasosAtendida($this->co, (object) ['id' => $dos], now()->subDays(70));
    $condiciones = [['field' => 'days_without_visit', 'op' => 'gte', 'value' => 40], ['field' => 'visits', 'op' => 'gte', 'value' => 2]];

    $this->as($this->co->owner)->postJson('/api/campaigns/audience', ['group' => 'all', 'conditions' => $condiciones])->assertOk()->assertJsonPath('total', 1);
    $this->as($this->co->owner)->postJson('/api/campaigns/audience', ['group' => 'all', 'conditions' => array_fill(0, 6, $condiciones[1])])->assertUnprocessable()->assertJsonValidationErrors('conditions');
});

it('guarda el borrador en cada paso y al duplicar crea otro borrador', function () {
    $datos = campanaDatos(['send' => 'draft', 'goal' => 'win_back', 'group' => 'inactive', 'subject' => null, 'body' => null, 'exclusions' => ['recent_days' => 7, 'has_next' => true]]);
    $id = $this->as($this->co->owner)->postJson('/api/campaigns', $datos)->assertCreated()->assertJsonPath('status', 'draft')->assertJsonPath('goal', 'win_back')->json('id');
    $this->as($this->co->owner)->putJson("/api/campaigns/{$id}", ['subject' => 'Te extrañamos', 'body' => '<p>Vuelve</p>', 'button_text' => 'Reservar', 'button_url' => 'https://ejemplo.test/reservar'] + $datos)
        ->assertOk()->assertJsonPath('button.text', 'Reservar')->assertJsonPath('exclusions.recent_days', 7);

    $copia = $this->as($this->co->owner)->postJson("/api/campaigns/{$id}/duplicate")->assertCreated()->json('id');
    $this->as($this->co->owner)->getJson("/api/campaigns/{$copia}")->assertOk()->assertJsonPath('status', 'draft')->assertJsonPath('name', 'Campaña de prueba (copia)')->assertJsonPath('subject', 'Te extrañamos')->assertJsonPath('goal', 'win_back');
    expect(DB::table('messages')->count())->toBe(0);
});

it('solo se programa dentro del horario de las promociones', function () {
    config(['promotions.from' => 9, 'promotions.until' => 20]);
    campanaGente($this->co, 1);
    $this->as($this->co->owner)->postJson('/api/campaigns', campanaDatos(['send' => 'scheduled', 'scheduled_at' => '2026-11-21T21:00']))->assertUnprocessable()->assertJsonValidationErrors('scheduled_at');
    $this->as($this->co->owner)->postJson('/api/campaigns', campanaDatos(['send' => 'scheduled', 'scheduled_at' => '2026-11-21T19:30']))->assertCreated()->assertJsonPath('status', 'scheduled');
});

it('el correo lleva la imagen, el botón y la marca de apertura', function () {
    [$id] = campanaGente($this->co, 1);
    $ruta = 'blog-images/' . Str::uuid() . '.png';
    $this->as($this->co->owner)->postJson('/api/campaigns', campanaDatos(['image_path' => $ruta, 'button_text' => 'Reservar ahora', 'button_url' => 'https://ejemplo.test/reservar']))->assertCreated();
    $html = \App\Support\EmailDesign::render($this->co->tenant, (string) DB::table('messages')->where('customer_id', $id)->value('body'));

    expect($html)->toContain('/api/' . $ruta)->toContain('Reservar ahora')->toContain('/api/promotions/click/')->toContain('/api/promotions/open/')
        ->and(\App\Support\EmailDesign::render($this->co->tenant, '<p>Hola<img src="https://otro.test/x.png"></p>'))->not->toContain('otro.test');
});

it('con 1000 personas prueba con 200 y 200, y a las 4 horas las otras 600 reciben la que funcionó mejor', function () {
    campanaGente($this->co, 1000);
    $id = $this->as($this->co->owner)->postJson('/api/campaigns', campanaDatos(['button_text' => 'Reservar', 'button_url' => 'https://ejemplo.test', 'variant_b' => ['subject' => 'Asunto B']]))->assertCreated()->assertJsonPath('status', 'sending')->json('id');
    $grupos = fn () => DB::table('marketing_campaign_recipients')->where('marketing_campaign_id', $id)->whereNotNull('message_id')->groupBy('variant')->selectRaw('variant, count(*) as total')->pluck('total', 'variant')->all();
    expect($grupos())->toBe(['a' => 200, 'b' => 200])->and(DB::table('marketing_campaign_recipients')->where('marketing_campaign_id', $id)->where('status', 'waiting')->count())->toBe(600);

    DB::table('messages')->where('entity_id', $id)->update(['status' => 'sent', 'sent_at' => now()]);
    DB::update("UPDATE marketing_campaign_recipients SET clicked_at = now() WHERE id IN (SELECT id FROM marketing_campaign_recipients WHERE marketing_campaign_id = ? AND variant = 'b' LIMIT 12)", [$id]);
    DB::update("UPDATE marketing_campaign_recipients SET clicked_at = now() WHERE id IN (SELECT id FROM marketing_campaign_recipients WHERE marketing_campaign_id = ? AND variant = 'a' LIMIT 8)", [$id]);

    $this->travel(3)->hours();
    Campaigns::decideWinners();
    expect($grupos())->toBe(['a' => 200, 'b' => 200]);

    $this->travel(61)->minutes();
    Campaigns::decideWinners();
    Campaigns::decideWinners();
    expect($grupos())->toBe(['a' => 200, 'b' => 800])->and(DB::table('messages')->where('entity_id', $id)->count())->toBe(1000)
        ->and(DB::table('messages')->where('entity_id', $id)->where('subject', 'Asunto B')->count())->toBe(800);
    $this->as($this->co->owner)->getJson("/api/campaigns/{$id}")->assertOk()->assertJsonPath('status', 'sent')->assertJsonPath('ab.winner', 'b')->assertJsonPath('ab.metric', 'clicks');
});

it('con menos de 200 personas la prueba va por mitades y el empate lo gana la A', function () {
    campanaGente($this->co, 5);
    $id = $this->as($this->co->owner)->postJson('/api/campaigns', campanaDatos(['variant_b' => ['subject' => 'Asunto B']]))->assertCreated()->assertJsonPath('status', 'sent')->json('id');
    expect(DB::table('marketing_campaign_recipients')->where('marketing_campaign_id', $id)->groupBy('variant')->selectRaw('variant, count(*) as total')->pluck('total', 'variant')->all())->toEqualCanonicalizing(['a' => 3, 'b' => 2]);
    $this->travel(5)->hours();
    Campaigns::decideWinners();
    $this->as($this->co->owner)->getJson("/api/campaigns/{$id}")->assertJsonPath('ab.winner', 'a');
    $this->as($this->co->owner)->postJson('/api/campaigns', campanaDatos(['variant_b' => ['subject' => 'Hola [Nombre]']]))->assertUnprocessable()->assertJsonValidationErrors('variant_b');
});

it('muestra el resultado de cada persona y reenvía una sola vez a quienes no leyeron', function () {
    [$lee, $clic, $nada, $baja] = campanaGente($this->co, 4);
    $id = $this->as($this->co->owner)->postJson('/api/campaigns', campanaDatos())->assertCreated()->json('id');
    Messaging::process($this->co->tenant->id);
    $de = fn ($cliente) => DB::table('marketing_campaign_recipients')->where('marketing_campaign_id', $id)->where('customer_id', $cliente)->value('id');
    Campaigns::registerOpen($de($lee));
    Campaigns::registerClick($de($clic));
    $this->travel(10)->minutes();
    pasosCita($this->co, (object) ['id' => $clic]);
    \App\Support\Promotions::withdraw($this->co->tenant->id, [$baja], 'unsubscribe');

    $lista = collect($this->as($this->co->owner)->getJson("/api/campaigns/{$id}/recipients")->assertOk()->json('items'))->keyBy('customer.id');
    expect($lista[$lee]['status'])->toBe('read')->and($lista[$clic]['clicked_at'])->not->toBeNull()->and($lista[$clic]['booked'])->toBeTrue()->and($lista[$nada]['status'])->toBe('simulated')->and($lista[$nada]['booked'])->toBeFalse();
    $pagina = $this->as($this->co->owner)->getJson("/api/campaigns/{$id}/recipients?limit=3")->json();
    expect($pagina['items'])->toHaveCount(3)->and($this->as($this->co->owner)->getJson("/api/campaigns/{$id}/recipients?limit=3&cursor={$pagina['next_cursor']}")->json('items'))->toHaveCount(1);
    $this->as($this->co->owner)->getJson("/api/campaigns/{$id}")->assertJsonPath('results.unsubscribed', 1)->assertJsonPath('results.clicked', 1)->assertJsonPath('resend.can', false);

    $this->as($this->co->owner)->postJson("/api/campaigns/{$id}/resend")->assertUnprocessable();
    $this->travel(48)->hours();
    $nuevo = $this->as($this->co->owner)->postJson("/api/campaigns/{$id}/resend")->assertCreated()->assertJsonPath('recipients', 1)->json('id');
    expect(DB::table('messages')->where('entity_id', $nuevo)->pluck('customer_id')->all())->toBe([$nada]);
    $this->as($this->co->owner)->postJson("/api/campaigns/{$id}/resend")->assertStatus(409);
    expect(fn () => DB::transaction(fn () => DB::table('marketing_campaigns')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'name' => 'Doble', 'channel' => 'email', 'status' => 'scheduled', 'resent_from' => $id])))->toThrow(\Illuminate\Database\UniqueConstraintViolationException::class);
    $this->as($this->co->owner)->postJson("/api/campaigns/{$nuevo}/resend")->assertUnprocessable();
});

it('si el envío se corta a la mitad, continúa sin repetir mensajes', function () {
    campanaGente($this->co, 6);
    $cuenta = 0;
    DB::listen(function ($query) use (&$cuenta) {
        if (str_starts_with($query->sql, 'insert into "messages"') && ++$cuenta === 4) {
            throw new RuntimeException('Se cortó la luz');
        }
    });
    $this->withoutExceptionHandling();
    expect(fn () => $this->as($this->co->owner)->postJson('/api/campaigns', campanaDatos()))->toThrow(RuntimeException::class);
    expect(DB::table('messages')->count())->toBe(3)->and(DB::table('marketing_campaigns')->value('status'))->toBe('sending');

    $this->travel(16)->minutes();
    Campaigns::dispatchDue();
    expect(DB::table('messages')->count())->toBe(6)->and(DB::table('messages')->distinct()->count('customer_id'))->toBe(6)->and(DB::table('marketing_campaigns')->value('status'))->toBe('sent');
});

it('la prueba llega solo a quien la pide y desde soporte no se envía nada', function () {
    campanaGente($this->co, 3);
    $this->as($this->co->owner)->postJson('/api/campaigns/test', campanaDatos())->assertOk()->assertJsonPath('sent', 1)->assertJsonPath('to', $this->co->owner->email);
    expect(DB::table('messages')->count())->toBe(1)->and(DB::table('marketing_campaigns')->count())->toBe(0);

    $admin = saldoAdmin();
    $token = $this->co->owner->createToken('impersonation:' . $admin->id)->plainTextToken;
    \Tests\TestCase::forgetCaches();
    app('auth')->forgetGuards();
    $this->withToken($token)->postJson('/api/campaigns', campanaDatos())->assertForbidden();
    $this->withToken($token)->postJson('/api/campaigns/test', campanaDatos())->assertForbidden();
});

it('enviada de noche dice que está por salir y a qué hora, y al salir queda como enviada', function () {
    config(['promotions.from' => 9, 'promotions.until' => 20]);
    campanaGente($this->co, 2);
    $this->travelTo(Carbon::parse('2026-11-20 21:19', 'America/Lima'));
    $abre = Carbon::parse('2026-11-21 09:00', 'America/Lima');
    $id = $this->as($this->co->owner)->postJson('/api/campaigns', campanaDatos(['group' => 'all', 'channel' => 'email']))->assertCreated()->json('id');

    $mirar = fn () => $this->as($this->co->owner)->getJson("/api/campaigns/{$id}")->assertOk()->json();
    $noche = $mirar();
    expect($noche['status_label'])->toBe('Por salir')->and($noche['results']['pending'])->toBe(2)
        ->and(Carbon::parse($noche['resumes_at'])->equalTo($abre))->toBeTrue();

    $uno = DB::table('messages')->where('entity_id', $id)->value('id');
    DB::table('messages')->where('id', $uno)->update(['status' => 'sent', 'sent_at' => now()]);
    expect($mirar()['status_label'])->toBe('Por salir')->and($mirar()['results']['pending'])->toBe(1);

    $this->travelTo($abre->copy()->addMinute());
    expect($mirar()['status_label'])->toBe('Enviando')->and($mirar()['resumes_at'])->toBeNull();

    Messaging::process($this->co->tenant->id);
    expect($mirar()['status_label'])->toBe('Enviada')->and($mirar()['resumes_at'])->toBeNull();
});
