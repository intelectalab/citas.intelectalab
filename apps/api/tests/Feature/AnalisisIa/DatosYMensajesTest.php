<?php

use App\Support\Currency;
use App\Support\Messaging;
use App\Support\SafeUrl;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
});

it('convertir los precios dos veces seguidas no los multiplica dos veces', function () {
    $servicio = $this->servicePriced($this->co->tenant, 100, 'Corte');
    $this->as($this->co->owner)->putJson('/api/currency', ['code' => 'USD'])->assertOk();
    $datos = ['from' => 'PEN', 'rate' => 3.7, 'direction' => 'to_from', 'groups' => ['services']];

    $this->postJson('/api/currency/catalog', $datos)->assertOk();
    $this->postJson('/api/currency/catalog', $datos)->assertStatus(422);

    expect(money(DB::table('services')->where('id', $servicio->id)->value('price')))->toBe(27.03);
});

it('convertir registros que ya cambiaron de moneda no anota un cambio vacío', function () {
    expect(fn () => Currency::apply($this->co->tenant, 'convert', 'EUR', 'PEN', 4.0, null, null, $this->co->owner))->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class)
        ->and(DB::table('currency_changes')->where('tenant_id', $this->co->tenant->id)->count())->toBe(0);
});

it('un mensaje que se está enviando no lo toma otro proceso', function () {
    $id = (string) Str::uuid();
    DB::table('messages')->insert(['id' => $id, 'tenant_id' => $this->co->tenant->id, 'channel' => 'email', 'kind' => 'manual', 'to_address' => 'x@y.test', 'subject' => 'Hola', 'body' => 'Hola', 'status' => 'queued', 'created_at' => now(), 'updated_at' => now()]);
    $libres = null;
    DB::listen(function ($consulta) use (&$libres, $id) {
        if ($libres === null && str_starts_with($consulta->sql, 'update "messages"') && in_array($id, $consulta->bindings, true)) {
            $libres = -1;
            $libres = Messaging::due($this->co->tenant->id)->where('id', $id)->count();
        }
    });

    Messaging::process($this->co->tenant->id);

    expect($libres)->toBe(0)
        ->and(DB::table('messages')->where('id', $id)->value('status'))->not->toBe('queued')
        ->and(DB::table('messages')->where('id', $id)->value('scheduled_at'))->toBeNull();
});

it('un archivo de WhatsApp de tipo raro se descarga y no se abre como página', function () {
    Storage::fake('local');
    $conversacion = (string) Str::uuid();
    DB::table('whatsapp_conversations')->insert(['id' => $conversacion, 'tenant_id' => $this->co->tenant->id, 'phone' => '51987654321', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
    $archivo = function (string $mime) use ($conversacion) {
        $id = (string) Str::uuid();
        Storage::disk('local')->put("whatsapp/{$id}.bin", '<script>1</script>');
        DB::table('whatsapp_messages')->insert(['id' => $id, 'tenant_id' => $this->co->tenant->id, 'conversation_id' => $conversacion, 'direction' => 'in', 'type' => 'other', 'body' => 'x', 'status' => 'received', 'media_path' => "whatsapp/{$id}.bin", 'media_mime' => $mime, 'media_name' => 'x', 'created_at' => now()]);

        return $this->as($this->co->owner)->get("/api/whatsapp/messages/{$id}/media")->assertOk()->headers;
    };

    $raro = $archivo('text/html');
    expect($raro->get('Content-Type'))->toContain('application/octet-stream')->and($raro->get('Content-Disposition'))->toStartWith('attachment');
    $foto = $archivo('image/jpeg');
    expect($foto->get('Content-Type'))->toContain('image/jpeg')->and($foto->get('Content-Disposition'))->toStartWith('inline');
});

it('reconoce las direcciones internas', function (string $ip, bool $publica) {
    expect(SafeUrl::publicIp($ip))->toBe($publica);
})->with([
    ['8.8.8.8', true], ['100.63.0.1', true], ['100.128.0.1', true], ['2606:4700::1111', true],
    ['10.0.0.1', false], ['127.0.0.1', false], ['169.254.169.254', false], ['100.64.0.1', false], ['100.100.1.1', false], ['::1', false], ['::ffff:10.0.0.1', false], ['fd00::1', false],
]);

it('en producción un aviso a un nombre que apunta a la red interna no sale', function () {
    app()->detectEnvironment(fn () => 'production');

    try {
        expect(fn () => SafeUrl::pinned('https://localhost/aviso'))->toThrow(RuntimeException::class, SafeUrl::INTERNAL);
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
});
