<?php

use App\Models\CareRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function fichasPlantilla(object $test, array $campos, array $extra = []): string
{
    $id = (string) Str::uuid();
    DB::table('record_templates')->insert($extra + [
        'id' => $id, 'tenant_id' => $test->co->tenant->id, 'name' => 'Consulta general',
        'fields' => json_encode($campos),
    ]);

    return $id;
}

describe('fichas', function () {
    beforeEach(function () {
        $this->co = $this->company(['business' => 'medical']);
        $this->servicio = $this->servicePriced($this->co->tenant, 120, 'Consulta');
        $this->doctora = $this->professional($this->co, 'Elena Ruiz');
        $this->paciente = $this->customer($this->co->tenant, 'Mario', 'Salas');
        $this->plantilla = fichasPlantilla($this, [['key' => 'motivo', 'label' => 'Motivo', 'type' => 'textarea', 'required' => false]]);
        DB::table('record_template_services')->insert(['tenant_id' => $this->co->tenant->id, 'record_template_id' => $this->plantilla, 'service_id' => $this->servicio->id]);
        $this->cita = $this->book($this->co, $this->paciente, $this->servicio, $this->doctora, $this->at($this->co->tenant, '09:00'))->assertCreated()->json('id');
        $this->borrador = fn () => $this->as($this->doctora->user)
            ->putJson("/api/appointments/{$this->cita}/record", ['data' => ['motivo' => 'Dolor de cabeza']])
            ->assertOk()
            ->json('id');
        $this->editarPlantilla = fn (array $campos, array $extra = []) => $this->as($this->co->owner)
            ->putJson("/api/record-templates/{$this->plantilla}", $extra + [
                'name' => 'Consulta general', 'fields' => $campos, 'service_ids' => [$this->servicio->id],
            ]);
    });

    it('la ficha guarda la versión de la plantilla con que se llenó y la pasa a la nueva al actualizarla', function () {
        $id = ($this->borrador)();

        expect(CareRecord::find($id)->template_version)->toBe(1);
        $this->as($this->doctora->user)->getJson("/api/appointments/{$this->cita}/record")->assertJsonPath('record.template_version', 1);

        ($this->editarPlantilla)([
            ['key' => 'motivo', 'label' => 'Motivo', 'type' => 'textarea'],
            ['key' => 'presion', 'label' => 'Presión', 'type' => 'text'],
        ])->assertOk()->assertJsonPath('version', 2);

        expect(CareRecord::find($id)->template_version)->toBe(1);

        $this->as($this->doctora->user)->postJson("/api/appointments/{$this->cita}/record/refresh-template", [])->assertOk()
            ->assertJsonPath('record.template_version', 2);
    });

    it('quien edita la plantilla ve cuántos borradores quedan con la versión anterior', function () {
        $this->pendientes = fn () => collect($this->as($this->co->owner)->getJson('/api/record-templates')->assertOk()->json('templates'))->firstWhere('id', $this->plantilla)['outdated_drafts'];
        ($this->borrador)();

        expect(($this->pendientes)())->toBe(0);

        ($this->editarPlantilla)([['key' => 'motivo', 'label' => 'Motivo de la consulta', 'type' => 'textarea']])->assertOk()
            ->assertJsonPath('outdated_drafts', 1);

        expect(($this->pendientes)())->toBe(1);

        $this->as($this->doctora->user)->putJson("/api/appointments/{$this->cita}/record", ['data' => ['motivo' => 'Listo'], 'sign' => true])->assertOk();

        expect(($this->pendientes)())->toBe(0);
    });

    it('guardar la hoja no le quita a la plantilla lo de confidencial', function () {
        DB::table('record_templates')->where('id', $this->plantilla)->update(['is_confidential' => true]);

        ($this->editarPlantilla)([['key' => 'motivo', 'label' => 'Motivo', 'type' => 'textarea']], ['is_confidential' => true, 'active' => true])
            ->assertOk()->assertJsonPath('is_confidential', true);
    });

    it('un borrador cuyo servicio se quedó sin plantilla avisa y se puede firmar igual', function () {
        ($this->borrador)();

        $this->as($this->doctora->user)->getJson("/api/appointments/{$this->cita}/record")->assertJsonPath('template_missing', false);

        ($this->editarPlantilla)([['key' => 'motivo', 'label' => 'Motivo', 'type' => 'textarea']], ['service_ids' => []])->assertOk();

        $this->as($this->doctora->user)->getJson("/api/appointments/{$this->cita}/record")->assertOk()
            ->assertJsonPath('template_missing', true)
            ->assertJsonPath('record.fields.0.key', 'motivo');

        $this->as($this->doctora->user)->putJson("/api/appointments/{$this->cita}/record", ['data' => ['motivo' => 'Listo'], 'sign' => true])->assertOk();

        $this->as($this->doctora->user)->getJson("/api/appointments/{$this->cita}/record")->assertJsonPath('template_missing', false);
    });
});

describe('salas', function () {
    beforeEach(function () {
        $this->co = $this->company(['modules_off' => []]);
        $this->crear = fn (array $datos = [], $branchId = null) => $this->as($this->co->owner)
            ->postJson('/api/branches/' . ($branchId ?? $this->co->branch->id) . '/rooms', $datos + ['name' => 'Sala ' . Str::random(4)]);
    });

    it('una sala puede ser cabina, sillón o consultorio y conserva su tipo al editarla', function () {
        $cabina = ($this->crear)(['name' => 'Cabina 1', 'type' => 'cabina'])->assertCreated()
            ->assertJsonPath('kind', 'room')->assertJsonPath('type', 'cabina')->assertJsonPath('type_label', 'Cabina')->json('id');
        ($this->crear)(['name' => 'Láser', 'type' => 'equipo'])->assertCreated()->assertJsonPath('kind', 'equipment');
        ($this->crear)(['name' => 'Raro', 'type' => 'nave'])->assertStatus(422)->assertJsonValidationErrors('type');

        $this->as($this->co->owner)->putJson("/api/rooms/{$cabina}", ['name' => 'Cabina facial'])->assertOk()->assertJsonPath('type', 'cabina');

        $lista = $this->as($this->co->owner)->getJson('/api/rooms')->assertOk();
        expect(collect($lista->json('rooms'))->firstWhere('id', $cabina)['type_label'])->toBe('Cabina')
            ->and(collect($lista->json('types'))->pluck('value'))->toContain('sillon', 'consultorio', 'equipo');
    });

    it('una sala se pasa a otra sede con sus equipos, salvo que tenga citas próximas', function () {
        $sede2 = $this->branch($this->co);
        $sala = ($this->crear)(['name' => 'Cabina 1'])->json('id');
        $equipo = ($this->crear)(['name' => 'Láser', 'kind' => 'equipment', 'parent_id' => $sala])->json('id');

        $servicio = $this->servicePriced($this->co->tenant, 50);
        $pro = $this->professional($this->co);
        $cita = $this->book($this->co, $this->customer($this->co->tenant), $servicio, $pro, $this->at($this->co->tenant))->assertCreated()->json('id');
        DB::table('appointments')->where('id', $cita)->update(['room_id' => $sala]);

        $this->as($this->co->owner)->putJson("/api/rooms/{$sala}", ['name' => 'Cabina 1', 'branch_id' => $sede2->id])
            ->assertStatus(422)->assertJsonValidationErrors('branch_id');

        DB::table('appointments')->where('id', $cita)->update(['status' => 'cancelled']);

        $this->as($this->co->owner)->putJson("/api/rooms/{$sala}", ['name' => 'Cabina 1', 'branch_id' => $sede2->id])
            ->assertOk()->assertJsonPath('branch_id', $sede2->id);

        expect(DB::table('rooms')->where('id', $equipo)->value('branch_id'))->toBe($sede2->id)
            ->and(DB::table('rooms')->where('id', $equipo)->value('parent_id'))->toBe($sala);
    });

    it('no se pasa una sala a una sede de otra empresa', function () {
        $otra = $this->company();
        $sala = ($this->crear)(['name' => 'Cabina 1'])->json('id');

        $this->as($this->co->owner)->putJson("/api/rooms/{$sala}", ['name' => 'Cabina 1', 'branch_id' => $otra->branch->id])
            ->assertStatus(422)->assertJsonValidationErrors('branch_id');
    });

    it('cambiar en Configuración qué pasa con los equipos fuera de uso avisa por cada sala afectada', function () {
        $sala = ($this->crear)(['name' => 'Cabina 1'])->json('id');
        ($this->crear)(['name' => 'Láser', 'kind' => 'equipment', 'parent_id' => $sala, 'status' => 'inactive'])->assertCreated();

        $avisos = fn (string $tipo) => DB::table('user_notifications')->where('user_id', $this->co->owner->id)->where('type', $tipo)->count();

        $this->as($this->co->owner)->putJson('/api/tenant-settings', ['equipment_down' => 'disable'])->assertOk();
        expect($avisos('room.down'))->toBe(1);

        $this->as($this->co->owner)->putJson('/api/tenant-settings', ['equipment_down' => 'disable'])->assertOk();
        expect($avisos('room.down'))->toBe(1);

        $this->as($this->co->owner)->putJson('/api/tenant-settings', ['equipment_down' => 'none'])->assertOk();
        expect($avisos('room.up'))->toBe(1);
    });
});
