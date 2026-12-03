<?php

use App\Support\AppointmentFlow;
use App\Support\RuleCatalog;
use Illuminate\Support\Facades\DB;

describe('reglas del kit con su nombre', function () {
    it('el catálogo tiene las 80 reglas del kit con sus claves, más las propias', function () {
        $file = base_path('../../Correcciones/AGENDA360_entrega_programadores_v1.4/AGENDA360_kit_desarrollo_v1.4/database/catalogos/reglas.json');
        $kit = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];

        if ($kit === []) {
            expect(RuleCatalog::RULES)->toHaveCount(80 + count(RuleCatalog::OWN));

            return;
        }

        expect(array_values(array_diff(array_keys(RuleCatalog::RULES), RuleCatalog::OWN)))->toEqualCanonicalizing(array_column($kit, 'key'));
    });

    it('lista todas las reglas con su valor de fábrica', function () {
        $co = $this->company();

        $rules = collect($this->as($co->owner)->getJson('/api/settings/rules')->assertOk()->json('rules'))->keyBy('key');

        expect($rules)->toHaveCount(80 + count(RuleCatalog::OWN))
            ->and($rules['booking.dedupe_clients']['value'])->toBeTrue()
            ->and($rules['booking.dedupe_clients']['changed'])->toBeFalse()
            ->and($rules['reminders.hours_before']['options'])->not->toBeEmpty()
            ->and($rules['loyalty.enabled']['stored_as'])->toBe('loyalty.points_enabled')
            ->and($rules['security.lock_attempts']['admin_only'])->toBeTrue();
    });

    it('guarda una regla nueva, la valida y queda en la auditoría', function () {
        $co = $this->company();

        $this->as($co->owner)->putJson('/api/settings/rules/packages.allow_overdraw', ['value' => 'quizás'])->assertStatus(422);
        $this->as($co->owner)->putJson('/api/settings/rules/booking.deposit_percent', ['value' => 150])->assertStatus(422);
        $this->as($co->owner)->putJson('/api/settings/rules/booking.deposit_percent', ['value' => 40])->assertOk()->assertJsonPath('rule.value', 40)->assertJsonPath('rule.changed', true);

        expect(AppointmentFlow::rule($co->tenant->fresh(), 'booking.deposit_percent'))->toBe(40);

        $event = DB::table('audit_events')->where('tenant_id', $co->tenant->id)->where('action', 'settings.changed')->latest('created_at')->first();
        expect($event)->not->toBeNull()
            ->and((string) $event->entity_label)->toBe('Regla del negocio')->and((string) $event->after_data)->toContain('Porcentaje de adelanto');
    });

    it('una regla con otro nombre se guarda en la clave de siempre', function () {
        $co = $this->company();

        $this->as($co->owner)->putJson('/api/settings/rules/loyalty.min_redeem', ['value' => 150])->assertOk();
        $this->as($co->owner)->putJson('/api/settings/rules/loyalty.points_per_sol', ['value' => 0.5])->assertOk();
        $this->as($co->owner)->putJson('/api/settings/rules/loyalty.expiry_months', ['value' => 24])->assertOk()->assertJsonPath('rule.value', 24);

        $tenant = $co->tenant->fresh();
        expect(AppointmentFlow::rule($tenant, 'loyalty.min_redeem_points'))->toBe(150)
            ->and((float) AppointmentFlow::rule($tenant, 'loyalty.amount_per_point'))->toBe(2.0)
            ->and(AppointmentFlow::rule($tenant, 'loyalty.points_validity_days'))->toBe(730);
    });

    it('los recordatorios se cambian desde la regla del kit', function () {
        $co = $this->company();

        $this->as($co->owner)->putJson('/api/settings/rules/reminders.hours_before', ['value' => 7])->assertStatus(422);
        $this->as($co->owner)->putJson('/api/settings/rules/reminders.hours_before', ['value' => 48])->assertOk()->assertJsonPath('rule.value', 48);
        $this->as($co->owner)->putJson('/api/settings/rules/reminders.second', ['value' => true])->assertOk();

        $row = DB::table('message_settings')->where('tenant_id', $co->tenant->id)->where('kind', 'reminder')->first();
        $options = json_decode((string) $row->options, true);
        expect($options['hours'])->toBe(48)->and($options['second'])->toBeTrue();
    });

    it('los dependientes se encienden con la regla y restablecer vuelve al valor de fábrica', function () {
        $co = $this->company();

        $this->as($co->owner)->putJson('/api/settings/rules/dependents.enabled', ['value' => true])->assertOk();
        expect($co->tenant->fresh()->dependents()['enabled'])->toBeTrue();

        $this->as($co->owner)->postJson('/api/settings/rules/dependents.enabled/reset')->assertOk()->assertJsonPath('rule.changed', false);
        expect($co->tenant->fresh()->dependents()['enabled'])->toBeFalse();
    });

    it('una regla que no existe responde 404 y sin permiso no se edita', function () {
        $co = $this->company();

        $this->as($co->owner)->putJson('/api/settings/rules/no.existe', ['value' => 1])->assertStatus(404);

        $reception = $this->staff($co, 'reception');
        $this->as($reception)->putJson('/api/settings/rules/booking.deposit_percent', ['value' => 10])->assertStatus(403);
    });

    it('apagar los controles y el bloqueo clínico cambia el funcionamiento', function () {
        $co = $this->company(['rules' => ['ai.clinical_block' => false]]);

        expect(\App\Support\Assistant::clinicalWord($co->tenant->fresh(), 'tengo fiebre'))->toBeNull();

        $this->setRules($co->tenant, ['ai.clinical_block' => true]);
        expect(\App\Support\Assistant::clinicalWord($co->tenant->fresh(), 'tengo fiebre'))->toBe('fiebre');
    });
});

describe('auditoría con filtros por entidad y acción', function () {
    it('filtra por entidad y por acción y devuelve las listas para elegir', function () {
        $co = $this->company();
        $this->as($co->owner)->putJson('/api/settings/rules/booking.deposit_percent', ['value' => 45])->assertOk();
        $this->as($co->owner)->postJson('/api/customers', ['first_name' => 'Ana', 'last_name' => 'Ríos', 'phone' => '987654321', 'document_type' => 'dni', 'document_number' => '45678912']);

        $all = $this->as($co->owner)->getJson('/api/audit')->assertOk();
        expect(collect($all->json('entities'))->pluck('value'))->toContain('settings')
            ->and(collect($all->json('actions'))->pluck('value'))->toContain('settings.changed');

        $only = $this->as($co->owner)->getJson('/api/audit?entity=settings')->assertOk()->json('events');
        expect($only)->not->toBeEmpty()
            ->and(collect($only)->pluck('entity_type')->unique()->values()->all())->toBe(['settings']);

        $byAction = $this->as($co->owner)->getJson('/api/audit?action=settings.changed')->assertOk()->json('events');
        expect(collect($byAction)->pluck('action')->unique()->values()->all())->toBe(['settings.changed']);

        $none = $this->as($co->owner)->getJson('/api/audit?action=no.existe')->assertOk()->json('events');
        expect($none)->toBe([]);
    });
});
