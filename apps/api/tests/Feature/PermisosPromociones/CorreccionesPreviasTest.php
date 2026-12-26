<?php

use App\Http\Controllers\Api\MessageController;
use App\Support\CustomerRecords;
use App\Support\TenantHealth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

function mensajeDe(string $tenantId, string $estado, ?string $cuando = null): void
{
    DB::table('messages')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'channel' => 'email', 'kind' => 'reminder', 'status' => $estado,
        'body' => 'Hola', 'created_at' => $cuando ?? now(), 'updated_at' => now(),
    ]);
}

describe('señal «Mensajes que fallaron»', function () {
    beforeEach(function () {
        $this->co = $this->company();
        $this->salud = fn () => collect(TenantHealth::report()['rows'])->firstWhere('id', $this->co->tenant->id);
    });

    it('un envío fallido o no enviado sube el riesgo; uno enviado o antiguo no', function (string $estado, ?int $dias, bool $senal) {
        $antes = ($this->salud)();
        mensajeDe($this->co->tenant->id, $estado, $dias ? now()->subDays($dias)->toIso8601String() : null);
        $despues = ($this->salud)();

        expect(collect($despues['signals'])->contains('key', 'failed'))->toBe($senal)
            ->and($despues['score'] - $antes['score'])->toBe($senal ? 5 : 0);
    })->with([
        'falló'      => ['failed', null, true],
        'no enviado' => ['not_sent', null, true],
        'enviado'    => ['sent', null, false],
        'antiguo'    => ['failed', 40, false],
    ]);
});

describe('correcciones previas', function () {
    it('una reserva por chat con adelanto dice que el horario está apartado, el monto, los minutos y el enlace', function (string $respuesta) {
        $co = $this->company();
        $servicio = $this->servicePriced($co->tenant, 80, 'Tinte');
        DB::table('services')->where('id', $servicio->id)->update(['duration_minutes' => 60, 'online_booking' => true, 'requires_deposit' => true, 'deposit_type' => 'amount', 'deposit_value' => 30]);
        $ana = $this->professional($co, 'Ana Torres');
        $clienta = $this->customer($co->tenant, 'Lucía', 'Paredes');
        DB::table('customers')->where('id', $clienta->id)->update(['phone' => '987654321']);
        $dia = $this->workday($co->tenant)->format('Y-m-d');
        DB::table('tenant_integrations')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $co->tenant->id, 'kind' => 'payments', 'provider' => 'simulated', 'mode' => 'simulated',
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('tenant_integrations')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $co->tenant->id, 'kind' => 'ai', 'provider' => 'anthropic', 'mode' => 'production', 'status' => 'active',
            'credentials' => Crypt::encryptString(json_encode(['api_key' => 'sk-ant-prueba'])), 'settings' => json_encode(['model' => null]),
        ]);
        $this->as($co->owner)->putJson('/api/messaging/whatsapp', ['provider' => 'simulated'])->assertOk();
        $this->setRules($co->tenant, ['assistant.enabled' => true, 'booking.require_deposit' => true, 'booking.deposit_minutes' => 25]);

        $resultado = null;
        Http::fake(['https://api.anthropic.com/*' => function ($request) use ($servicio, $co, $ana, $dia, $respuesta, &$resultado) {
            $mensajes = $request->data()['messages'];
            $ultimo = end($mensajes);
            $responde = fn (array $contenido, string $fin) => Http::response(['id' => 'msg', 'type' => 'message', 'role' => 'assistant', 'model' => 'x', 'content' => $contenido, 'stop_reason' => $fin]);

            if (is_array($ultimo['content']) && ($ultimo['content'][0]['type'] ?? null) === 'tool_result') {
                $resultado = json_decode($ultimo['content'][0]['content'], true);

                return $responde([['type' => 'text', 'text' => $respuesta]], 'end_turn');
            }

            return $responde([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'reservar_cita', 'input' => [
                'service_id' => $servicio->id, 'branch_id' => $co->branch->id, 'professional_id' => $ana->id, 'starts_at' => "{$dia}T10:00",
            ]]], 'tool_use');
        }]);

        $payload = json_encode(['entry' => [['changes' => [['value' => [
            'contacts' => [['wa_id' => '51987654321', 'profile' => ['name' => 'Lucía']]],
            'messages' => [['from' => '51987654321', 'id' => 'wamid.' . Str::random(10), 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Sí, a las 10']]],
        ]]]]]]);
        $this->call('POST', "/api/webhooks/whatsapp/{$co->tenant->id}", [], [], [], ['CONTENT_TYPE' => 'application/json'], $payload)->assertOk();

        $enlace = DB::table('payment_links')->where('tenant_id', $co->tenant->id)->first();
        $texto = (string) DB::table('whatsapp_messages')->where('by_assistant', true)->value('body');

        expect($resultado['reservada'])->toBeFalse()
            ->and(DB::table('appointments')->where('customer_id', $clienta->id)->exists())->toBeFalse()
            ->and($texto)->toContain('apartado')->toContain('todavía no está confirmada')->toContain('30.00')->toContain('25 minutos')->toContain($enlace->token)
            ->not->toContain('quedó reservada')
            ->and(DB::table('assistant_logs')->pluck('reason')->implode(' '))->toContain('Apartó el horario')->not->toContain('Reservó la cita');
    })->with(['dice que quedó reservada' => 'Listo, tu cita quedó reservada.', 'no manda el enlace' => 'Paga el adelanto y listo.']);

    it('se pueden borrar los datos personales de dos clientes del mismo negocio', function () {
        $co = $this->company();

        foreach (['987654321', '987654322'] as $celular) {
            $cliente = $this->customer($co->tenant, 'Cliente', $celular);
            DB::table('customers')->where('id', $cliente->id)->update(['phone' => $celular]);
            DB::table('whatsapp_conversations')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $co->tenant->id, 'customer_id' => $cliente->id, 'phone' => '51' . $celular, 'contact_name' => 'Cliente']);
            $this->as($co->owner);
            CustomerRecords::anonymize($cliente->refresh());
        }

        expect(DB::table('whatsapp_conversations')->where('tenant_id', $co->tenant->id)->pluck('phone')->all())->toBe([null, null]);
    });

    it('las pantallas de Clases y Cola sin cita llevan el nombre CitasPro360', function (string $pantalla) {
        expect(file_get_contents(base_path("../web/src/app/(frontend)/(dashboard)/{$pantalla}/page.tsx")))
            ->toContain('| CitasPro360')->not->toContain('Agenda 360');
    })->with(['classes', 'walkin']);

    it('npm run dev atiende las mismas colas que usa el sistema', function () {
        $script = json_decode(file_get_contents(base_path('../../package.json')), true)['scripts']['dev:queue'];
        preg_match('/--queue=(\S+)/', $script, $m);
        $colas = explode(',', $m[1]);

        expect($colas[0])->toBe(\App\Support\Queues::HIGH)
            ->and(collect($colas)->sort()->values()->all())->toBe(collect(array_keys(\App\Support\Queues::NAMES))->sort()->values()->all());
    });

    it('las pruebas fijan WHATSAPP_SIMULATE y no lo heredan del entorno', function () {
        expect(file_get_contents(base_path('phpunit.xml')))->toMatch('/name="WHATSAPP_SIMULATE"\s+value="/');
    });
});
