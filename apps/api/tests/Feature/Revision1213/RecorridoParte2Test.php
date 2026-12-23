<?php

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company();
    $this->servicio = $this->servicePriced($this->co->tenant, 60, 'Brushing');
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->clienta = $this->customer($this->co->tenant, 'Daniela', 'Quispe');
});

function estadoProfesional(string $slug): string
{
    return DB::table('statuses')->where('slug', $slug)->whereIn('module_id', DB::table('status_modules')->where('name', 'professionals')->select('id'))->value('id');
}

it('el aviso de un bloqueo sobre una sola cita habla en singular', function () {
    $hora = $this->at($this->co->tenant, '10:00');
    $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $hora)->assertCreated();
    $dia = substr($hora, 0, 10);

    $this->as($this->co->owner)->postJson('/api/availability-blocks', [
        'professional_id' => $this->ana->id, 'starts_at' => "{$dia}T09:30", 'ends_at' => "{$dia}T12:00", 'reason' => 'Cita médica',
    ])->assertCreated();

    $aviso = collect($this->as($this->ana->user)->getJson('/api/notifications')->assertOk()->json('items'))->firstWhere('type', 'block.affected');
    expect($aviso['title'])->toContain('1 cita tuya')
        ->and($aviso['body'])->toBe('Hay que reprogramarla o avisar al cliente. La ves en Agenda.');
});

it('al desactivar a quien tiene una sola cita por venir, los avisos hablan en singular', function () {
    $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated();
    $datos = ['display_name' => 'Ana Torres', 'first_name' => 'Ana', 'last_name' => 'Torres', 'status_id' => estadoProfesional('inactive')];

    $this->as($this->co->owner)->putJson("/api/professionals/{$this->ana->id}", $datos)
        ->assertStatus(422)->assertJsonPath('message', 'Ana Torres tiene 1 cita por venir. Pásala a otra persona o confirma que quieres desactivar su registro igual.');

    $this->as($this->co->owner)->putJson("/api/professionals/{$this->ana->id}", $datos + ['future_action' => 'keep'])
        ->assertOk()->assertJsonPath('notice', 'Se desactivó. Ya no puede entrar al sistema. Su cita por venir sigue agendada: pásala a otra persona desde Citas.');
});

it('la tienda del portal solo ofrece las sedes donde se atiende el paquete', function () {
    $vacia = $this->branch($this->co, 'Sede San Isidro');
    $plan = $this->as($this->co->owner)->postJson('/api/package-plans', [
        'name' => '4 Brushing', 'price' => 140, 'validity_days' => 60,
        'booking_mode' => 'free', 'frequency' => 'weekly', 'professional_mode' => 'any',
        'late_policy' => 'lose', 'refund_policy' => 'none', 'sell_online' => true,
        'items' => [['service_id' => $this->servicio->id, 'sessions' => 4]],
    ])->assertCreated()->json();

    $tienda = $this->as($this->clienta)->getJson('/api/portal/shop')->assertOk()->json();
    expect(collect($tienda['branches'])->pluck('id')->all())->toBe([$this->co->branch->id])
        ->and($tienda['packages'][0]['branch_ids'])->toBe([$this->co->branch->id]);
    $this->assertContrato($tienda, 'portal', 'ShopData');

    $this->as($this->clienta)->postJson("/api/portal/shop/packages/{$plan['id']}", ['branch_id' => $vacia->id])
        ->assertStatus(422)->assertJsonPath('errors.branch_id.0', 'En Sede San Isidro no se atiende este paquete. Elige otra sede.');
    $this->as($this->clienta)->postJson("/api/portal/shop/packages/{$plan['id']}", ['branch_id' => $this->co->branch->id])->assertCreated();
});

it('un paquete que nadie atiende en ninguna sede no se ofrece en la tienda', function () {
    $otro = $this->servicePriced($this->co->tenant, 90, 'Masaje sin terapeuta');
    DB::table('service_professionals')->insert(['tenant_id' => $this->co->tenant->id, 'service_id' => $this->servicio->id, 'professional_id' => $this->ana->id]);
    $this->as($this->co->owner)->postJson('/api/package-plans', [
        'name' => '3 Masajes', 'price' => 240, 'validity_days' => 60,
        'booking_mode' => 'free', 'frequency' => 'weekly', 'professional_mode' => 'any',
        'late_policy' => 'lose', 'refund_policy' => 'none', 'sell_online' => true,
        'items' => [['service_id' => $otro->id, 'sessions' => 3]],
    ])->assertCreated();
    DB::table('service_professionals')->insert(['tenant_id' => $this->co->tenant->id, 'service_id' => $otro->id, 'professional_id' => $this->professional($this->co, 'Sin Horario')->id]);
    DB::table('professional_schedules')->where('professional_id', DB::table('professionals')->where('display_name', 'Sin Horario')->value('id'))->delete();

    expect($this->as($this->clienta)->getJson('/api/portal/shop')->assertOk()->json('packages'))->toBe([]);
});

it('el aviso de un pedido de soporte no termina con dos puntos', function () {
    $this->as($this->co->owner)->postJson('/api/support/tickets', [
        'subject' => 'No me llega el correo', 'body' => 'Configuré el correo y quiero saber si está bien.', 'priority' => 'normal',
    ])->assertCreated();

    $aviso = DB::table('user_notifications')->where('type', 'support.new')->orderByDesc('created_at')->value('body');
    expect($aviso)->toContain('Responder hasta el')->not->toContain('..');
});
