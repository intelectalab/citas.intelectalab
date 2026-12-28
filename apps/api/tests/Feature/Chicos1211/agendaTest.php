<?php

use App\Models\Appointment;
use App\Support\AppointmentFlow;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Manicure');
    DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 60, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0, 'online_booking' => true, 'requires_deposit' => false]);
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->beto = $this->professional($this->co, 'Beto Ríos');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    $this->dia = substr($this->at($this->co->tenant, '10:00'), 0, 10);
    $this->bloqueo = fn (array $extra = []) => $extra + [
        'professional_id' => $this->ana->id, 'kind' => 'other', 'reason' => 'Trámite personal',
        'starts_at' => "{$this->dia}T09:00", 'ends_at' => "{$this->dia}T12:00",
    ];
});

describe('bloqueos', function () {
    it('no deja registrar dos bloqueos de la misma persona en el mismo rango, pero sí editar el propio', function () {
        $id = $this->as($this->co->owner)->postJson('/api/availability-blocks', ($this->bloqueo)())->assertCreated()->json('id');

        $this->as($this->co->owner)->postJson('/api/availability-blocks', ($this->bloqueo)(['starts_at' => "{$this->dia}T11:00", 'ends_at' => "{$this->dia}T14:00"]))
            ->assertStatus(422)->assertJsonValidationErrors('starts_at');

        $this->as($this->co->owner)->postJson('/api/availability-blocks', ($this->bloqueo)(['professional_id' => $this->beto->id]))->assertCreated();
        $this->as($this->co->owner)->postJson('/api/availability-blocks', ($this->bloqueo)(['starts_at' => "{$this->dia}T12:00", 'ends_at' => "{$this->dia}T13:00"]))->assertCreated();

        $this->as($this->co->owner)->putJson("/api/availability-blocks/{$id}", ($this->bloqueo)(['ends_at' => "{$this->dia}T11:30"]))->assertOk();
    });

    it('los anteriores traen todo el rango de fechas que se pide, sin el tope de 200', function () {
        foreach (range(1, 3) as $meses) {
            DB::table('availability_blocks')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'professional_id' => $this->ana->id,
                'starts_at' => now()->subMonths($meses * 6)->toIso8601String(), 'ends_at' => now()->subMonths($meses * 6)->addHour()->toIso8601String(),
                'reason' => "Hace {$meses}", 'kind' => 'other',
            ]);
        }

        $desde = now()->subMonths(13)->format('Y-m-d');
        $filas = $this->as($this->co->owner)->getJson("/api/availability-blocks?period=past&from={$desde}")->assertOk()->json();

        expect(collect($filas)->pluck('reason')->sort()->values()->all())->toBe(['Hace 1', 'Hace 2']);
    });

    it('la agenda marca el bloqueo que se puede forzar', function () {
        $this->as($this->co->owner)->postJson('/api/availability-blocks', ($this->bloqueo)())->assertCreated();
        $this->as($this->co->owner)->postJson('/api/availability-blocks', ($this->bloqueo)(['professional_id' => $this->beto->id, 'kind' => 'vacation', 'reason' => 'Vacaciones']))->assertCreated();

        $dia = $this->as($this->co->owner)->getJson("/api/appointments/day?date={$this->dia}&branch_id={$this->co->branch->id}")->assertOk();
        $de = fn (string $id) => collect($dia->json('professionals'))->firstWhere('id', $id)['blocks'][0];

        expect($de($this->ana->id)['overridable'])->toBeTrue()
            ->and($de($this->beto->id)['overridable'])->toBeFalse();
    });

    it('avisa a los clientes de las citas que quedaron dentro del bloqueo, una sola vez', function () {
        $this->book($this->co, $this->clienta, $this->servicio, $this->ana, "{$this->dia}T10:00")->assertCreated();
        $id = $this->as($this->co->owner)->postJson('/api/availability-blocks', ($this->bloqueo)())->assertCreated()->json('id');

        $this->as($this->co->owner)->postJson("/api/availability-blocks/{$id}/notify-customers")->assertOk()->assertJsonPath('sent', 1);

        $mensaje = DB::table('messages')->where('tenant_id', $this->co->tenant->id)->where('kind', 'appointment_affected')->first();
        expect($mensaje)->not->toBeNull()
            ->and($mensaje->subject)->toContain('Tenemos que mover tu cita')
            ->and($mensaje->body)->toContain('Ana Torres no atenderá ese día');

        $this->as($this->co->owner)->postJson("/api/availability-blocks/{$id}/notify-customers")->assertOk()->assertJsonPath('sent', 0);
    });
});

describe('feriados', function () {
    it('los nacionales incluyen Jueves y Viernes Santo de cada año', function () {
        $this->as($this->co->owner)->postJson('/api/holidays/national', ['year' => 2027])->assertOk();

        $nombres = DB::table('holidays')->where('tenant_id', $this->co->tenant->id)->whereYear('date', 2027)->pluck('name', 'date')->mapWithKeys(fn ($n, $d) => [substr($d, 0, 10) => $n]);

        expect($nombres['2027-03-25'] ?? null)->toBe('Jueves Santo')
            ->and($nombres['2027-03-26'] ?? null)->toBe('Viernes Santo');
    });

    it('antes de guardar dice cuántas citas hay ese día y si ya hay otro feriado', function () {
        $this->book($this->co, $this->clienta, $this->servicio, $this->ana, "{$this->dia}T10:00")->assertCreated();

        $this->as($this->co->owner)->getJson("/api/holidays/affected?date={$this->dia}")->assertOk()
            ->assertJsonPath('count', 1)->assertJsonPath('existing', null);

        $this->as($this->co->owner)->postJson('/api/holidays', ['name' => 'Aniversario', 'date' => $this->dia])->assertCreated();
        $this->as($this->co->owner)->getJson("/api/holidays/affected?date={$this->dia}")->assertOk()->assertJsonPath('existing', 'Aniversario');
    });

    it('se eliminan varios a la vez', function () {
        $this->as($this->co->owner)->postJson('/api/holidays/national', ['year' => 2020])->assertOk();
        $ids = DB::table('holidays')->where('tenant_id', $this->co->tenant->id)->whereYear('date', 2020)->pluck('id')->all();

        $this->as($this->co->owner)->postJson('/api/holidays/bulk-delete', ['ids' => $ids])->assertOk()->assertJsonPath('deleted', count($ids));

        expect(DB::table('holidays')->where('tenant_id', $this->co->tenant->id)->whereYear('date', 2020)->count())->toBe(0);
    });

    it('el portal dice que el día es feriado y muestra dirección y horario de la sede', function () {
        $slug = DB::table('tenants')->where('id', $this->co->tenant->id)->value('slug');
        RateLimiter::clear('read|' . $slug . '|127.0.0.1');
        DB::table('branches')->where('id', $this->co->branch->id)->update(['address' => 'Av. Larco 123', 'district' => 'Miraflores']);
        \App\Support\BranchHours::replace($this->co->tenant->id, $this->co->branch->id, collect(range(1, 5))->map(fn ($d) => ['weekday' => $d, 'opens' => '09:00', 'closes' => '18:00'])->push(['weekday' => 6, 'opens' => '09:00', 'closes' => '13:00'])->all());
        DB::table('holidays')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'date' => $this->dia, 'name' => 'Día de la empresa', 'closed' => true, 'created_at' => now(), 'updated_at' => now()]);

        $this->getJson("/api/public/booking/{$slug}/availability?" . http_build_query(['service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'date' => $this->dia]))
            ->assertOk()->assertJsonPath('holiday', 'Día de la empresa')->assertJsonPath('times', []);

        $dia = collect($this->getJson("/api/public/booking/{$slug}/days?" . http_build_query(['service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'from' => $this->dia, 'days' => 1]))->assertOk()->json('days'))->first();
        expect($dia['holiday'])->toBe('Día de la empresa')->and($dia['state'])->toBe('closed');

        $sede = collect($this->getJson("/api/public/booking/{$slug}/catalog")->assertOk()->json('branches'))->firstWhere('id', $this->co->branch->id);
        expect($sede['address'])->toBe('Av. Larco 123, Miraflores')
            ->and($sede['hours'])->toBe('Lun a Vie 09:00–18:00 · Sáb 09:00–13:00');
    });
});

describe('sedes', function () {
    it('se marca la sede principal y la agenda la ofrece primero', function () {
        $this->travel(1)->seconds();
        $otra = $this->branch($this->co, 'Agencia Alfa');

        $context = $this->as($this->co->owner)->getJson('/api/appointments/context')->assertOk()->json('branches');
        expect(collect($context)->firstWhere('is_main', true)['id'])->toBe($this->co->branch->id);

        $this->as($this->co->owner)->postJson("/api/branches/{$otra->id}/main")->assertOk()->assertJsonPath('is_main', true);

        $context = $this->as($this->co->owner)->getJson('/api/appointments/context')->assertOk()->json('branches');
        expect(collect($context)->where('is_main', true)->pluck('id')->all())->toBe([$otra->id]);

        $lista = collect($this->as($this->co->owner)->getJson('/api/branches')->assertOk()->json('branches'));
        expect($lista->firstWhere('id', $this->co->branch->id)['is_main'])->toBeFalse();
    });

    it('una sucursal sin historia se elimina; con citas solo se desactiva', function () {
        $vacia = $this->branch($this->co, 'Creada por error');
        $usada = $this->branch($this->co, 'Sede con citas');
        $pro = $this->professional($this->co, 'Carla Díaz', 0, $usada);
        $this->book($this->co, $this->clienta, $this->servicio, $pro, "{$this->dia}T10:00", ['branch_id' => $usada->id])->assertCreated();

        $this->as($this->co->owner)->deleteJson("/api/branches/{$vacia->id}")->assertOk();
        expect(DB::table('branches')->where('id', $vacia->id)->exists())->toBeFalse();

        $this->as($this->co->owner)->deleteJson("/api/branches/{$usada->id}")->assertStatus(422)->assertJsonPath('code', 'HAS_HISTORY');
        $this->as($this->ana->user)->deleteJson("/api/branches/{$usada->id}")->assertForbidden();
    });

    it('la empresa cambia su zona horaria desde su página', function () {
        $this->as($this->co->owner)->putJson('/api/company', ['name' => 'Mi Salón', 'timezone' => 'America/Bogota'])->assertOk();
        expect(DB::table('tenants')->where('id', $this->co->tenant->id)->value('timezone'))->toBe('America/Bogota');

        $this->as($this->co->owner)->putJson('/api/company', ['name' => 'Mi Salón', 'timezone' => 'Marte/Base'])->assertStatus(422);
    });
});

describe('tiempos de atención', function () {
    beforeEach(function () {
        $this->cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, "{$this->dia}T10:00")->assertCreated()->json('id');
        $this->atrasar = function (string $id, int $horas) {
            Appointment::where('id', $id)->update(['starts_at' => now()->subHours($horas), 'ends_at' => now()->subHours($horas)->addHour()]);
        };
    });

    it('sin paso de llegada, al dar por atendida toma la hora agendada como inicio', function () {
        $this->setRules($this->co->tenant, ['agenda.checkin_step' => false]);
        ($this->atrasar)($this->cita, 2);

        $this->as($this->co->owner)->postJson("/api/appointments/{$this->cita}/status", ['status' => AppointmentFlow::COMPLETED])->assertOk();

        $cita = Appointment::find($this->cita);
        expect($cita->started_at->equalTo($cita->starts_at))->toBeTrue()
            ->and(\App\Support\AppointmentTiming::isMeasured($cita))->toBeTrue();
    });

    it('se corrige la hora de inicio y de fin de una atención y queda en el historial', function () {
        ($this->atrasar)($this->cita, 5);
        Appointment::where('id', $this->cita)->update(['status' => AppointmentFlow::COMPLETED, 'started_at' => now()->subHours(5), 'completed_at' => now()->subHours(5)]);
        $local = fn (Carbon $c) => $c->copy()->setTimezone('America/Lima')->format('Y-m-d\TH:i');
        $inicio = now()->subHours(5)->startOfMinute();

        $this->as($this->co->owner)->postJson("/api/appointments/{$this->cita}/timing", ['started_at' => $local($inicio), 'completed_at' => $local($inicio->copy()->addMinutes(50))])
            ->assertOk()->assertJsonPath('timing.service_seconds', 3000);

        $this->as($this->co->owner)->postJson("/api/appointments/{$this->cita}/timing", ['started_at' => $local($inicio), 'completed_at' => $local($inicio->copy()->subMinutes(5))])
            ->assertStatus(422);

        expect(DB::table('audit_events')->where('action', 'appointment.timing_corrected')->count())->toBe(1);
    });

    it('avisa cuando una atención quedó abierta mucho después de su hora', function () {
        ($this->atrasar)($this->cita, 3);
        Appointment::where('id', $this->cita)->update(['status' => AppointmentFlow::IN_PROGRESS, 'started_at' => now()->subHours(3)]);

        \App\Support\DueNotices::openAttentions($this->co->tenant);
        \App\Support\DueNotices::openAttentions($this->co->tenant);

        $avisos = DB::table('user_notifications')->where('type', 'attention.open')->where('user_id', $this->ana->user->id)->get();
        expect($avisos)->toHaveCount(1)
            ->and($avisos[0]->title)->toContain('sigue «En atención»');
    });

    it('«más ágil» compara contra el mismo servicio y pide un mínimo de atenciones', function () {
        $otro = $this->servicePriced($this->co->tenant, 120, 'Pedicure');
        $hecha = function (object $pro, object $servicio, int $minutos, int $haceHoras) {
            DB::table('appointments')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'branch_id' => $this->co->branch->id, 'customer_id' => $this->clienta->id,
                'service_id' => $servicio->id, 'professional_id' => $pro->id, 'code' => 'C-' . Str::upper(Str::random(6)), 'status' => AppointmentFlow::COMPLETED,
                'starts_at' => now()->subHours($haceHoras), 'ends_at' => now()->subHours($haceHoras)->addHour(),
                'started_at' => now()->subHours($haceHoras), 'completed_at' => now()->subHours($haceHoras)->addMinutes($minutos),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        };

        foreach (range(1, 5) as $i) {
            $hecha($this->ana, $this->servicio, 40, $i * 3);
            $hecha($this->beto, $otro, 70, $i * 3 + 1);
            $hecha($this->beto, $otro, 90, $i * 3 + 2);
        }

        $filas = collect($this->as($this->co->owner)->getJson('/api/appointments/metrics')->assertOk()->json('by_professional'))->keyBy('id');

        expect($filas[$this->ana->id]['relative_minutes'])->toEqual(0)
            ->and($filas[$this->beto->id]['relative_minutes'])->toEqual(0)
            ->and($filas[$this->ana->id]['diff_minutes'])->toBeLessThan($filas[$this->beto->id]['diff_minutes']);
    });
});
