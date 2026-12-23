<?php

use App\Support\Loyalty;
use App\Support\RuleCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

describe('recepción y las sedes', function () {
    beforeEach(function () {
        $this->co = $this->company();
        $this->dos = $this->branch($this->co, 'Sede Miraflores');
        $this->recepcion = $this->staff($this->co, 'reception');

        $this->propia = $this->customer($this->co->tenant, 'Lucía', 'De Aquí');
        $this->otra = $this->customer($this->co->tenant, 'Marta', 'De Allá');
        $this->sinSede = $this->customer($this->co->tenant, 'Nora', 'Sin Sede');
        $this->conCita = $this->customer($this->co->tenant, 'Olga', 'Con Cita');

        DB::table('customers')->where('id', $this->propia->id)->update(['home_branch_id' => $this->co->branch->id]);
        DB::table('customers')->whereIn('id', [$this->otra->id, $this->conCita->id])->update(['home_branch_id' => $this->dos->id]);

        $servicio = $this->service($this->co->tenant);
        $pro = $this->professional($this->co, 'Ana Torres');
        $this->book($this->co, $this->conCita, $servicio, $pro, $this->at($this->co->tenant, '11:00'))->assertCreated();

        $this->ids = fn () => collect($this->as($this->recepcion)->getJson('/api/customers?per_page=100')->assertOk()->json('data'))->pluck('id')->all();
    });

    it('de fábrica recepción ve los clientes de todas las sedes', function () {
        expect(RuleCatalog::value($this->co->tenant, 'crm.branch_staff_all_customers'))->toBeTrue()
            ->and(($this->ids)())->toContain($this->propia->id, $this->otra->id, $this->sinSede->id, $this->conCita->id);
    });

    it('con la regla apagada ve su sede, los que no tienen sede y los que tienen citas en su sede', function () {
        $this->as($this->co->owner)->putJson('/api/settings/rules/crm.branch_staff_all_customers', ['value' => false])->assertOk();

        $ids = ($this->ids)();

        expect($ids)->toContain($this->propia->id, $this->sinSede->id, $this->conCita->id)
            ->and($ids)->not->toContain($this->otra->id);

        $this->as($this->recepcion)->getJson("/api/customers/{$this->otra->id}")->assertNotFound();
        $this->as($this->co->owner)->getJson("/api/customers/{$this->otra->id}")->assertOk();
    });

    it('con la regla apagada igual puede buscar a cualquiera para agendar', function () {
        $this->setRules($this->co->tenant, ['crm.branch_staff_all_customers' => false]);

        $ids = collect($this->as($this->recepcion)->getJson('/api/customers?pick=1&search=Marta')->assertOk()->json('data'))->pluck('id')->all();

        expect($ids)->toContain($this->otra->id);
    });
});

describe('campos de la reserva pública', function () {
    beforeEach(function () {
        $this->co = $this->company();
        $this->slug = DB::table('tenants')->where('id', $this->co->tenant->id)->value('slug');
        $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Manicure');
        DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 60, 'online_booking' => true, 'requires_deposit' => false]);
        $this->ana = $this->professional($this->co, 'Ana Torres');
        RateLimiter::clear('write|' . $this->slug . '|127.0.0.1');

        $this->reservar = fn (array $datos, string $hora = '10:00') => $this->postJson("/api/public/booking/{$this->slug}/appointments", $datos + [
            'service_id'      => $this->servicio->id,
            'branch_id'       => $this->co->branch->id,
            'professional_id' => $this->ana->id,
            'starts_at'       => $this->at($this->co->tenant, $hora),
            'accept_privacy'  => true,
            'request_key'     => (string) Str::uuid(),
        ]);
    });

    it('de fábrica basta con el nombre y el celular', function () {
        $policies = $this->getJson("/api/public/booking/{$this->slug}")->assertOk()->json('policies');

        expect($policies['ask_email'])->toBeFalse()
            ->and($policies['ask_document'])->toBeFalse()
            ->and($policies['heard_from_options'])->toContain('Instagram', 'Pasaba por aquí');

        $cita = ($this->reservar)(['first_name' => 'Rosa', 'phone' => '987 654 321'])->assertCreated()->json();

        $clienta = DB::table('customers')->where('id', DB::table('appointments')->where('id', $cita['id'])->value('customer_id'))->first();

        expect($clienta->first_name)->toBe('Rosa')
            ->and($clienta->last_name)->toBe('')
            ->and($clienta->email)->toBeNull()
            ->and($clienta->document_number)->toBeNull()
            ->and($cita['portal']['email'])->toBeNull()
            ->and($cita['portal']['first_access'])->toBeNull();
    });

    it('sin nombre o sin celular no reserva', function () {
        ($this->reservar)(['phone' => '987654321'])->assertStatus(422)->assertJsonValidationErrors('first_name');
        ($this->reservar)(['first_name' => 'Rosa'])->assertStatus(422)->assertJsonValidationErrors('phone');
    });

    it('con los interruptores encendidos pide correo y documento', function () {
        $this->as($this->co->owner)->putJson('/api/settings/rules/booking.ask_email', ['value' => true])->assertOk();
        $this->as($this->co->owner)->putJson('/api/settings/rules/booking.ask_document', ['value' => true])->assertOk();
        auth()->forgetGuards();

        ($this->reservar)(['first_name' => 'Rosa', 'phone' => '987654321'])->assertStatus(422)->assertJsonValidationErrors(['email', 'document_number']);
        ($this->reservar)(['first_name' => 'Rosa', 'phone' => '987654321', 'email' => 'rosa@cliente.test', 'document_number' => '45678912'])->assertCreated();
    });

    it('un cliente que vuelve sin documento ni correo se reconoce por el celular', function () {
        $primera = ($this->reservar)(['first_name' => 'Rosa', 'phone' => '987 654 321'])->assertCreated()->json();
        $segunda = ($this->reservar)(['first_name' => 'Rosa', 'phone' => '+51 987654321'], '15:00')->assertCreated()->json();

        $ids = DB::table('appointments')->whereIn('id', [$primera['id'], $segunda['id']])->pluck('customer_id')->unique();

        expect($ids)->toHaveCount(1)
            ->and($segunda['portal'])->toBe($primera['portal'])
            ->and(DB::table('appointments')->where('id', $segunda['id'])->value('notes'))->toBeNull();
    });

    it('guarda de dónde viene el cliente si lo elige y rechaza opciones que no están en la lista', function () {
        ($this->reservar)(['first_name' => 'Rosa', 'phone' => '987654321', 'heard_from' => 'Radio'])->assertStatus(422)->assertJsonValidationErrors('heard_from');

        $cita = ($this->reservar)(['first_name' => 'Rosa', 'phone' => '987654321', 'heard_from' => 'TikTok'])->assertCreated()->json();

        expect(DB::table('customers')->where('id', DB::table('appointments')->where('id', $cita['id'])->value('customer_id'))->value('heard_from'))->toBe('TikTok');
    });
});

describe('cómo nos conoció', function () {
    it('la lista viene de fábrica, se edita por empresa y se usa en la ficha y el filtro', function () {
        $co = $this->company();

        $this->as($co->owner)->getJson('/api/customers/heard-from')->assertOk()
            ->assertJsonPath('options', ['Instagram', 'Facebook', 'TikTok', 'Google', 'Referido', 'Pasaba por aquí', 'Otro']);

        $this->as($co->owner)->putJson('/api/settings/rules/crm.heard_from_options', ['value' => ['Instagram', 'instagram']])->assertStatus(422);
        $this->as($co->owner)->putJson('/api/settings/rules/crm.heard_from_options', ['value' => []])->assertStatus(422);
        $this->as($co->owner)->putJson('/api/settings/rules/crm.heard_from_options', ['value' => ['Instagram', ' Volante ', '']])->assertOk()
            ->assertJsonPath('rule.value', ['Instagram', 'Volante'])
            ->assertJsonPath('rule.changed', true);

        $this->as($co->owner)->postJson('/api/customers', ['first_name' => 'Eva', 'last_name' => 'Ríos', 'heard_from' => 'TikTok'])->assertStatus(422);
        $id = $this->as($co->owner)->postJson('/api/customers', ['first_name' => 'Eva', 'last_name' => 'Ríos', 'heard_from' => 'Volante'])->assertCreated()->json('customer.id');
        $this->customer($co->tenant, 'Otra', 'Persona');

        $this->as($co->owner)->getJson("/api/customers/{$id}")->assertOk()->assertJsonPath('customer.heard_from', 'Volante');

        $filtrados = collect($this->as($co->owner)->getJson('/api/customers?heard_from=Volante')->assertOk()->json('data'))->pluck('id')->all();
        expect($filtrados)->toBe([$id]);

        $this->as($co->owner)->putJson('/api/settings/rules/crm.heard_from_options', ['value' => ['Instagram']])->assertOk();
        $this->as($co->owner)->putJson("/api/customers/{$id}", ['first_name' => 'Eva María', 'heard_from' => 'Volante'])->assertOk();
    });
});

describe('niveles y bono de referido', function () {
    it('vienen con los valores de siempre y se cambian por empresa', function () {
        $co = $this->company();
        $rules = Loyalty::rules($co->tenant);

        expect($rules['tier_gold_from'])->toBe(3000.0)
            ->and($rules['tier_silver_from'])->toBe(1200.0)
            ->and($rules['referral_bonus'])->toBe(300)
            ->and(Loyalty::tierOf(1300, array_merge($rules, ['amount_per_point' => 1]))['key'])->toBe('silver');

        $this->as($co->owner)->putJson('/api/settings/rules/loyalty.tier_silver_from', ['value' => 3000])->assertStatus(422);
        $this->as($co->owner)->putJson('/api/settings/rules/loyalty.tier_gold_from', ['value' => 1000])->assertStatus(422);
        $this->as($co->owner)->putJson('/api/settings/rules/loyalty.tier_silver_from', ['value' => 500])->assertOk();
        $this->as($co->owner)->putJson('/api/settings/rules/loyalty.tier_gold_from', ['value' => 1000])->assertOk();
        $this->as($co->owner)->putJson('/api/settings/rules/loyalty.referral_bonus', ['value' => 150])->assertOk();

        $rules = Loyalty::rules($co->tenant->fresh(['settings']));

        expect(Loyalty::tierOf(1300, array_merge($rules, ['amount_per_point' => 1]))['key'])->toBe('gold')
            ->and(Loyalty::tierOf(600, array_merge($rules, ['amount_per_point' => 1]))['key'])->toBe('silver')
            ->and(Loyalty::tierOf(100, array_merge($rules, ['amount_per_point' => 1]))['key'])->toBe('bronze')
            ->and($rules['referral_bonus'])->toBe(150);

        $tiers = collect($this->as($co->owner)->getJson('/api/loyalty')->assertOk()->json('tiers'))->keyBy('key');
        expect((float) $tiers['gold']['from'])->toBe(1000.0)
            ->and((float) $tiers['silver']['from'])->toBe(500.0);
    });
});
