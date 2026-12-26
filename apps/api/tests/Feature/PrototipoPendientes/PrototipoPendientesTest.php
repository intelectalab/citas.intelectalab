<?php

use App\Support\Automations;
use App\Support\Campaigns;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function hEmailSimulado(object $co): void
{
    DB::table('tenant_integrations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $co->tenant->id, 'kind' => 'email', 'provider' => 'simulated', 'mode' => 'simulated',
        'settings' => json_encode(['from_address' => 'hola@empresa.test', 'from_name' => 'Empresa']), 'status' => 'active',
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

function hWhatsAppSimulado(object $co): void
{
    DB::table('tenant_integrations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $co->tenant->id, 'kind' => 'whatsapp', 'provider' => 'simulated', 'mode' => 'simulated',
        'settings' => json_encode(['templates' => ['automation' => ['name' => 'aviso_cliente', 'language' => 'es']]]), 'status' => 'active',
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

describe('peso de la mascota en la cita', function () {
    it('el detalle de la cita muestra especie, raza y peso de la mascota', function () {
        $co = $this->company(['business' => 'vet', 'modules_off' => []]);
        $servicio = $this->servicePriced($co->tenant, 100, 'Consulta general');
        $vet = $this->professional($co, 'Rosa Vet');
        $ana = $this->customer($co->tenant, 'Ana', 'Torres');

        $toby = $this->as($co->owner)->postJson("/api/customers/{$ana->id}/dependents", [
            'name' => 'Toby', 'species' => 'Perro', 'breed' => 'Beagle', 'weight_kg' => 12.4,
        ])->assertCreated()->json('id');

        $cita = $this->book($co, $ana, $servicio, $vet, $this->at($co->tenant, '10:00'), ['customer_dependent_id' => $toby])->assertCreated()->json('id');

        $this->as($co->owner)->getJson("/api/appointments/{$cita}")->assertOk()
            ->assertJsonPath('dependent_detail.species', 'Perro')
            ->assertJsonPath('dependent_detail.breed', 'Beagle')
            ->assertJsonPath('dependent_detail.weight', '12.4 kg');
    });
});

describe('usar el paquete sin sesiones', function () {
    beforeEach(function () {
        $this->co = $this->company();
        $this->servicio = $this->servicePriced($this->co->tenant, 50, 'Masaje de prueba');
        $this->clienta = $this->customer($this->co->tenant);

        $plan = $this->as($this->co->owner)->postJson('/api/package-plans', [
            'name' => 'Un masaje', 'price' => 50, 'validity_days' => 90,
            'booking_mode' => 'free', 'frequency' => 'weekly', 'professional_mode' => 'any',
            'late_policy' => 'lose', 'refund_policy' => 'unused_normal',
            'items' => [['service_id' => $this->servicio->id, 'sessions' => 1]],
        ])->assertCreated()->json();

        $venta = $this->sell($this->co, [['type' => 'package', 'id' => $plan['id']]], ['customer_id' => $this->clienta->id]);
        $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => $venta['total']])->assertOk();
        $this->paquete = DB::table('customer_packages')->where('sale_id', $venta['id'])->first();
        $this->usar = fn () => $this->as($this->co->owner)->postJson("/api/packages/{$this->paquete->id}/usages", ['service_id' => $this->servicio->id, 'note' => 'Sesión registrada a mano']);
    });

    it('apagado (de fábrica): cuando se acaba, no deja usarlo', function () {
        ($this->usar)()->assertSuccessful();
        ($this->usar)()->assertStatus(422);

        expect($this->as($this->co->owner)->getJson('/api/packages')->json('allow_overdraw'))->toBeFalse();
    });

    it('encendido desde la página de paquetes: deja usarlo y anota la sesión sin saldo', function () {
        $this->as($this->co->owner)->putJson('/api/packages/rules', ['allow_overdraw' => true])->assertOk()->assertJsonPath('allow_overdraw', true);

        ($this->usar)()->assertSuccessful();
        ($this->usar)()->assertSuccessful()->assertJsonPath('sessions_owed', 1)->assertJsonPath('allow_overdraw', true);

        expect((int) DB::table('customer_package_items')->where('customer_package_id', $this->paquete->id)->value('sessions_used'))->toBe(2)
            ->and(DB::table('customer_packages')->where('id', $this->paquete->id)->value('status'))->toBe('consumed')
            ->and(DB::table('audit_events')->where('tenant_id', $this->co->tenant->id)->where('action', 'settings.changed')->exists())->toBeTrue();
    });

    it('el paquete agotado se ofrece al agendar solo si la regla está encendida', function () {
        ($this->usar)()->assertSuccessful();

        expect(\App\Support\Packages::usable($this->co->tenant->id, $this->clienta->id, $this->servicio->id))->toBe([]);

        $this->setRules($this->co->tenant, ['packages.allow_overdraw' => true]);
        $ofrecidos = \App\Support\Packages::usable($this->co->tenant->id, $this->clienta->id, $this->servicio->id);

        expect($ofrecidos)->toHaveCount(1)->and($ofrecidos[0]['overdraw'])->toBeTrue();
    });

    it('solo quien cambia la configuración puede encender la regla', function () {
        $recepcion = $this->staff($this->co, 'reception');

        $this->as($recepcion)->putJson('/api/packages/rules', ['allow_overdraw' => true])->assertForbidden();
    });
});

describe('las 4 automatizaciones nuevas y WhatsApp', function () {
    beforeEach(function () {
        $this->co = $this->company(['modules_off' => []]);
        $this->travelTo(Carbon::parse('2026-11-20 10:30', 'America/Lima'));
        hEmailSimulado($this->co);
        $this->servicio = $this->servicePriced($this->co->tenant, 60, 'Servicio automático');
        $this->pro = $this->professional($this->co);

        $this->encender = function (string $key, array $datos = []) {
            $id = collect($this->as($this->co->owner)->getJson('/api/automations')->assertOk()->json('automations'))->firstWhere('key', $key)['id'];

            return $this->as($this->co->owner)->putJson("/api/automations/{$id}", ['active' => true] + $datos);
        };
        $this->clienta = function (string $nombre) {
            $c = $this->customer($this->co->tenant, $nombre, 'Automática');
            DB::table('customer_consents')->insert(['tenant_id' => $c->tenant_id, 'customer_id' => $c->id, 'channel' => 'email', 'granted' => true, 'granted_at' => now()]);

            return $c;
        };
        $this->mensajes = fn (object $c, ?string $canal = null) => DB::table('messages')->where('tenant_id', $this->co->tenant->id)->where('kind', 'automation')->where('customer_id', $c->id)
            ->when($canal, fn ($q) => $q->where('channel', $canal))->count();
    });

    it('la lista trae las 9 automatizaciones, con su canal y su condición', function () {
        $lista = collect($this->as($this->co->owner)->getJson('/api/automations')->assertOk()->json('automations'))->keyBy('key');

        expect($lista->keys()->all())->toContain('appointment_cancelled', 'package_low', 'membership_expiring', 'vip')
            ->and($lista)->toHaveCount(9)
            ->and($lista['package_low']['condition'])->toBe(1)
            ->and($lista['membership_expiring']['condition'])->toBe(7)
            ->and($lista['vip']['channel'])->toBe('email');
    });

    it('cita cancelada: escribe una hora después, salvo que ya tenga otra cita', function () {
        ($this->encender)('appointment_cancelled')->assertOk();
        $cancela = ($this->clienta)('Cancela');
        $reprograma = ($this->clienta)('Reprograma');

        $c1 = $this->book($this->co, $cancela, $this->servicio, $this->pro, $this->at($this->co->tenant, '10:00', 4))->assertCreated()->json('id');
        $c2 = $this->book($this->co, $reprograma, $this->servicio, $this->pro, $this->at($this->co->tenant, '12:00', 4))->assertCreated()->json('id');
        $this->book($this->co, $reprograma, $this->servicio, $this->pro, $this->at($this->co->tenant, '15:00', 6))->assertCreated();

        foreach ([$c1, $c2] as $cita) {
            $this->as($this->co->owner)->postJson("/api/appointments/{$cita}/status", ['status' => 'cancelled', 'reason' => 'Viaje'])->assertSuccessful();
        }

        Automations::run($this->co->tenant, true);
        expect(($this->mensajes)($cancela))->toBe(0);

        $this->travelTo(now()->addMinutes(65));
        Automations::run($this->co->tenant, true);

        expect(($this->mensajes)($cancela))->toBe(1)->and(($this->mensajes)($reprograma))->toBe(0);
    });

    it('paquete por acabarse: escribe cuando le queda la sesión que se eligió', function () {
        ($this->encender)('package_low', ['condition' => 1])->assertOk();
        $clienta = ($this->clienta)('Paquete');
        $plan = $this->as($this->co->owner)->postJson('/api/package-plans', [
            'name' => 'Tres sesiones', 'price' => 150, 'validity_days' => 90,
            'booking_mode' => 'free', 'frequency' => 'weekly', 'professional_mode' => 'any',
            'late_policy' => 'lose', 'refund_policy' => 'unused_normal',
            'items' => [['service_id' => $this->servicio->id, 'sessions' => 3]],
        ])->assertCreated()->json();
        $venta = $this->sell($this->co, [['type' => 'package', 'id' => $plan['id']]], ['customer_id' => $clienta->id]);
        $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => $venta['total']])->assertOk();
        $paquete = DB::table('customer_packages')->where('sale_id', $venta['id'])->first();
        $usar = fn () => $this->as($this->co->owner)->postJson("/api/packages/{$paquete->id}/usages", ['service_id' => $this->servicio->id, 'note' => 'Sesión registrada a mano'])->assertSuccessful();

        $usar();
        Automations::run($this->co->tenant, true);
        expect(($this->mensajes)($clienta))->toBe(0);

        $usar();
        Automations::run($this->co->tenant, true);
        expect(($this->mensajes)($clienta))->toBe(1);
    });

    it('membresía por vencer: escribe a la hora elegida a quien vence dentro de los días, no a quien se renueva sola', function () {
        ($this->encender)('membership_expiring', ['condition' => 5, 'send_time' => '09:00'])->assertOk();
        $vence = ($this->clienta)('Vence');
        $sola = ($this->clienta)('Automática');
        $lejos = ($this->clienta)('Lejos');
        $plan = (string) Str::uuid();
        DB::table('membership_plans')->insert(['id' => $plan, 'tenant_id' => $this->co->tenant->id, 'name' => 'Mensual', 'price' => 100, 'created_at' => now(), 'updated_at' => now()]);

        foreach ([[$vence, 3, false], [$sola, 3, true], [$lejos, 20, false]] as [$c, $dias, $renueva]) {
            DB::table('memberships')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'membership_plan_id' => $plan, 'customer_id' => $c->id,
                'status' => 'active', 'starts_at' => now()->subDays(25)->toDateString(), 'ends_at' => now()->addDays($dias)->toDateString(), 'auto_renew' => $renueva,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        Automations::run($this->co->tenant, true);

        expect(($this->mensajes)($vence))->toBe(1)->and(($this->mensajes)($sola))->toBe(0)->and(($this->mensajes)($lejos))->toBe(0);
    });

    it('llegó a VIP: escribe después de la compra que lo lleva al monto VIP, una sola vez', function () {
        $this->setRules($this->co->tenant, ['crm.vip_spend' => 100]);
        ($this->encender)('vip')->assertOk();
        $vip = ($this->clienta)('Vip');
        $poco = ($this->clienta)('Poco');
        $caro = $this->servicePriced($this->co->tenant, 120, 'Tratamiento completo');

        foreach ([[$vip, $caro], [$poco, $this->servicio]] as [$c, $s]) {
            $venta = $this->sell($this->co, [['type' => 'service', 'id' => $s->id]], ['customer_id' => $c->id]);
            $this->pay($this->co, $venta['id'], ['method' => 'card', 'amount' => $venta['total']])->assertOk();
        }

        Automations::run($this->co->tenant, true);
        $this->travelTo(now()->addDay());
        Automations::run($this->co->tenant, true);

        expect(($this->mensajes)($vip))->toBe(1)->and(($this->mensajes)($poco))->toBe(0);
    });

    it('por WhatsApp: sale por WhatsApp a quien tiene celular y lo aceptó; si no se puede, sale por correo', function () {
        hWhatsAppSimulado($this->co);
        ($this->encender)('appointment_cancelled', ['channel' => 'whatsapp', 'wa_template' => 'otro_horario'])->assertOk();

        $conCelular = ($this->clienta)('Celular');
        \App\Http\Controllers\Api\MessageController::saveConsents($this->co->tenant->id, $conCelular->id, ['marketing' => true], 'staff');
        DB::table('customers')->where('id', $conCelular->id)->update(['phone' => '987654321']);
        $sinCelular = ($this->clienta)('Correo');

        foreach ([$conCelular, $sinCelular] as $i => $c) {
            $cita = $this->book($this->co, $c, $this->servicio, $this->pro, $this->at($this->co->tenant, $i ? '12:00' : '10:00', 4))->assertCreated()->json('id');
            $this->as($this->co->owner)->postJson("/api/appointments/{$cita}/status", ['status' => 'cancelled', 'reason' => 'Viaje'])->assertSuccessful();
        }

        $this->travelTo(now()->addMinutes(65));
        Automations::run($this->co->tenant, true);

        expect(($this->mensajes)($conCelular, 'whatsapp'))->toBe(1)
            ->and(($this->mensajes)($conCelular, 'email'))->toBe(0)
            ->and(($this->mensajes)($sinCelular, 'email'))->toBe(1);
    });

    it('correo y WhatsApp: le llegan los dos', function () {
        hWhatsAppSimulado($this->co);
        ($this->encender)('appointment_cancelled', ['channel' => 'both', 'wa_template' => 'otro_horario'])->assertOk();
        $c = ($this->clienta)('Ambos');
        \App\Http\Controllers\Api\MessageController::saveConsents($this->co->tenant->id, $c->id, ['marketing' => true], 'staff');
        DB::table('customers')->where('id', $c->id)->update(['phone' => '987654322']);

        $cita = $this->book($this->co, $c, $this->servicio, $this->pro, $this->at($this->co->tenant, '10:00', 4))->assertCreated()->json('id');
        $this->as($this->co->owner)->postJson("/api/appointments/{$cita}/status", ['status' => 'cancelled', 'reason' => 'Viaje'])->assertSuccessful();
        $this->travelTo(now()->addMinutes(65));
        Automations::run($this->co->tenant, true);

        expect(($this->mensajes)($c, 'whatsapp'))->toBe(1)->and(($this->mensajes)($c, 'email'))->toBe(1);
    });

    it('no deja encender por WhatsApp sin WhatsApp ni correo', function () {
        DB::table('tenant_integrations')->where('tenant_id', $this->co->tenant->id)->delete();
        \Tests\TestCase::forgetCaches();

        ($this->encender)('vip', ['channel' => 'whatsapp'])->assertStatus(422)->assertJsonValidationErrors('active');
    });
});

describe('clics en los correos de campañas', function () {
    it('cambia los enlaces del correo por uno que cuenta el clic y lleva al mismo lugar', function () {
        $co = $this->company(['modules_off' => []]);
        $c = $this->customer($co->tenant);
        $campana = (string) Str::uuid();
        DB::table('marketing_campaigns')->insert([
            'id' => $campana, 'tenant_id' => $co->tenant->id, 'name' => 'Promo', 'channel' => 'email', 'status' => 'sent', 'sent_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $destinatario = (string) Str::uuid();
        DB::table('marketing_campaign_recipients')->insert(['id' => $destinatario, 'tenant_id' => $co->tenant->id, 'marketing_campaign_id' => $campana, 'customer_id' => $c->id, 'status' => 'sent']);

        $html = Campaigns::trackLinks('<p>Mira <a href="https://tienda.test/promo?x=1&amp;y=2">la promo</a> y <a href="mailto:a@b.test">escríbenos</a></p>', $destinatario);

        expect($html)->toContain('/api/promotions/click/' . $destinatario)->toContain('mailto:a@b.test')->not->toContain('href="https://tienda.test');

        preg_match('/href="([^"]+promotions\/click[^"]+)"/', $html, $m);
        $url = html_entity_decode($m[1]);
        $path = parse_url($url, PHP_URL_PATH) . '?' . parse_url($url, PHP_URL_QUERY);

        $this->get($path)->assertRedirect('https://tienda.test/promo?x=1&y=2');
        $this->get($path)->assertRedirect();

        $fila = DB::table('marketing_campaign_recipients')->where('id', $destinatario)->first();
        expect((int) $fila->clicks)->toBe(2)->and($fila->clicked_at)->not->toBeNull()
            ->and(Campaigns::results(DB::table('marketing_campaigns')->where('id', $campana)->first())['clicked'])->toBe(1);
    });

    it('un enlace cambiado a mano no redirige ni cuenta', function () {
        $destinatario = (string) Str::uuid();
        $url = Campaigns::clickUrl($destinatario, 'https://tienda.test/promo');
        $path = parse_url($url, PHP_URL_PATH) . '?' . str_replace('tienda.test', 'otro-sitio.test', parse_url($url, PHP_URL_QUERY));

        $this->get($path)->assertForbidden();
    });
});
