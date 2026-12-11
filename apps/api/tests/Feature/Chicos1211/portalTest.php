<?php

use App\Support\Confirmations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->servicio = $this->servicePriced($this->co->tenant, 60, 'Limpieza facial');
    DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 60, 'online_booking' => true, 'requires_deposit' => false]);
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    DB::table('holidays')->where('tenant_id', $this->co->tenant->id)->delete();

    $this->espera = function (array $extra = []) {
        $id = (string) Str::uuid();
        DB::table('waitlist_entries')->insert($extra + [
            'id' => $id, 'tenant_id' => $this->co->tenant->id, 'branch_id' => $this->co->branch->id, 'customer_id' => $this->clienta->id,
            'service_id' => $this->servicio->id, 'date_from' => now('America/Lima')->format('Y-m-d'), 'status' => 'waiting',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    };

    $this->correo = function () {
        DB::table('tenant_integrations')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'kind' => 'email', 'provider' => 'simulated', 'mode' => 'simulated',
            'settings' => json_encode(['from_address' => 'citas@empresa.test', 'from_name' => 'Empresa']), 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    };

    $this->mascota = function (string $nombre = 'Firulais') {
        $this->setRules($this->co->tenant, ['dependents.enabled' => true]);

        return \App\Models\CustomerDependent::create([
            'tenant_id' => $this->co->tenant->id, 'customer_id' => $this->clienta->id, 'name' => $nombre, 'kind' => 'pet', 'species' => 'Perro', 'status' => 'active',
        ]);
    };
});

describe('204: controles repetidos', function () {
    it('no deja anotar dos veces el mismo control abierto para la misma persona', function () {
        $datos = ['customer_id' => $this->clienta->id, 'label' => 'Control de presión', 'due_date' => now()->addDays(20)->format('Y-m-d')];

        $this->as($this->co->owner)->postJson('/api/recalls', $datos)->assertCreated();
        $this->as($this->co->owner)->postJson('/api/recalls', ['label' => 'control de PRESIÓN'] + $datos)
            ->assertStatus(422)->assertJsonPath('code', 'DUPLICATE');

        $this->as($this->co->owner)->postJson('/api/recalls', ['label' => 'Control de vista'] + $datos)->assertCreated();

        expect(DB::table('recalls')->where('customer_id', $this->clienta->id)->count())->toBe(2);
    });

    it('el mismo servicio cuenta como repetido aunque el nombre cambie', function () {
        $datos = ['customer_id' => $this->clienta->id, 'service_id' => $this->servicio->id, 'due_date' => now()->addDays(20)->format('Y-m-d')];

        $this->as($this->co->owner)->postJson('/api/recalls', ['label' => 'Retoque'] + $datos)->assertCreated();
        $this->as($this->co->owner)->postJson('/api/recalls', ['label' => 'Otro nombre'] + $datos)->assertStatus(422)->assertJsonPath('code', 'DUPLICATE');
    });

    it('si el anterior ya se cerró, sí se puede anotar de nuevo', function () {
        $datos = ['customer_id' => $this->clienta->id, 'label' => 'Control de presión', 'due_date' => now()->addDays(20)->format('Y-m-d')];
        $id = $this->as($this->co->owner)->postJson('/api/recalls', $datos)->assertCreated()->json('id');
        $this->as($this->co->owner)->postJson("/api/recalls/{$id}/status", ['status' => 'done'])->assertOk();

        $this->as($this->co->owner)->postJson('/api/recalls', $datos)->assertCreated();
    });
});

describe('214 y 216: lista de espera', function () {
    it('buscar horario permite seguir buscando más adelante', function () {
        $id = ($this->espera)(['professional_id' => $this->ana->id]);

        $primera = $this->as($this->co->owner)->getJson("/api/waitlist/{$id}/slots")->assertOk()->json();
        $siguiente = $this->as($this->co->owner)->getJson("/api/waitlist/{$id}/slots?after={$primera['searched_until']}")->assertOk()->json();

        expect($primera['more'])->toBeTrue()
            ->and($siguiente['days'][0]['date'] > $primera['searched_until'])->toBeTrue()
            ->and($siguiente['searched_until'] > $primera['searched_until'])->toBeTrue();
    });

    it('con última fecha cercana, no ofrece seguir buscando', function () {
        $id = ($this->espera)(['date_to' => now('America/Lima')->addDays(2)->format('Y-m-d')]);

        expect($this->as($this->co->owner)->getJson("/api/waitlist/{$id}/slots")->assertOk()->json('more'))->toBeFalse();
    });

    it('un registro vencido se extiende con fechas nuevas y vuelve a esperar', function () {
        $id = ($this->espera)([
            'date_from' => now('America/Lima')->subDays(10)->format('Y-m-d'),
            'date_to' => now('America/Lima')->subDays(2)->format('Y-m-d'),
            'status' => 'expired',
        ]);
        $base = ['service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'date_from' => now('America/Lima')->format('Y-m-d')];

        $this->as($this->co->owner)->putJson("/api/waitlist/{$id}", ['date_to' => now('America/Lima')->subDay()->format('Y-m-d'), 'date_from' => now('America/Lima')->subDays(3)->format('Y-m-d')] + $base)
            ->assertStatus(422)->assertJsonPath('code', 'EXPIRED');

        $this->as($this->co->owner)->putJson("/api/waitlist/{$id}", $base + ['date_to' => now('America/Lima')->addDays(15)->format('Y-m-d')])
            ->assertOk()->assertJsonPath('status', 'waiting');
    });

    it('un registro retirado sigue sin poder editarse', function () {
        $id = ($this->espera)(['status' => 'cancelled']);

        $this->as($this->co->owner)->putJson("/api/waitlist/{$id}", ['service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'date_from' => now('America/Lima')->format('Y-m-d')])
            ->assertStatus(422)->assertJsonPath('code', 'CLOSED');
    });
});

describe('213: lista de espera en la página del cliente', function () {
    it('la ficha muestra lo que la persona está esperando', function () {
        ($this->espera)(['professional_id' => $this->ana->id]);
        ($this->espera)(['status' => 'cancelled']);

        $perfil = $this->as($this->co->owner)->getJson("/api/customers/{$this->clienta->id}/profile")->assertOk()->json();

        expect($perfil['waitlist'])->toHaveCount(1)
            ->and($perfil['waitlist'][0]['service'])->toBe('Limpieza facial')
            ->and($perfil['waitlist'][0]['professional'])->toBe('Ana Torres');
        $this->assertContrato($perfil, 'clientes', 'CustomerProfile');
    });
});

describe('202 y 373: portal', function () {
    it('el portal muestra los controles propios del cliente', function () {
        DB::table('recalls')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'customer_id' => $this->clienta->id,
            'label' => 'Control anual', 'due_date' => now()->addDays(5)->format('Y-m-d'), 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $datos = $this->as($this->clienta)->getJson('/api/portal/overview')->assertOk()->json();

        expect($datos['controls'])->toHaveCount(1)
            ->and($datos['controls'][0]['label'])->toBe('Control anual')
            ->and($datos['older'])->toBeFalse();
        $this->assertContrato($datos, 'portal', 'PortalOverview');
    });

    it('trae todas las próximas y deja ver las pasadas más antiguas de a 100', function () {
        $filas = [];
        foreach (range(1, 105) as $i) {
            $inicio = now()->subDays($i)->setTime(15, 0);
            $filas[] = [
                'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'branch_id' => $this->co->branch->id, 'customer_id' => $this->clienta->id,
                'service_id' => $this->servicio->id, 'professional_id' => $this->ana->id, 'code' => 'CIT-P' . $i,
                'starts_at' => $inicio, 'ends_at' => $inicio->copy()->addHour(), 'status' => 'completed', 'created_at' => now(), 'updated_at' => now(),
            ];
        }
        DB::table('appointments')->insert($filas);
        $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated();

        $datos = $this->as($this->clienta)->getJson('/api/portal/overview')->assertOk()->json();
        $ultima = collect($datos['appointments'])->last();
        $antes = $this->as($this->clienta)->getJson("/api/portal/appointments/older?before={$ultima['id']}")->assertOk()->json();

        expect($datos['appointments'])->toHaveCount(101)
            ->and(collect($datos['appointments'])->where('is_upcoming', true))->toHaveCount(1)
            ->and($datos['older'])->toBeTrue()
            ->and($antes['appointments'])->toHaveCount(5)
            ->and($antes['older'])->toBeFalse();
        $this->assertContrato($antes, 'portal', 'PortalOlderAppointments');
    });

    it('no deja pedir citas antiguas tomando como punto la cita de otra persona', function () {
        $otra = $this->customer($this->co->tenant, 'Marta', 'Quispe');
        $cita = $this->book($this->co, $otra, $this->servicio, $this->ana, $this->at($this->co->tenant, '11:00'))->assertCreated()->json('id');

        $this->as($this->clienta)->getJson("/api/portal/appointments/older?before={$cita}")->assertNotFound();
    });
});

describe('167: datos del cliente en el portal', function () {
    it('el cliente cambia su dirección', function () {
        $this->as($this->clienta)->putJson('/api/portal/profile', ['address' => 'Av. Larco 345'])->assertOk()->assertJsonPath('address', 'Av. Larco 345');

        expect($this->clienta->fresh()->address)->toBe('Av. Larco 345')
            ->and($this->as($this->clienta)->getJson('/api/portal/overview')->json('customer.address'))->toBe('Av. Larco 345');
    });

    it('el cliente corrige los datos de su mascota y queda en la bitácora', function () {
        $mascota = ($this->mascota)();

        $this->as($this->clienta)->putJson("/api/portal/dependents/{$mascota->id}", ['name' => 'Firulais Jr.', 'species' => 'Perro', 'breed' => 'Mestizo'])
            ->assertOk()->assertJsonPath('breed', 'Mestizo');

        expect($mascota->fresh()->name)->toBe('Firulais Jr.')
            ->and(DB::table('audit_events')->where('entity_id', $mascota->id)->where('action', 'customer_dependent.updated')->exists())->toBeTrue();
    });

    it('no puede cambiar la mascota de otro cliente', function () {
        $mascota = ($this->mascota)();
        $otra = $this->customer($this->co->tenant, 'Marta', 'Quispe');

        $this->as($otra)->putJson("/api/portal/dependents/{$mascota->id}", ['name' => 'Otro'])->assertNotFound();
    });
});

describe('191: correo repetido entre clientes', function () {
    it('el selector de ingreso dice de quién es cada cuenta', function () {
        $hija = $this->customer($this->co->tenant, 'Sofía', 'Paredes');
        DB::table('customers')->where('id', $hija->id)->update(['email' => $this->clienta->email]);

        $datos = $this->postJson('/api/login', ['email' => $this->clienta->email, 'password' => 'clave-de-prueba-123'])->assertOk()->json();

        expect($datos['requires_tenant_selection'])->toBeTrue()
            ->and(collect($datos['accounts'])->pluck('person_name')->sort()->values()->all())->toBe(['Lucía Paredes', 'Sofía Paredes']);
    });
});

describe('371: sedes sin quien atienda', function () {
    it('el catálogo dice en qué sedes hay quien atienda cada servicio', function () {
        $sola = $this->branch($this->co, 'Sede sin personal');

        $servicio = collect($this->as($this->clienta)->getJson('/api/portal/catalog')->assertOk()->json('services'))->firstWhere('id', $this->servicio->id);

        expect($servicio['staffed_branch_ids'])->toContain($this->co->branch->id)
            ->and($servicio['staffed_branch_ids'])->not->toContain($sola->id);
    });
});

describe('397: franja propia en la lista de espera del portal', function () {
    it('el cliente elige entre qué horas le sirve', function () {
        $this->as($this->clienta)->postJson('/api/portal/waitlist', [
            'service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'time_of_day' => 'custom', 'time_from' => '16:00', 'time_to' => '19:00',
        ])->assertSuccessful();

        $fila = DB::table('waitlist_entries')->where('customer_id', $this->clienta->id)->first();

        expect(substr($fila->time_from, 0, 5))->toBe('16:00')->and(substr($fila->time_to, 0, 5))->toBe('19:00');
    });

    it('pide las dos horas y en orden', function () {
        $base = ['service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'time_of_day' => 'custom'];

        $this->as($this->clienta)->postJson('/api/portal/waitlist', $base + ['time_from' => '16:00'])->assertStatus(422);
        $this->as($this->clienta)->postJson('/api/portal/waitlist', $base + ['time_from' => '16:00', 'time_to' => '15:00'])->assertStatus(422);
    });
});

describe('382: aviso al cliente cuando se libera su cita', function () {
    it('al liberarse por no confirmar, al cliente le llega un mensaje', function () {
        ($this->correo)();
        $cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated()->json('id');
        $inicio = Carbon::parse(DB::table('appointments')->where('id', $cita)->value('starts_at'));
        $this->setRules($this->co->tenant, ['confirm.on_miss' => 'release', 'confirm.deadline_hours' => 24]);
        $this->travelTo($inicio->copy()->subHours(23));

        Confirmations::process($this->co->tenant->fresh());

        $mensaje = DB::table('messages')->where('tenant_id', $this->co->tenant->id)->where('kind', 'appointment_released')->where('customer_id', $this->clienta->id)->first();

        expect(DB::table('appointments')->where('id', $cita)->value('status'))->toBe('cancelled')
            ->and($mensaje)->not->toBeNull()
            ->and($mensaje->body)->toContain('se liberó');
    });
});

describe('396: aviso de la campana a quien cancela', function () {
    it('quien cancela no recibe el aviso del horario libre; los otros administradores sí', function () {
        $admin = $this->staff($this->co, 'reception');
        DB::table('users')->where('id', $admin->id)->update(['is_owner' => true]);
        ($this->espera)(['customer_id' => $this->customer($this->co->tenant, 'Marta', 'Quispe')->id]);
        $cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated()->json('id');

        $this->as($this->co->owner)->postJson("/api/appointments/{$cita}/status", ['status' => 'cancelled', 'reason' => 'Viaje'])->assertOk();

        $avisos = DB::table('user_notifications')->where('tenant_id', $this->co->tenant->id)->where('type', 'waitlist.slot_freed')->pluck('user_id')->all();

        expect($avisos)->toContain($admin->id)->and($avisos)->not->toContain($this->co->owner->id);
    });
});

describe('614: dato [Paciente] o [Mascota]', function () {
    it('el mensaje de una cita para la mascota usa su nombre', function () {
        $mascota = ($this->mascota)('Luna');
        $cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'), ['customer_dependent_id' => $mascota->id])->assertCreated()->json('id');

        $vars = \App\Support\Messaging::appointmentVars($this->co->tenant, \App\Models\Appointment::find($cita));

        expect($vars['Paciente'])->toBe('Luna')
            ->and($vars['Mascota'])->toBe('Luna')
            ->and($vars['Nombre'])->toBe('Lucía')
            ->and(\App\Support\Messaging::settings($this->co->tenant->id)['reminder']['variables'])->toContain(['token' => '[Mascota]', 'label' => \App\Support\Messaging::VARIABLES['Mascota']]);
    });

    it('si la cita es para el mismo cliente, usa su nombre', function () {
        $cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated()->json('id');

        expect(\App\Support\Messaging::appointmentVars($this->co->tenant, \App\Models\Appointment::find($cita))['Paciente'])->toBe('Lucía');
    });
});
