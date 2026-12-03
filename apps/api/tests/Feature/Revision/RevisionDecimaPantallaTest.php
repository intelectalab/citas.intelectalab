<?php

use Illuminate\Support\Facades\DB;

describe('Revisión en pantalla de la novena tanda: adelanto al no asistir', function () {
    beforeEach(function () {
        $this->co = $this->company();
        $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Manicure');
        DB::table('services')->where('id', $this->servicio->id)->update([
            'duration_minutes' => 60, 'online_booking' => true, 'requires_deposit' => true, 'deposit_type' => 'percent', 'deposit_value' => 30,
        ]);
        $this->ana = $this->professional($this->co, 'Ana Torres');
        $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');

        $this->reservarYPagar = function () {
            $token = $this->as($this->clienta)->postJson('/api/portal/appointments', [
                'service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'professional_id' => $this->ana->id,
                'starts_at' => $this->at($this->co->tenant, '10:00'),
            ])->assertStatus(202)->json('deposit.token');
            $this->postJson("/api/pay/{$token}/simulate", ['result' => 'approved'])->assertOk();

            return DB::table('appointments')->where('tenant_id', $this->co->tenant->id)->where('customer_id', $this->clienta->id)->latest('created_at')->first();
        };
        $this->detalle = fn ($cita) => $this->as($this->co->owner)->getJson("/api/appointments/{$cita->id}")->assertOk();
    });

    it('de fábrica, la cita avisa que el adelanto queda para la empresa si no asiste', function () {
        $cita = ($this->reservarYPagar)();

        ($this->detalle)($cita)
            ->assertJsonPath('no_show_deposit.outcome', 'kept')
            ->assertJsonPath('no_show_deposit.amount', 24);
    });

    it('con la regla apagada avisa que queda como saldo a favor', function () {
        $this->setRules($this->co->tenant, ['noshow.keep_deposit' => false]);
        $cita = ($this->reservarYPagar)();

        ($this->detalle)($cita)->assertJsonPath('no_show_deposit.outcome', 'credit');
    });

    it('con la regla apagada y «se le devuelve el dinero», avisa que queda por devolver', function () {
        $this->as($this->co->owner)->putJson('/api/tenant-settings', ['payment_rules' => [
            'require_deposit' => true, 'deposit_minutes' => 30, 'deposit_refund_hours' => 24, 'link_hours' => 24, 'deposit_on_cancel' => 'refund',
        ]])->assertOk();
        $this->setRules($this->co->tenant, ['noshow.keep_deposit' => false]);
        $cita = ($this->reservarYPagar)();

        ($this->detalle)($cita)->assertJsonPath('no_show_deposit.outcome', 'refund');
    });

    it('sin adelanto pagado no avisa nada', function () {
        $cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '12:00'))->assertCreated()->json();

        $this->as($this->co->owner)->getJson("/api/appointments/{$cita['id']}")->assertOk()->assertJsonPath('no_show_deposit', null);
    });

    it('el portal recibe si la empresa se queda con el adelanto y si reconoce por celular', function () {
        $this->as($this->clienta)->getJson('/api/portal/overview')->assertOk()
            ->assertJsonPath('policies.noshow_keep_deposit', true)
            ->assertJsonPath('policies.dedupe_clients', true);

        $this->setRules($this->co->tenant, ['noshow.keep_deposit' => false, 'booking.dedupe_clients' => false]);

        $this->as($this->clienta)->getJson('/api/portal/overview')->assertOk()
            ->assertJsonPath('policies.noshow_keep_deposit', false)
            ->assertJsonPath('policies.dedupe_clients', false);
    });

    it('la página pública de reservas también los recibe', function () {
        $slug = DB::table('tenants')->where('id', $this->co->tenant->id)->value('slug');
        $this->setRules($this->co->tenant, ['noshow.keep_deposit' => false, 'booking.dedupe_clients' => false]);

        $this->getJson("/api/public/booking/{$slug}")->assertOk()
            ->assertJsonPath('policies.noshow_keep_deposit', false)
            ->assertJsonPath('policies.dedupe_clients', false);
    });
});
