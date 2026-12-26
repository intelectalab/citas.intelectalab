<?php

use App\Http\Controllers\Api\MessageController;
use App\Support\Automations;
use App\Support\Campaigns;
use App\Support\Messaging;
use App\Support\Promotions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->tenant = $this->co->tenant;
    $this->travelTo(Carbon::parse('2026-11-20 10:30', 'America/Lima'));
    $this->enviados = [];
    $test = $this;

    Http::fake(['https://graph.facebook.com/*' => function (HttpRequest $request) use ($test) {
        if ($request->method() === 'GET') {
            return Http::response(['display_phone_number' => '+51 999 888 777', 'verified_name' => 'Salón'], 200);
        }

        $test->enviados[] = $request->data();

        return Http::response(['messages' => [['id' => 'wamid.P' . count($test->enviados) . Str::random(5)]]], 200);
    }]);

    DB::table('tenant_integrations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'kind' => 'email', 'provider' => 'simulated', 'mode' => 'simulated',
        'settings' => json_encode(['from_address' => 'hola@empresa.test', 'from_name' => 'Empresa']), 'status' => 'active',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->conectar = function () {
        $this->as($this->co->owner)->putJson('/api/messaging/whatsapp', [
            'provider' => 'cloud', 'phone_number_id' => '1234567890', 'business_account_id' => '555',
            'token' => 'EAA-token-de-prueba', 'app_secret' => 'secreto', 'verify_token' => 'verificar-123',
            'templates' => ['booking_confirmation' => ['name' => 'cita_agendada', 'language' => 'es']],
        ])->assertOk();
    };

    $this->clienta = function (string $nombre, string $celular, array $permisos = []) {
        $c = $this->customer($this->tenant, $nombre, 'Prueba');
        DB::table('customers')->where('id', $c->id)->update(['phone' => $celular]);
        $permisos && MessageController::saveConsents($this->tenant->id, $c->id, $permisos, 'staff');

        return $c->refresh();
    };

    $this->campana = fn (array $extra = []) => $extra + [
        'name' => 'Promo', 'group' => 'all', 'channel' => 'whatsapp', 'send' => 'now',
        'wa_template' => 'promo_noviembre', 'wa_language' => 'es', 'wa_params' => ['Nombre'],
    ];

    $this->escribe = function (string $celular, string $texto) {
        $raw = json_encode(['entry' => [['changes' => [['value' => [
            'contacts' => [['wa_id' => $celular, 'profile' => ['name' => 'Lucía']]],
            'messages' => [['from' => $celular, 'id' => 'wamid.I' . Str::random(8), 'type' => 'text', 'timestamp' => (string) now()->timestamp, 'text' => ['body' => $texto]]],
        ]]]]]]);

        return $this->call('POST', "/api/webhooks/whatsapp/{$this->tenant->id}", [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $raw, 'secreto'),
        ], $raw)->assertOk();
    };

    $this->permisos = fn (string $id) => DB::table('customer_consents')->where('customer_id', $id)->pluck('granted', 'channel')->all();
    $this->regla = function (string $clave, array $datos) {
        $id = collect($this->as($this->co->owner)->getJson('/api/automations')->assertOk()->json('automations'))->firstWhere('key', $clave)['id'];

        return $this->as($this->co->owner)->putJson("/api/automations/{$id}", ['active' => true] + $datos);
    };
});

it('prueba 16: con «a todos, salvo quien lo rechazó» una promoción no llega a quien nunca aceptó', function () {
    ($this->conectar)();
    $this->setRules($this->tenant, ['whatsapp.consent' => 'unless_revoked', 'whatsapp.channel' => 'whatsapp']);
    $nunca = ($this->clienta)('Nunca', '987654321');
    $avisos = ($this->clienta)('Avisos', '987654322', ['whatsapp' => true]);
    $acepta = ($this->clienta)('Acepta', '987654323', ['marketing' => true]);

    $grupo = Campaigns::audience($this->tenant, ['group' => 'all'], true, 'whatsapp');
    expect($grupo['ids']['whatsapp']['eligible'])->toBe([$acepta->id])
        ->and($grupo['ids']['whatsapp']['no_consent'])->toHaveCount(2);

    $this->as($this->co->owner)->postJson('/api/campaigns', ($this->campana)())->assertCreated();
    Campaigns::dispatchDue();
    Messaging::process($this->tenant->id);

    expect(DB::table('messages')->where('kind', 'campaign')->pluck('customer_id')->all())->toBe([$acepta->id])
        ->and(collect($this->enviados)->pluck('to')->all())->toBe(['51987654323']);

    foreach ([$nunca, $avisos] as $c) {
        $aviso = Messaging::queue($this->tenant, 'appointment_cancelled', $c, ['Servicio' => 'Corte'], []);
        expect($aviso)->not->toBeNull();
    }

    expect(App\Support\WhatsApp::consentAllows($this->tenant, $nunca->id))->toBeTrue();
});

it('una automatización de promoción tampoco llega a quien nunca aceptó, ni por WhatsApp ni por correo ni por SMS', function () {
    ($this->conectar)();
    $this->setRules($this->tenant, ['whatsapp.consent' => 'unless_revoked']);
    $nunca = ($this->clienta)('Nunca', '987654321', ['whatsapp' => true]);
    DB::table('customer_consents')->insert(['tenant_id' => $this->tenant->id, 'customer_id' => $nunca->id, 'channel' => 'sms', 'granted' => true, 'granted_at' => now()]);
    DB::table('customers')->where('id', $nunca->id)->update(['birth_date' => '1990-11-20']);
    ($this->regla)('birthday', ['channel' => 'both', 'wa_template' => 'feliz_dia', 'wa_params' => ['Nombre']])->assertOk();

    Automations::run($this->tenant, true);
    $regla = Automations::rules($this->tenant)['birthday'];
    Automations::send($this->tenant, $regla, $nunca->id);

    expect(DB::table('messages')->where('kind', 'automation')->count())->toBe(0)
        ->and(DB::table('automation_logs')->where('customer_id', $nunca->id)->where('result', 'skipped')->count())->toBe(1);
});

it('prueba 17: «BAJA» detiene lo que está en cola, quita el permiso y lo confirma sin cortar los avisos', function (string $texto) {
    ($this->conectar)();
    $lucia = ($this->clienta)('Lucía', '987654321', ['email' => true, 'marketing' => true, 'whatsapp' => true]);
    $hija = ($this->clienta)('Hija', '+51 987 654 321', ['marketing' => true]);
    $otra = ($this->clienta)('Otra', '987654329', ['marketing' => true]);

    foreach ([$lucia, $hija, $otra] as $c) {
        App\Support\WhatsApp::store($this->tenant, ['kind' => 'campaign', 'customer' => $c, 'subject' => 'Promo', 'body' => 'Promo', 'scheduled_at' => now()->addHour(), 'dedupe_key' => null, 'user' => null, 'template' => ['name' => 'promo', 'language' => 'es']]);
    }
    Messaging::store($this->tenant, ['kind' => 'automation', 'customer' => $lucia, 'subject' => 'Promo', 'body' => 'Promo', 'scheduled_at' => now()->addHour(), 'dedupe_key' => null, 'user' => null]);
    $aviso = Messaging::store($this->tenant, ['kind' => 'reminder', 'customer' => $lucia, 'subject' => 'Cita', 'body' => 'Cita', 'scheduled_at' => now()->addHour(), 'dedupe_key' => null, 'user' => null]);

    ($this->escribe)('51987654321', $texto);

    expect(DB::table('messages')->whereIn('customer_id', [$lucia->id, $hija->id])->whereIn('kind', ['campaign', 'automation'])->pluck('status')->unique()->all())->toBe(['cancelled'])
        ->and(DB::table('messages')->where('id', $aviso->id)->value('status'))->toBe('scheduled')
        ->and(DB::table('messages')->where('customer_id', $otra->id)->value('status'))->toBe('scheduled')
        ->and(($this->permisos)($lucia->id))->toMatchArray(['email' => false, 'marketing' => false, 'whatsapp' => true])
        ->and(($this->permisos)($hija->id)['marketing'])->toBeFalse()
        ->and(DB::table('customer_consent_events')->where('customer_id', $lucia->id)->where('source', 'whatsapp_stop')->count())->toBe(2)
        ->and(collect($this->enviados)->last()['text']['body'])->toContain('ya no te enviaremos promociones');

    $this->travelTo(now()->addHours(2));
    $antes = count($this->enviados);
    Messaging::process($this->tenant->id);
    expect(collect($this->enviados)->slice($antes)->pluck('to')->all())->toBe(['51987654329']);
})->with(['BAJA', 'stop', 'No más mensajes', 'Por favor, no quiero recibir más mensajes.', 'Baja!']);

it('una frase normal con esas palabras no retira el permiso', function (string $texto) {
    expect(Promotions::asksToStop($texto))->toBeFalse();
})->with(['¿Está en la planta baja?', 'No quiero más citas los lunes', 'Quiero saber si baja el precio', 'Hola', '']);

it('prueba 19: Recepción sin permiso no envía aunque llame directo a la API', function () {
    ($this->conectar)();
    ($this->clienta)('Acepta', '987654323', ['marketing' => true, 'email' => true]);
    $recepcion = $this->staff($this->co, 'reception');
    $regla = Automations::rules($this->tenant)['birthday']->id;

    $this->as($recepcion)->postJson('/api/campaigns', ($this->campana)())->assertForbidden();
    $this->as($recepcion)->putJson("/api/automations/{$regla}", ['active' => true])->assertForbidden();

    expect(DB::table('marketing_campaigns')->count())->toBe(0)->and(DB::table('messages')->count())->toBe(0);
});

it('las promociones salen de 9:00 a 20:00 en la hora del negocio y los avisos salen siempre', function () {
    config(['promotions.from' => 9, 'promotions.until' => 20]);
    $ana = ($this->clienta)('Ana', '987654321', ['email' => true]);
    $mensaje = fn (string $kind) => Messaging::store($this->tenant, ['kind' => $kind, 'customer' => $ana, 'subject' => 'Hola', 'body' => 'Hola', 'dedupe_key' => null, 'user' => null])->id;

    $this->travelTo(Carbon::parse('2026-11-20 20:00', 'America/Lima'));
    $promo = $mensaje('campaign');
    $aviso = $mensaje('reminder');
    Messaging::process($this->tenant->id);

    $fila = DB::table('messages')->where('id', $promo)->first();
    expect($fila->status)->toBe('scheduled')
        ->and(Carbon::parse($fila->scheduled_at)->setTimezone('America/Lima')->format('Y-m-d H:i'))->toBe('2026-11-21 09:00')
        ->and((int) $fila->attempts)->toBe(0)
        ->and(DB::table('messages')->where('id', $aviso)->value('status'))->toBe('simulated');

    $this->travelTo(Carbon::parse('2026-11-21 09:00', 'America/Lima'));
    Messaging::process($this->tenant->id);
    expect(DB::table('messages')->where('id', $promo)->value('status'))->toBe('simulated');

    $this->travelTo(Carbon::parse('2026-11-22 08:59', 'America/Lima'));
    expect(Promotions::nextOpening($this->tenant)->setTimezone('America/Lima')->format('Y-m-d H:i'))->toBe('2026-11-22 09:00');
});

it('el correo de promoción lleva List-Unsubscribe y el botón del correo da de baja', function () {
    $ana = ($this->clienta)('Ana', '987654321', ['email' => true, 'marketing' => true]);
    $id = (string) Str::uuid();
    $promo = Messaging::store($this->tenant, ['id' => $id, 'kind' => 'automation', 'customer' => $ana, 'subject' => 'Hola', 'body' => 'Hola', 'dedupe_key' => null, 'user' => null, 'scheduled_at' => now()->addHour()]);
    $aviso = (object) ['id' => $id, 'kind' => 'reminder', 'entity_type' => 'appointment', 'body' => 'Hola'];

    $cabeceras = Promotions::unsubscribeHeaders($promo);
    expect($cabeceras['List-Unsubscribe'])->toContain("/api/promotions/unsubscribe/{$id}>")
        ->and($cabeceras['List-Unsubscribe-Post'])->toBe('List-Unsubscribe=One-Click')
        ->and(Promotions::unsubscribeHeaders($aviso))->toBe([]);

    Http::fake(['*/emails' => Http::response(['id' => 'correo-1'], 200)]);
    Messaging::send(['provider' => 'smtp', 'service' => 'resend', 'transport' => 'api', 'password' => 'clave', 'from_address' => 'a@b.test'], 'x@y.test', null, 'Hola', 'Hola', $this->tenant->id, [], $cabeceras);
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/emails') && $r['headers']['List-Unsubscribe'] === $cabeceras['List-Unsubscribe'] && $r['headers']['List-Unsubscribe-Post'] === 'List-Unsubscribe=One-Click');
});

it('la baja desde el enlace retira las promociones, cancela lo pendiente y se puede deshacer', function () {
    $ana = ($this->clienta)('Ana', '987654321', ['email' => true, 'whatsapp' => true]);
    $promo = Messaging::store($this->tenant, ['kind' => 'campaign', 'customer' => $ana, 'subject' => 'Hola', 'body' => 'Hola', 'dedupe_key' => null, 'user' => null, 'scheduled_at' => now()->addHour()]);

    $this->post("/api/promotions/unsubscribe/{$promo->id}", ['List-Unsubscribe' => 'One-Click'])->assertOk()->assertJsonPath('unsubscribed', true)->assertJsonPath('can_undo', true);
    expect(DB::table('messages')->where('id', $promo->id)->value('status'))->toBe('cancelled')
        ->and(($this->permisos)($ana->id))->toMatchArray(['email' => false, 'marketing' => false, 'whatsapp' => true]);

    $this->get("/api/promotions/unsubscribe/{$promo->id}")->assertRedirect(Campaigns::unsubscribeUrl($promo->id));
    $this->postJson("/api/promotions/unsubscribe/{$promo->id}/undo")->assertOk();
    expect(($this->permisos)($ana->id))->toMatchArray(['email' => true, 'marketing' => false]);
});

it('guarda el texto, la versión y el origen de lo que la persona aceptó', function () {
    $ana = ($this->clienta)('Ana', '987654321');
    $this->as($ana)->putJson('/api/portal/consents', ['marketing' => true])->assertOk()
        ->assertJsonPath('consents.marketing.granted', true)->assertJsonPath('consents.whatsapp.granted', false);

    $evento = DB::table('customer_consent_events')->where('customer_id', $ana->id)->first();
    expect($evento->channel)->toBe('marketing')->and($evento->source)->toBe('portal')
        ->and($evento->text_shown)->toContain('por WhatsApp')->and($evento->text_version)->toBe(config('promotions.text_version'));
});

it('la recepción separa promociones de avisos y no asume ninguno', function () {
    $solo = ($this->clienta)('Solo', '987654321');
    DB::table('customers')->where('id', $solo->id)->update(['created_at' => now()]);
    $this->as($this->co->owner)->postJson('/api/appointments/customer-consent', ['customer_id' => $solo->id, 'marketing' => true])->assertOk();
    expect(($this->permisos)($solo->id))->toEqual(['email' => true, 'marketing' => true]);

    $avisos = ($this->clienta)('Avisos', '987654322');
    DB::table('customers')->where('id', $avisos->id)->update(['created_at' => now()]);
    $this->as($this->co->owner)->postJson('/api/appointments/customer-consent', ['customer_id' => $avisos->id, 'marketing' => false, 'notices' => true])->assertOk();
    expect(($this->permisos)($avisos->id))->toEqual(['whatsapp' => true]);
});

it('importar no crea permiso sin la columna y la declaración, ni revive a quien se dio de baja', function () {
    $baja = ($this->clienta)('Baja', '+51 987654399', ['email' => false, 'marketing' => false]);
    $csv = "Nombres,Apellidos,Celular,Correo,Acepta promociones\nLuz,Paz,987654301,luz@correo.test,Sí\nSol,Rey,987654302,sol@correo.test,No\nBaja,Prueba,987654399,baja@correo.test,Sí\n";
    $archivo = fn (string $texto) => UploadedFile::fake()->createWithContent('clientes.csv', $texto);
    $subir = fn (string $texto, array $extra = []) => $this->as($this->co->owner)->post('/api/customers/import', ['file' => $archivo($texto), 'mode' => 'update'] + $extra, ['Accept' => 'application/json']);

    $this->as($this->co->owner)->post('/api/customers/import/preview', ['file' => $archivo($csv), 'mode' => 'update'], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('promotions', 2);
    $subir($csv)->assertOk()->assertJsonPath('result.promotions', 0);
    expect(DB::table('customer_consents')->where('source', 'import')->count())->toBe(0);

    $subir($csv, ['promotions_backed' => '1'])->assertOk()->assertJsonPath('result.promotions', 1);
    $luz = DB::table('customers')->where('email', 'luz@correo.test')->value('id');
    expect(($this->permisos)($luz))->toEqual(['email' => true, 'marketing' => true])
        ->and(($this->permisos)($baja->id))->toMatchArray(['email' => false, 'marketing' => false])
        ->and(DB::table('customer_consent_events')->where('customer_id', $luz)->value('text_shown'))->toContain('declara');
});

it('prueba 18: dos automatizaciones por WhatsApp salen con plantillas distintas', function () {
    ($this->conectar)();
    ($this->regla)('birthday', ['channel' => 'whatsapp', 'wa_template' => 'feliz_dia', 'wa_language' => 'es_PE', 'wa_params' => ['Nombre', 'Empresa']])->assertOk()
        ->assertJsonPath('automations.0.key', 'birthday')->assertJsonPath('automations.0.wa_template', 'feliz_dia');
    ($this->regla)('vip', ['channel' => 'whatsapp', 'wa_template' => 'ya_eres_vip', 'wa_params' => ['Nombre']])->assertOk();
    $reglas = Automations::rules($this->tenant);

    $uno = ($this->clienta)('Uno', '987654321', ['marketing' => true]);
    $dos = ($this->clienta)('Dos', '987654322', ['marketing' => true]);
    expect(Automations::send($this->tenant, $reglas['birthday'], $uno->id))->toBeTrue()
        ->and(Automations::send($this->tenant, $reglas['vip'], $dos->id))->toBeTrue();
    Messaging::process($this->tenant->id);

    $porCelular = collect($this->enviados)->keyBy('to');
    expect($porCelular['51987654321']['template']['name'])->toBe('feliz_dia')
        ->and($porCelular['51987654321']['template']['language']['code'])->toBe('es_PE')
        ->and($porCelular['51987654321']['template']['components'][0]['parameters'])->toHaveCount(2)
        ->and($porCelular['51987654322']['template']['name'])->toBe('ya_eres_vip')
        ->and($porCelular['51987654322']['template']['components'][0]['parameters'])->toHaveCount(1);
});

it('sin plantilla propia no se puede encender por WhatsApp', function () {
    ($this->conectar)();
    ($this->regla)('birthday', ['channel' => 'whatsapp'])->assertStatus(422)->assertJsonValidationErrors('wa_template');
    ($this->regla)('birthday', ['channel' => 'both'])->assertStatus(422)->assertJsonValidationErrors('wa_template');
    ($this->regla)('birthday', ['channel' => 'email'])->assertOk();
});
