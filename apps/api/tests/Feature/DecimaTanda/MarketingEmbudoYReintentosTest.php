<?php

use App\Support\Automations;
use App\Support\Campaigns;
use App\Support\Messaging;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function dmCorreoSimulado(object $co): void
{
    DB::table('tenant_integrations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $co->tenant->id, 'kind' => 'email', 'provider' => 'simulated', 'mode' => 'simulated',
        'settings' => json_encode(['from_address' => 'hola@empresa.test', 'from_name' => 'Empresa']), 'status' => 'active',
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

function dmAcepta(object $customer): void
{
    DB::table('customer_consents')->insert([
        'tenant_id' => $customer->tenant_id, 'customer_id' => $customer->id, 'channel' => 'email', 'granted' => true, 'granted_at' => now(),
    ]);
}

function dmRuta(string $url): string
{
    return parse_url($url, PHP_URL_PATH) . '?' . parse_url($url, PHP_URL_QUERY);
}

describe('embudo de la campaña: entregados, abiertos, clics, compras e ingresos', function () {
    beforeEach(function () {
        $this->co = $this->company(['modules_off' => []]);
        $this->travelTo(Carbon::parse('2026-11-20 10:30', 'America/Lima'));
        dmCorreoSimulado($this->co);
    });

    it('cada correo lleva una imagen invisible que cuenta la apertura una sola vez', function () {
        $ana = $this->customer($this->co->tenant, 'Ana', 'Abre');
        dmAcepta($ana);

        $id = $this->as($this->co->owner)->postJson('/api/campaigns', [
            'name' => 'Promo de verano', 'group' => 'all', 'send' => 'now', 'subject' => 'Hola [Nombre]',
            'body' => '<p>Mira <a href="https://tienda.test/verano">la promo</a></p>',
        ])->assertCreated()->json('id');

        $fila = DB::table('marketing_campaign_recipients')->where('marketing_campaign_id', $id)->where('customer_id', $ana->id)->first();
        $cuerpo = DB::table('messages')->where('id', $fila->message_id)->value('body');

        expect($cuerpo)->toContain('/api/promotions/open/' . $fila->id)->toContain('/api/promotions/click/' . $fila->id);

        preg_match('/<img src="([^"]+promotions\/open[^"]+)"/', $cuerpo, $m);
        $ruta = dmRuta(html_entity_decode($m[1]));

        $this->get($ruta)->assertOk()->assertHeader('Content-Type', 'image/gif');
        $primera = DB::table('marketing_campaign_recipients')->where('id', $fila->id)->value('opened_at');
        expect($primera)->not->toBeNull();

        $this->travelTo(now()->addHour());
        $this->get($ruta)->assertOk();
        expect(DB::table('marketing_campaign_recipients')->where('id', $fila->id)->value('opened_at'))->toBe($primera);
    });

    it('una imagen con el enlace cambiado no cuenta', function () {
        $ruta = dmRuta(Campaigns::openUrl((string) Str::uuid()));

        $this->get(str_replace('signature=', 'signature=x', $ruta))->assertForbidden();
    });

    it('el embudo va de enviados a ingresos con lo que hizo cada cliente', function () {
        $ana = $this->customer($this->co->tenant, 'Ana', 'Compra');
        $beto = $this->customer($this->co->tenant, 'Beto', 'Rebota');
        $caro = $this->customer($this->co->tenant, 'Caro', 'Toca');
        foreach ([$ana, $beto, $caro] as $c) {
            dmAcepta($c);
        }

        $id = $this->as($this->co->owner)->postJson('/api/campaigns', [
            'name' => 'Promo', 'group' => 'all', 'send' => 'now', 'subject' => 'Hola', 'body' => '<p>Ven a vernos</p>',
        ])->assertCreated()->json('id');
        Messaging::process($this->co->tenant->id);

        $fila = fn (object $c) => DB::table('marketing_campaign_recipients')->where('marketing_campaign_id', $id)->where('customer_id', $c->id)->value('id');

        DB::table('email_suppressions')->insert([
            'tenant_id' => $this->co->tenant->id, 'email' => $beto->email, 'reason' => 'bounce', 'provider' => 'brevo',
            'created_at' => now()->addMinute(), 'updated_at' => now()->addMinute(),
        ]);
        Campaigns::registerOpen($fila($ana));
        Campaigns::registerClick($fila($caro));

        $this->travelTo(now()->addDay());
        $this->openCash($this->co);
        $servicio = $this->servicePriced($this->co->tenant, 80);
        $venta = $this->sell($this->co, [['type' => 'service', 'id' => $servicio->id]], ['customer_id' => $ana->id]);
        $this->pay($this->co, $venta['id'], ['method' => 'cash', 'amount' => (float) $venta['total']])->assertOk();

        $r = Campaigns::results(DB::table('marketing_campaigns')->where('id', $id)->first());

        expect($r['sent'])->toBe(3)
            ->and($r['reached'])->toBe(2)
            ->and($r['opened'])->toBe(2)
            ->and($r['clicked'])->toBe(1)
            ->and($r['buyers'])->toBe(1)
            ->and($r['revenue'])->toEqual((float) $venta['total']);

        $detalle = $this->as($this->co->owner)->getJson("/api/campaigns/{$id}")->assertOk()->json('results');
        expect($detalle['opened'])->toBe(2)->and($detalle['buyers'])->toBe(1)->and($detalle['reached'])->toBe(2);
    });
});

describe('reintentos de las automatizaciones en el historial', function () {
    beforeEach(function () {
        $this->co = $this->company(['modules_off' => []]);
        $this->travelTo(Carbon::parse('2026-11-20 10:30', 'America/Lima'));
        dmCorreoSimulado($this->co);

        $this->rosa = $this->customer($this->co->tenant, 'Rosa', 'Cumple');
        DB::table('customers')->where('id', $this->rosa->id)->update(['birth_date' => '1990-11-20']);
        dmAcepta($this->rosa);

        $regla = collect($this->as($this->co->owner)->getJson('/api/automations')->assertOk()->json('automations'))->firstWhere('key', 'birthday');
        $this->as($this->co->owner)->putJson("/api/automations/{$regla['id']}", ['active' => true])->assertOk();
        Automations::run($this->co->tenant, true);

        $this->mensaje = DB::table('automation_logs')->where('customer_id', $this->rosa->id)->value('message_id');
        $this->pantalla = fn () => $this->as($this->co->owner)->getJson('/api/automations')->assertOk()->json();
    });

    it('mientras el envío falla y se reintenta dice «Reintentando» con el intento', function () {
        DB::table('messages')->where('id', $this->mensaje)->update(['status' => 'queued', 'attempts' => 1, 'error' => 'El servidor de correo no respondió.']);

        $fila = ($this->pantalla)()['history'][0];

        expect($fila['result'])->toBe('retrying')
            ->and($fila['result_label'])->toBe('Reintentando')
            ->and($fila['reason'])->toContain('Intento 1 de 3')->toContain('no respondió');
    });

    it('si falla los 3 intentos queda «Con error» y suma en las tarjetas y en la tabla', function () {
        DB::table('messages')->where('id', $this->mensaje)->update(['status' => 'failed', 'attempts' => 3, 'error' => 'El servidor de correo rechazó el envío.']);

        $datos = ($this->pantalla)();
        $regla = collect($datos['automations'])->firstWhere('key', 'birthday');

        expect($datos['history'][0]['result'])->toBe('failed')
            ->and($datos['history'][0]['reason'])->toContain('rechazó')
            ->and($datos['month']['failed'])->toBe(1)
            ->and($regla['results']['failed_month'])->toBe(1);
    });

    it('si WhatsApp falla y sale por correo, cuenta como enviado y lo explica', function () {
        DB::table('messages')->where('id', $this->mensaje)->update(['channel' => 'whatsapp', 'status' => 'failed', 'attempts' => 3, 'error' => 'WhatsApp no respondió. Se envió por correo.']);

        $datos = ($this->pantalla)();

        expect($datos['history'][0]['result'])->toBe('sent')
            ->and($datos['history'][0]['reason'])->toContain('Se envió por correo')
            ->and($datos['month']['failed'])->toBe(0);
    });
});
