<?php

use App\Support\Assistant;
use App\Support\Assistant\FakeProvider;
use App\Support\CustomerTransfers;
use App\Support\Inbox\ChatDeposits;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

require_once __DIR__ . '/helpers.php';

const BD_PIXEL = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

beforeEach(function () {
    Http::preventStrayRequests();
    \Illuminate\Support\Facades\Storage::fake(\App\Support\Files::name());
    config(['services.assistant.provider' => 'fake']);
    FakeProvider::$answers = FakeProvider::$received = FakeProvider::$classified = [];
    FakeProvider::$category = '';
    $this->co = $this->company();
    $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Manicure');
    DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 60, 'online_booking' => true, 'requires_deposit' => true, 'deposit_type' => 'amount', 'deposit_value' => 20]);
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    DB::table('customers')->where('id', $this->clienta->id)->update(['phone' => '987654321']);
    bdWhatsApp($this, false);
    $this->setRules($this->co->tenant, ['assistant.enabled' => true]);
    CustomerTransfers::save($this->co->tenant->id, ['enabled' => true, 'yape_phone' => '999888777', 'accounts' => []]);
    DB::table('payment_qr_codes')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'method' => 'yape', 'holder' => 'Bella Estética SAC', 'image' => 'data:image/png;base64,' . BD_PIXEL]);
    \Tests\TestCase::forgetCaches();
    $this->mime = 'image/png';
    $this->file = base64_decode(BD_PIXEL);
    $this->audio = ['text' => 'Hola, ¿cuánto cuesta la manicure?'];
    $this->audioStatus = 200;
    Http::fake([
        'https://graph.facebook.com/*/messages' => fn () => Http::response(['messages' => [['id' => 'wamid.OUT' . Str::random(8)]]]),
        'https://graph.facebook.com/*' => fn () => Http::response(['url' => 'https://lookaside.fbsbx.com/archivo', 'mime_type' => $this->mime]),
        'https://lookaside.fbsbx.com/*' => fn () => Http::response($this->file, 200, ['Content-Type' => $this->mime]),
        'https://api.openai.com/v1/audio/transcriptions' => fn () => Http::response($this->audio, $this->audioStatus),
    ]);
    $this->hold = function (): object {
        FakeProvider::$answers[] = ['action' => 'book', 'booking' => ['service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'professional_id' => $this->ana->id, 'starts_at' => $this->at($this->co->tenant)], 'text' => 'Tu cita quedó reservada.'];
        bdInbound($this, 'Sí, resérvala');

        return DB::table('payment_links')->where('purpose', 'deposit')->first();
    };
    $this->said = fn () => (string) DB::table('whatsapp_messages')->where('by_assistant', true)->orderByDesc('created_at')->value('body');
    $this->voice = function () {
        $this->mime = 'audio/ogg; codecs=opus';

        return bdInbound($this, '', ['type' => 'audio', 'audio' => ['id' => 'aud1', 'mime_type' => $this->mime]]);
    };
});

afterEach(function () {
    FakeProvider::$answers = [];
    FakeProvider::$category = '';
});

describe('adelanto en el chat', function () {
    it('da monto, minutos, enlace y Yape con titular, y nunca dice «reservada»', function () {
        $link = ($this->hold)();
        $text = ($this->said)();
        expect($link->status)->toBe('pending')
            ->and($text)->toContain('20.00', 'minutos', $link->token, '999888777', 'Bella Estética SAC', 'captura')
            ->and(ChatDeposits::claims($text))->toBeFalse()
            ->and(DB::table('appointments')->count())->toBe(0);
    });

    it('si el modelo dice que quedó reservada o se olvida del enlace, el sistema lo corrige', function () {
        $link = ($this->hold)();
        FakeProvider::$answers = [['action' => 'reply', 'text' => '¡Listo! Tu cita quedó reservada para el lunes.']];
        bdInbound($this, 'Gracias');
        expect(($this->said)())->not->toContain('quedó reservada')->toContain($link->token);
        FakeProvider::$answers = [['action' => 'reply', 'text' => 'Puedes pagar el adelanto cuando gustes.']];
        bdInbound($this, '¿Cómo pago?');
        expect(($this->said)())->toContain('cuando gustes', $link->token)
            ->and(FakeProvider::$received[array_key_last(FakeProvider::$received)]['deposit'])->toContain('NO está reservado');
    });

    it('distingue afirmar de aclarar', function (string $text, bool $claims) {
        expect(ChatDeposits::claims($text))->toBe($claims);
    })->with([
        ['Tu cita quedó confirmada.', true], ['Ya te agendé tu manicure: está agendada.', true], ['Te esperamos el lunes', true], ['Listo, reservado para las 10', true],
        ['Tu cita todavía no está confirmada.', false], ['Para confirmarla, paga el adelanto.', false], ['¿Qué servicio buscas?', false], ['Aún no está reservada: falta el pago.', false],
    ]);

    it('la captura queda por revisar y nadie la aprueba solo', function () {
        $link = ($this->hold)();
        $row = bdInbound($this, '', ['type' => 'image', 'image' => ['id' => 'img1', 'mime_type' => 'image/png', 'caption' => 'Aquí está el yape']]);
        $voucher = DB::table('payment_vouchers')->where('payment_link_id', $link->id)->first();
        expect($voucher->status)->toBe('review')->and($voucher->method)->toBe('yape')
            ->and(DB::table('payment_links')->where('id', $link->id)->value('status'))->toBe('review')
            ->and(DB::table('appointments')->count())->toBe(0)->and(DB::table('payments')->count())->toBe(0)
            ->and(($this->said)())->toContain('todavía no está confirmada')
            ->and(DB::table('conversation_notes')->where('conversation_id', $row->id)->where('body', 'like', '%por revisar%')->exists())->toBeTrue();
        FakeProvider::$answers = [['action' => 'reply', 'text' => 'Pago aprobado, tu cita está confirmada.']];
        bdInbound($this, '¿Ya está?');
        expect(($this->said)())->toContain('se está revisando')->not->toContain('aprobado,');
    });

    it('sin adelanto pendiente, vencido o en PDF no se registra como pago', function () {
        bdInbound($this, '', ['type' => 'image', 'image' => ['id' => 'img1', 'mime_type' => 'image/png']]);
        $link = ($this->hold)();
        $this->mime = 'application/pdf';
        bdInbound($this, '', ['type' => 'document', 'document' => ['id' => 'doc1', 'mime_type' => 'application/pdf', 'filename' => 'pago.pdf']]);
        DB::table('payment_links')->where('id', $link->id)->update(['expires_at' => now()->subMinute()]);
        $this->mime = 'image/png';
        bdInbound($this, '', ['type' => 'image', 'image' => ['id' => 'img2', 'mime_type' => 'image/png']]);
        expect(DB::table('payment_vouchers')->count())->toBe(0);
    });

    it('una captura que no se puede leer pasa a una persona', function () {
        ($this->hold)();
        $this->file = 'esto no es una imagen';
        $row = bdInbound($this, '', ['type' => 'image', 'image' => ['id' => 'img1', 'mime_type' => 'image/png']]);
        expect($row->status)->toBe('needs_human')->and($row->handoff_reason)->toContain('captura')->and(DB::table('payment_vouchers')->count())->toBe(0);
    });
});

describe('audios de WhatsApp', function () {
    beforeEach(fn () => config(['services.assistant.transcribe_key' => 'clave-de-prueba']));

    it('pasa el audio a texto, la IA responde y se conserva el audio', function () {
        FakeProvider::$answers = [['action' => 'reply', 'text' => 'Cuesta S/ 80.']];
        $row = ($this->voice)();
        $message = DB::table('whatsapp_messages')->where('conversation_id', $row->id)->where('direction', 'in')->first();
        $sent = Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'transcriptions'))->first()[0];
        expect($message->body)->toBe('[Audio] Hola, ¿cuánto cuesta la manicure?')->and($message->media_path)->not->toBeNull()
            ->and(FakeProvider::$received[0]['text'])->toBe('Hola, ¿cuánto cuesta la manicure?')
            ->and(($this->said)())->toBe('Cuesta S/ 80.')
            ->and(collect($sent->data())->firstWhere('name', 'language')['contents'])->toBe('es');
    });

    it('sin clave, muy largo, con error o sin entenderse pasa a una persona y la IA no responde', function (Closure $given) {
        $given->call($this);
        $row = ($this->voice)();
        expect($row->status)->toBe('needs_human')->and($row->handoff_reason)->toContain('audio')
            ->and(FakeProvider::$received)->toBe([])->and(($this->said)())->toBe(Assistant::HANDOFF_TEXT);
    })->with([
        'sin clave'        => [function () { config(['services.assistant.transcribe_key' => null]); }],
        'más de 4 MB'      => [function () { $this->file = str_repeat('x', 4 * 1024 * 1024 + 1); }],
        'más de 2,000'     => [function () { $this->audio = ['text' => str_repeat('hola ', 401)]; }],
        'no se entiende'   => [function () { $this->audio = ['text' => ' … ']; }],
        'error de OpenAI'  => [function () { $this->audioStatus = 500; }],
    ]);

    it('usa primero la clave de OpenAI del negocio y no gasta si la IA está apagada', function () {
        DB::table('tenant_integrations')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'kind' => 'ai', 'provider' => 'openai', 'mode' => 'production', 'status' => 'active', 'credentials' => Crypt::encryptString(json_encode(['api_key' => 'clave-del-negocio'])), 'settings' => '{}']);
        expect(\App\Support\Inbox\Transcriber::key($this->co->tenant))->toBe('clave-del-negocio');
        $this->setRules($this->co->tenant, ['assistant.enabled' => false]);
        $row = ($this->voice)();
        expect($row->status)->toBe('open')->and(Http::recorded(fn ($r) => str_contains($r->url(), 'openai')))->toHaveCount(0);
    });
});

describe('categoría sugerida por la IA', function () {
    it('solo propone una que existe, como sugerida, en el primer mensaje', function () {
        FakeProvider::$category = '2';
        $row = bdInbound($this, '¿Cuánto cuesta?');
        expect($row->category_id)->toBe(bdCategory($this, 'Pregunta precio'))->and($row->category_suggested)->toBeTrue();
        bdInbound($this, 'Otra cosa');
        expect(FakeProvider::$classified)->toHaveCount(1)->and(FakeProvider::$classified[0]['instructions'])->toContain('5. Después de atención');
        foreach (['9', '0', 'Reclamo', 'La 2 o la 3', ''] as $i => $answer) {
            FakeProvider::$category = $answer;
            expect(bdInbound($this, 'Hola', [], "5194444440{$i}")->category_id)->toBeNull();
        }
    });

    it('un reclamo pasa a una persona y la IA deja de responder', function () {
        FakeProvider::$category = '4';
        $row = bdInbound($this, 'Me dejaron mal las uñas');
        expect($row->status)->toBe('needs_human')->and(FakeProvider::$received)->toBe([])->and(($this->said)())->toBe(Assistant::HANDOFF_TEXT);
        bdInbound($this, '¿Hola?');
        expect(FakeProvider::$received)->toBe([]);
        bdAs($this, $this->co->owner)->postJson("/api/whatsapp/conversations/{$row->id}/assistant")->assertUnprocessable();
        bdAs($this, $this->co->owner)->putJson("/api/whatsapp/conversations/{$row->id}", ['category_id' => null])->assertOk();
        bdAs($this, $this->co->owner)->postJson("/api/whatsapp/conversations/{$row->id}/assistant")->assertOk()->assertJsonPath('conversation.status', 'open');
    });

    it('sin la IA encendida queda sin categoría', function () {
        $this->setRules($this->co->tenant, ['assistant.enabled' => false]);
        FakeProvider::$category = '2';
        expect(bdInbound($this, '¿Cuánto cuesta?')->category_id)->toBeNull()->and(FakeProvider::$classified)->toBe([]);
    });
});
