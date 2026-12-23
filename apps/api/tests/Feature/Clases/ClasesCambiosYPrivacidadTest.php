<?php

use App\Support\Access;
use App\Support\Messaging;
use App\Support\WhatsApp;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

const TURNSTILE_CLASES = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    DB::table('tenant_integrations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'kind' => 'email', 'provider' => 'simulated', 'mode' => 'simulated',
        'settings' => json_encode(['from_address' => 'citas@empresa.test', 'from_name' => 'Empresa']), 'status' => 'active',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->yoga = $this->servicePriced($this->co->tenant, 35, 'Yoga');
    DB::table('services')->where('id', $this->yoga->id)->update(['kind' => 'group', 'capacity' => 3, 'duration_minutes' => 60, 'online_booking' => true]);
    $this->ana = $this->professional($this->co, 'Ana Instructora');
    $this->beto = $this->professional($this->co, 'Beto Instructor');
    DB::table('holidays')->where('tenant_id', $this->co->tenant->id)->delete();
    $this->dia = $this->workday($this->co->tenant);

    $this->clase = fn (array $extra = []) => $this->as($this->co->owner)->postJson('/api/classes', $extra + [
        'service_id' => $this->yoga->id, 'professional_id' => $this->ana->id, 'branch_id' => $this->co->branch->id,
        'date' => $this->dia->format('Y-m-d'), 'time' => '18:00',
    ])->assertCreated()->json('class');
    $this->inscribir = fn (array $clase, $cliente) => $this->as($this->co->owner)->postJson("/api/classes/{$clase['id']}/enrollments", ['customer_id' => $cliente->id])->assertCreated();
    $this->cambiar = fn (array $clase, array $datos) => $this->as($this->co->owner)->putJson("/api/classes/{$clase['id']}", $datos);
    $this->avisos = fn (?string $cliente = null) => DB::table('messages')->where('tenant_id', $this->co->tenant->id)->where('kind', 'class_moved')->when($cliente, fn ($q, $id) => $q->where('customer_id', $id))->orderBy('created_at')->get();
    $this->slug = DB::table('tenants')->where('id', $this->co->tenant->id)->value('slug');
    RateLimiter::clear('write|' . $this->slug . '|127.0.0.1');
    $this->enLinea = fn (array $clase, array $extra = []) => $this->postJson("/api/public/booking/{$this->slug}/classes/{$clase['id']}/enroll", $extra + [
        'first_name' => 'Persona', 'last_name' => 'Curiosa', 'document_number' => '44556677', 'phone' => '987654321',
        'email' => 'curiosa@cliente.test', 'accept_privacy' => true, 'request_key' => (string) Str::uuid(),
    ]);
});

describe('dos personas cambian la misma clase', function () {
    it('quien guarda con datos viejos recibe un aviso y no pisa el cambio del otro', function () {
        $clase = $this->getJson('/api/classes/' . ($this->clase)()['id'])->json();
        expect($clase['version'])->toBeString()->not->toBe('');

        ($this->cambiar)($clase, ['notes' => 'Traer mat', 'version' => $clase['version']])->assertOk();
        ($this->cambiar)($clase, ['time' => '10:00', 'notes' => null, 'version' => $clase['version']])
            ->assertStatus(409)->assertJsonPath('code', 'CLASS_CHANGED');

        $fila = $this->getJson("/api/classes/{$clase['id']}")->json();
        expect($fila['notes'])->toBe('Traer mat')->and($fila['time'])->toBe('18:00');

        ($this->cambiar)($clase, ['time' => '10:00', 'version' => $fila['version']])->assertOk()->assertJsonPath('time', '10:00');
    });

    it('una inscripción nueva no cuenta como cambio de la clase', function () {
        $clase = $this->getJson('/api/classes/' . ($this->clase)()['id'])->json();
        ($this->inscribir)($clase, $this->customer($this->co->tenant));

        ($this->cambiar)($clase, ['notes' => 'Traer mat', 'version' => $clase['version']])->assertOk();
    });
});

describe('avisar cuando la clase se mueve', function () {
    beforeEach(function () {
        $this->movida = ($this->clase)(['capacity' => 1]);
        $this->rosa = $this->customer($this->co->tenant, 'Rosa');
        $this->luz = $this->customer($this->co->tenant, 'Luz');
        ($this->inscribir)($this->movida, $this->rosa);
        ($this->inscribir)($this->movida, $this->luz);
    });

    it('avisa a inscritos y en espera al cambiar la hora, con lo de antes y lo de ahora', function () {
        ($this->cambiar)($this->movida, ['time' => '10:00'])->assertOk()->assertJsonPath('result.notified', 2)->assertJsonPath('result.not_notified', 0);

        $aviso = ($this->avisos)($this->rosa->id)->first();
        expect(($this->avisos)())->toHaveCount(2)
            ->and($aviso->body)->toContain('10:00 a. m.')->toContain('6:00 p. m.')->toContain('Ana Instructora')
            ->and($aviso->body)->not->toContain('[')->not->toContain('..');
    });

    it('avisa al cambiar la fecha, el instructor o la sede', function () {
        ($this->cambiar)($this->movida, ['date' => $this->dia->copy()->addDays(7)->format('Y-m-d')])->assertOk()->assertJsonPath('result.notified', 2);
        ($this->cambiar)($this->movida, ['professional_id' => $this->beto->id])->assertOk()->assertJsonPath('result.notified', 2);
        expect(($this->avisos)($this->rosa->id)->pluck('body')->implode(' | '))->toContain('con Beto Instructor')->toContain('Antes era con Ana Instructora.');

        $norte = $this->branch($this->co, 'Sede Norte');
        $dana = $this->professional($this->co, 'Dana Norte', 0, $norte);
        ($this->cambiar)($this->movida, ['branch_id' => $norte->id, 'professional_id' => $dana->id])->assertOk()->assertJsonPath('result.notified', 2);
        expect(($this->avisos)($this->rosa->id)->pluck('body')->implode(' | '))->toContain('en Sede Norte, con Dana Norte');
    });

    it('volver a la hora de antes y moverla otra vez avisa cada vez', function () {
        foreach (['10:00', '18:00', '10:00'] as $hora) {
            ($this->cambiar)($this->movida, ['time' => $hora])->assertOk()->assertJsonPath('result.notified', 2);
        }

        expect(($this->avisos)($this->rosa->id))->toHaveCount(3);
    });

    it('no avisa si solo cambian las notas o los cupos', function () {
        ($this->cambiar)($this->movida, ['notes' => 'Traer mat', 'capacity' => 5, 'time' => '18:00'])->assertOk()->assertJsonPath('result.notified', 0);

        expect(($this->avisos)())->toHaveCount(0);
    });

    it('no cuenta como avisado a quien no tiene correo', function () {
        DB::table('customers')->where('id', $this->luz->id)->update(['email' => null]);

        ($this->cambiar)($this->movida, ['time' => '10:00'])->assertOk()->assertJsonPath('result.notified', 1)->assertJsonPath('result.not_notified', 1);
    });

    it('la empresa edita el texto del aviso y puede apagarlo', function () {
        $aviso = fn (array $datos) => $this->as($this->co->owner)->putJson('/api/messaging/notices/class_moved', $datos)->assertOk();

        $aviso(['enabled' => true, 'subject' => 'Ojo', 'body' => 'Nuevo horario: [Hora]. [Detalle]']);
        ($this->cambiar)($this->movida, ['time' => '10:00'])->assertOk();
        expect(($this->avisos)($this->rosa->id)->first()->body)->toStartWith('Nuevo horario: 10:00 a. m.');

        $aviso(['enabled' => false]);
        ($this->cambiar)($this->movida, ['time' => '11:00'])->assertOk()->assertJsonPath('result.notified', 0)->assertJsonPath('result.not_notified', 2);
    });
});

describe('inscripción pública a clases', function () {
    it('pide la verificación si la consola la tiene encendida para reservas', function () {
        DB::table('platform_integrations')->insert([
            'id' => (string) Str::uuid(), 'kind' => 'captcha', 'provider' => 'turnstile', 'mode' => 'production', 'status' => 'active',
            'settings' => json_encode(['site_key' => '0x4AAA', 'places' => ['booking']]),
            'credentials' => Crypt::encryptString(json_encode(['secret_key' => '0x4AAA-secreta'])), 'created_at' => now(), 'updated_at' => now(),
        ]);
        Http::fake([TURNSTILE_CLASES => fn ($pedido) => Http::response(['success' => ($pedido['response'] ?? '') === 'humano', 'error-codes' => []])]);
        $clase = ($this->clase)();

        ($this->enLinea)($clase)->assertStatus(422)->assertJsonValidationErrors('turnstile_token');
        expect(DB::table('class_enrollments')->where('class_session_id', $clase['id'])->count())->toBe(0);
        ($this->enLinea)($clase, ['turnstile_token' => 'humano'])->assertCreated();
    });

    it('no la pide si está apagada para reservas', function () {
        DB::table('platform_integrations')->insert([
            'id' => (string) Str::uuid(), 'kind' => 'captcha', 'provider' => 'turnstile', 'mode' => 'production', 'status' => 'active',
            'settings' => json_encode(['site_key' => '0x4AAA', 'places' => ['signup']]),
            'credentials' => Crypt::encryptString(json_encode(['secret_key' => '0x4AAA-secreta'])), 'created_at' => now(), 'updated_at' => now(),
        ]);

        ($this->enLinea)(($this->clase)())->assertCreated();
    });

    it('responde igual a quien ya estaba inscrito que a alguien nuevo, sin decir su nombre', function () {
        $clase = ($this->clase)();
        $rosa = $this->customer($this->co->tenant, 'Rosa', 'Reservada');
        DB::table('customers')->where('id', $rosa->id)->update(['phone' => '987654321', 'document_number' => null]);
        ($this->inscribir)($clase, $rosa);

        $conocida = ($this->enLinea)($clase)->assertCreated();
        $nueva = ($this->enLinea)($clase, ['phone' => '911222333', 'document_number' => '11223344', 'email' => 'nueva@cliente.test'])->assertCreated();

        expect($conocida->getContent())->not->toContain('Rosa')->not->toContain('Reservada')
            ->and($conocida->json())->toBe($nueva->json())
            ->and(DB::table('class_enrollments')->where('customer_id', $rosa->id)->count())->toBe(1);
    });

    it('el personal sigue viendo quién ya está inscrito', function () {
        $clase = ($this->clase)();
        $rosa = $this->customer($this->co->tenant, 'Rosa', 'Reservada');
        ($this->inscribir)($clase, $rosa);

        $error = $this->as($this->co->owner)->postJson("/api/classes/{$clase['id']}/enrollments", ['customer_id' => $rosa->id])->assertStatus(422);
        expect($error->json('errors.customer_id.0'))->toContain('Rosa Reservada');
    });
});

describe('buscador y feriados por sede', function () {
    beforeEach(function () {
        $this->norte = $this->branch($this->co, 'Sede Norte');
        $this->corte = $this->servicePriced($this->co->tenant, 50, 'Corte');
        DB::table('services')->where('id', $this->corte->id)->update(['duration_minutes' => 30]);
        $this->nora = $this->professional($this->co, 'Nora Norte', 0, $this->norte);
        $this->permiso = fn ($usuario, string $clave) => DB::table('user_permissions')->upsert([['tenant_id' => $this->co->tenant->id, 'user_id' => $usuario->id, 'permission_id' => Access::permissionIds()[$clave], 'granted' => true, 'created_at' => now()]], ['user_id', 'permission_id'], ['granted']);
    });

    it('el buscador no muestra clientes de otra sede si la empresa los separó', function () {
        $this->setRules($this->co->tenant, ['crm.branch_staff_all_customers' => false]);
        $ajena = $this->customer($this->co->tenant, 'Zulema', 'Del Norte');
        $propia = $this->customer($this->co->tenant, 'Zulema', 'De Aquí');
        DB::table('customers')->where('id', $ajena->id)->update(['home_branch_id' => $this->norte->id]);
        DB::table('customers')->where('id', $propia->id)->update(['home_branch_id' => $this->co->branch->id]);
        $buscar = fn ($quien) => collect($this->as($quien)->getJson('/api/search?q=Zulema')->assertOk()->json('groups'))->firstWhere('key', 'customers')['items'] ?? [];

        expect(array_column($buscar($this->staff($this->co, 'reception')), 'id'))->toBe([$propia->id])
            ->and($buscar($this->co->owner))->toHaveCount(2);
    });

    it('el feriado solo muestra y cuenta las citas que quien consulta puede ver', function () {
        $aqui = $this->book($this->co, $this->customer($this->co->tenant, 'Clara'), $this->corte, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated()->json('id');
        $deBeto = $this->book($this->co, $this->customer($this->co->tenant, 'Celia'), $this->corte, $this->beto, $this->at($this->co->tenant, '11:00'))->assertCreated()->json('id');
        $this->book($this->co, $this->customer($this->co->tenant, 'Norma'), $this->corte, $this->nora, $this->at($this->co->tenant, '10:00'), ['branch_id' => $this->norte->id])->assertCreated();
        $feriado = $this->as($this->co->owner)->postJson('/api/holidays', ['name' => 'Aniversario', 'date' => $this->dia->format('Y-m-d')])->assertCreated()->assertJsonPath('affected_count', 3)->json('id');
        $recepcion = $this->staff($this->co, 'reception');
        ($this->permiso)($recepcion, 'holidays.view');
        ($this->permiso)($this->ana->user, 'holidays.view');

        $ver = fn ($quien) => $this->as($quien)->getJson("/api/holidays/{$feriado}")->assertOk()->json();
        $lista = fn ($quien) => collect($this->as($quien)->getJson('/api/holidays')->assertOk()->json('holidays'))->firstWhere('id', $feriado)['affected_count'];

        expect(array_column($ver($recepcion)['affected'], 'id'))->toBe([$aqui, $deBeto])
            ->and($ver($recepcion)['affected_count'])->toBe(2)
            ->and($lista($recepcion))->toBe(2)
            ->and(array_column($ver($this->ana->user)['affected'], 'id'))->toBe([$aqui])
            ->and($lista($this->ana->user))->toBe(1)
            ->and($this->as($this->ana->user)->getJson('/api/holidays/affected?date=' . $this->dia->format('Y-m-d'))->assertOk()->json('count'))->toBe(1)
            ->and($ver($this->co->owner)['affected'])->toHaveCount(3);
    });
});

describe('cancelar un mensaje que ya está saliendo', function () {
    beforeEach(function () {
        $this->mensaje = function (array $extra = []) {
            $id = (string) Str::uuid();
            DB::table('messages')->insert($extra + ['id' => $id, 'tenant_id' => $this->co->tenant->id, 'branch_id' => $this->co->branch->id, 'channel' => 'email', 'kind' => 'manual', 'to_address' => 'x@y.test', 'subject' => 'Hola', 'body' => 'Hola', 'status' => 'queued', 'created_at' => now()->subMinute(), 'updated_at' => now()]);

            return $id;
        };
        $this->mientrasSale = function (string $id, Closure $accion) {
            $respuesta = null;
            $dentro = false;
            DB::listen(function ($consulta) use (&$respuesta, &$dentro, $accion) {
                if (!$dentro && str_contains($consulta->sql, '"messages"') && str_starts_with($consulta->sql, 'update') && str_contains($consulta->sql, '"attempts"')) {
                    $dentro = true;
                    $respuesta = $accion();
                }
            });
            Messaging::process($this->co->tenant->id);

            return $respuesta;
        };
    });

    it('no se cancela en el primer intento ni en un reintento', function (array $extra) {
        $id = ($this->mensaje)($extra);
        $this->as($this->co->owner);

        $respuesta = ($this->mientrasSale)($id, fn () => $this->postJson("/api/messages/{$id}/cancel"));

        $respuesta->assertStatus(422)->assertJsonValidationErrors('message');
        expect(DB::table('messages')->where('id', $id)->value('status'))->toBe('simulated');
    })->with([
        'primer intento' => [[]],
        'reintento'      => [['attempts' => 1, 'error' => 'No se pudo conectar con el servidor de correo.']],
    ]);

    it('un mensaje programado que ya está saliendo no se reprograma', function () {
        $id = ($this->mensaje)(['status' => 'scheduled', 'scheduled_at' => now()->subMinute()]);
        $this->as($this->co->owner);

        ($this->mientrasSale)($id, fn () => $this->putJson("/api/messages/{$id}", ['subject' => 'Otro', 'body' => 'Otro', 'scheduled_at' => now('America/Lima')->addDay()->format('Y-m-d\TH:i')]))->assertStatus(422);
    });

    it('sí se cancela mientras espera su turno o su reintento', function () {
        $this->as($this->co->owner)->postJson('/api/messages/' . ($this->mensaje)() . '/cancel')->assertOk()->assertJsonPath('status', 'cancelled');
        $this->postJson('/api/messages/' . ($this->mensaje)(['attempts' => 1, 'error' => 'Falló la conexión.', 'scheduled_at' => now()->addMinutes(5)]) . '/cancel')->assertOk()->assertJsonPath('status', 'cancelled');
    });
});

describe('correo de cita cancelada', function () {
    beforeEach(function () {
        $corte = $this->servicePriced($this->co->tenant, 50, 'Corte');
        $this->cancelarCita = function () use ($corte) {
            $cita = $this->book($this->co, $this->customer($this->co->tenant), $corte, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated()->json('id');
            $this->as($this->co->owner)->postJson("/api/appointments/{$cita}/status", ['status' => 'cancelled', 'reason' => 'Se enfermó'])->assertOk();

            return DB::table('messages')->where('kind', 'appointment_cancelled')->where('entity_id', $cita)->first()->body;
        };
    });

    it('trae el enlace del portal', function () {
        expect(($this->cancelarCita)())->toContain(Messaging::portalUrl())->not->toContain('[Portal]');
    });

    it('respeta el texto que la empresa ya escribió', function () {
        DB::table('message_settings')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'kind' => 'appointment_cancelled', 'enabled' => true, 'body' => 'Mi texto para [Nombre].', 'options' => '{}', 'created_at' => now(), 'updated_at' => now()]);

        expect(($this->cancelarCita)())->toBe('Mi texto para Clienta.');
    });

    it('ofrece el dato del portal al editar, sin cambiar los datos de la plantilla de WhatsApp aprobada', function () {
        $plantilla = WhatsApp::templateParams((object) ['kind' => 'appointment_cancelled', 'meta' => ['vars' => ['Nombre' => 'Rosa', 'Empresa' => 'Spa', 'Portal' => 'https://x.test/login']]]);

        expect(array_column(Messaging::settings($this->co->tenant->id)['appointment_cancelled']['variables'], 'token'))->toContain('[Portal]')
            ->and($plantilla)->toBe(['Rosa', '', '', '', '', '', '', 'Spa']);
    });
});
