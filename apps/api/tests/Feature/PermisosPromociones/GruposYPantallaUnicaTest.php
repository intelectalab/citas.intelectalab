<?php

use App\Http\Controllers\Api\MessageController;
use App\Support\Automations;
use App\Support\Campaigns;
use App\Support\Messaging;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->tenant = $this->co->tenant;
    $this->travelTo(Carbon::parse('2026-11-20 10:30', 'America/Lima'));
    DB::table('tenant_integrations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'kind' => 'email', 'provider' => 'simulated', 'mode' => 'simulated',
        'settings' => json_encode(['from_address' => 'hola@empresa.test', 'from_name' => 'Empresa']), 'status' => 'active',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->panel = fn ($quien = null) => collect($this->as($quien ?? $this->co->owner)->getJson('/api/automations')->assertOk()->json('items'));
    $this->regla = fn (string $clave) => DB::table('automation_rules')->where('tenant_id', $this->tenant->id)->where('trigger_event', $clave)->first();
});

describe('grupos de clientes', function () {
    beforeEach(function () {
        $servicio = $this->servicePriced($this->tenant, 80, 'Corte');
        $ana = $this->professional($this->co, 'Ana Torres');
        $this->visita = function (object $cliente, int $dias, ?string $sede = null) use ($servicio, $ana) {
            $inicio = now()->subDays($dias);
            DB::table('appointments')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'branch_id' => $sede ?? $this->co->branch->id, 'customer_id' => $cliente->id,
                'professional_id' => $ana->id, 'service_id' => $servicio->id, 'code' => 'V-' . Str::random(8), 'status' => 'completed',
                'starts_at' => $inicio->toIso8601String(), 'ends_at' => $inicio->copy()->addHour()->toIso8601String(), 'price' => 80, 'source' => 'staff',
                'created_at' => $inicio->toIso8601String(), 'updated_at' => $inicio->toIso8601String(),
            ]);
        };
        $n = 0;
        $this->alta = function (?int $dias, array $permisos = [], ?string $sede = null) use (&$n) {
            $cliente = $this->customer($this->tenant, 'Cliente' . $n, 'Prueba');
            DB::table('customers')->where('id', $cliente->id)->update(['email' => "c{$n}@correo.test", 'phone' => '98765400' . $n++, 'birth_date' => '1990-11-05']);
            $dias === null || ($this->visita)($cliente, $dias, $sede);
            $permisos && MessageController::saveConsents($this->tenant->id, $cliente->id, $permisos, 'staff');

            return $cliente;
        };
    });

    it('cada pestaña cuenta lo mismo que la campaña, y la barra solo a quien dio permiso', function () {
        ($this->alta)(5, ['email' => true]);
        ($this->alta)(8);
        ($this->alta)(400, ['email' => true]);
        ($this->alta)(420, ['email' => false]);
        ($this->alta)(null, ['email' => true]);

        $grupos = collect($this->as($this->co->owner)->getJson('/api/customers/segments')->assertOk()->json('segments'))->pluck('count', 'key');
        expect($grupos['new'])->toBe(2)->and($grupos['inactive'])->toBe(2)->and($grupos['no_visits'])->toBe(1)->and($grupos['birthday_month'])->toBe(5);

        foreach ($grupos->except('debt') as $clave => $cantidad) {
            expect(Campaigns::audience($this->tenant, ['group' => $clave], false, 'both')['total'])->toBe($cantidad, $clave);
            $this->as($this->co->owner)->postJson('/api/campaigns/audience', ['group' => $clave, 'channel' => 'both'])->assertOk()->assertJsonPath('total', $cantidad);
            $this->as($this->co->owner)->getJson("/api/customers?segment={$clave}")->assertOk()->assertJsonPath('total', $cantidad);
        }

        $this->as($this->co->owner)->postJson('/api/campaigns/audience', ['group' => 'inactive', 'channel' => 'both'])->assertJsonPath('eligible', 1);
        $this->as($this->co->owner)->postJson('/api/campaigns/audience', ['group' => 'new', 'channel' => 'both'])->assertJsonPath('eligible', 1);
    });

    it('quien administra una sede solo cuenta a los suyos', function () {
        $otra = $this->branch($this->co);
        ($this->alta)(5, ['email' => true]);
        ($this->alta)(6, ['email' => true], $otra->id);
        $admin = $this->staff($this->co, 'manager', $otra);

        $this->as($admin)->postJson('/api/campaigns/audience', ['group' => 'new', 'channel' => 'both'])->assertOk()->assertJsonPath('total', 1)->assertJsonPath('eligible', 1);
    });
});

describe('pantalla única de automatizaciones', function () {
    it('junta avisos, encuesta, turno liberado y promociones con su origen', function () {
        $items = ($this->panel)();

        expect($items->where('origin', 'message')->pluck('trigger_event')->all())->toContain('reminder', 'appointment_released', 'waitlist_slot', 'package_low', 'package_expiring', 'membership_expiring')
            ->and($items->where('origin', 'survey')->pluck('name')->all())->toBe(['Pedir comentario'])
            ->and($items->where('origin', 'base'))->toHaveCount(7)
            ->and($items->countBy('trigger_event')->max())->toBe(1)
            ->and($items->pluck('id')->duplicates()->all())->toBe([])
            ->and($items->every(fn ($i) => isset($i['origin_label'], $i['type_label'], $i['sent_30_days'], $i['is_active'])))->toBeTrue();
    });

    it('el interruptor de un aviso conserva su texto y sus horas', function () {
        $this->as($this->co->owner)->putJson('/api/messaging/notices/reminder', ['enabled' => true, 'subject' => 'Te esperamos', 'body' => 'Hola [Nombre]', 'options' => ['hours' => 48, 'second' => true]])->assertOk();
        $this->as($this->co->owner)->putJson('/api/messaging/notices/reminder', ['enabled' => false])->assertOk();

        $aviso = Messaging::settings($this->tenant->id)['reminder'];
        expect($aviso['enabled'])->toBeFalse()->and($aviso['subject'])->toBe('Te esperamos')->and($aviso['body'])->toContain('Hola [Nombre]')
            ->and($aviso['options'])->toMatchArray(['hours' => 48, 'second' => true])
            ->and(($this->panel)()->firstWhere('trigger_event', 'reminder'))->toMatchArray(['is_active' => false, 'timing' => '48 horas antes y 2 horas antes']);
    });

    it('la encuesta se apaga y se enciende sin perder su configuración', function () {
        $this->as($this->co->owner)->putJson('/api/surveys/settings', ['enabled' => true, 'delay_hours' => 5, 'google_min' => 9, 'publish_reviews' => true, 'valid_days' => 10, 'google_url' => 'https://g.page/r/abc'])->assertOk();
        $this->as($this->co->owner)->putJson('/api/surveys/settings', ['enabled' => false])->assertOk()
            ->assertJsonPath('config.enabled', false)->assertJsonPath('config.delay_hours', 5)->assertJsonPath('config.google_url', 'https://g.page/r/abc');
    });

    it('paquete y membresía: encender una apaga la otra y nunca se muestran las dos', function (string $clave) {
        ($this->panel)();
        $id = ($this->regla)($clave)->id;
        $encendido = fn () => [Messaging::settings($this->tenant->id)[$clave]['enabled'], (bool) ($this->regla)($clave)->is_active];
        $origen = fn () => ($this->panel)()->where('trigger_event', $clave)->pluck('origin')->all();

        expect($encendido())->toBe([true, false])->and($origen())->toBe(['message']);

        $this->as($this->co->owner)->putJson("/api/automations/{$id}", ['active' => true])->assertOk()->assertJsonPath('message', fn ($m) => str_contains($m, 'dos mensajes'));
        expect($encendido())->toBe([false, true])->and($origen())->toBe(['base']);

        $this->as($this->co->owner)->putJson("/api/messaging/notices/{$clave}", ['enabled' => true])->assertOk();
        expect($encendido())->toBe([true, false])->and($origen())->toBe(['message']);
    })->with(['package_low', 'membership_expiring']);

    it('si las dos ya estaban encendidas de antes, solo sale el aviso', function () {
        ($this->panel)();
        DB::table('automation_rules')->where('tenant_id', $this->tenant->id)->whereIn('trigger_event', Automations::TWINS)->update(['is_active' => true, 'enabled_at' => now()->subDay()]);
        $cliente = $this->customer($this->tenant, 'Rosa', 'Prueba');
        MessageController::saveConsents($this->tenant->id, $cliente->id, ['email' => true], 'staff');
        $plan = (string) Str::uuid();
        DB::table('membership_plans')->insert(['id' => $plan, 'tenant_id' => $this->tenant->id, 'name' => 'Mensual', 'price' => 100]);
        DB::table('memberships')->insert([
            'membership_plan_id' => $plan, 'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'customer_id' => $cliente->id, 'branch_id' => $this->co->branch->id, 'code' => 'M-1', 'name' => 'Mensual',
            'status' => 'active', 'price' => 100, 'starts_at' => now()->subDays(27)->toDateString(), 'ends_at' => now()->addDays(3)->toDateString(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        Messaging::generate($this->tenant, true);
        Automations::runDue();

        expect(DB::table('messages')->where('customer_id', $cliente->id)->pluck('kind')->all())->toBe(['membership_expiring'])
            ->and(($this->panel)()->where('trigger_event', 'membership_expiring')->pluck('origin')->all())->toBe(['message']);
    });

    it('cuenta los mensajes de 30 días y las reservas que vinieron después', function () {
        $cliente = $this->customer($this->tenant, 'Rosa', 'Prueba');
        $servicio = $this->servicePriced($this->tenant, 80, 'Corte');
        $ana = $this->professional($this->co, 'Ana Torres');

        foreach ([[2, 'sent'], [3, 'failed'], [45, 'sent']] as [$dias, $estado]) {
            DB::table('messages')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'customer_id' => $cliente->id, 'channel' => 'email', 'kind' => 'waitlist_slot', 'status' => $estado, 'body' => 'Hola', 'created_at' => now()->subDays($dias), 'updated_at' => now()]);
        }

        $this->book($this->co, $cliente, $servicio, $ana, $this->at($this->tenant))->assertCreated();
        expect(($this->panel)()->firstWhere('trigger_event', 'waitlist_slot'))->toMatchArray(['sent_30_days' => 1, 'booked' => 1]);
    });

    it('quien solo puede ver no puede encender', function () {
        DB::table('role_permissions')->where('role_id', DB::table('roles')->where('tenant_id', $this->tenant->id)->where('slug', 'marketing')->value('id'))
            ->whereIn('permission_id', DB::table('permissions')->whereIn('name', ['automations.edit', 'settings.edit', 'surveys.edit'])->select('id'))->delete();
        $mira = $this->staff($this->co, 'marketing');

        expect(($this->panel)($mira)->pluck('can_edit')->unique()->all())->toBe([false]);
        $this->as($mira)->putJson('/api/messaging/notices/reminder', ['enabled' => false])->assertForbidden();
    });
});
