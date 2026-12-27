<?php

use App\Models\User;
use App\Support\Backups\TenantTables;
use App\Support\Notifier;
use App\Support\WebPush;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const DIRECCION = 'https://fcm.googleapis.com/fcm/send/abc123';

beforeEach(function () {
    $this->co = $this->company(['name' => 'Salón Brisa']);
    $this->par = WebPush::newPair();
    $this->auth = random_bytes(16);
    $this->token = $this->co->owner->createToken('panel')->plainTextToken;
    $this->datos = fn (string $url = DIRECCION) => ['endpoint' => $url, 'keys' => ['p256dh' => WebPush::b64($this->par['public']), 'auth' => WebPush::b64($this->auth)], 'device' => 'Celular'];
    $this->encender = fn (string $url = DIRECCION, ?User $quien = null) => $this->as($quien ?? $this->co->owner)->postJson('/api/push', ($this->datos)($url));
    $this->avisar = fn (string $link = '/agenda', ?string $clave = null) => $this->app->call(function () use ($link, $clave) {
        Notifier::send($this->co->tenant->id, $this->co->owner->id, 'survey.detractor', 'Nueva cita', 'Lucía a las 10', $link, null, null, $clave);
    });
});

it('cifra como pide el estándar (ejemplo del RFC 8291)', function () {
    $cuerpo = WebPush::encrypt(
        'When I grow up, I want to be a watermelon',
        'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4',
        'BTBZMqHH6r4Tts7J_aSIgg',
        ['public' => WebPush::unb64('BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8'), 'private' => WebPush::unb64('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw')],
        WebPush::unb64('DGv6ra1nlYgDCS1FRnbzlw'),
    );
    expect(WebPush::b64($cuerpo))->toBe('DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN');
});

it('rechaza una dirección de avisos ajena', function (string $url) {
    ($this->encender)($url)->assertStatus(422)->assertJsonValidationErrors('endpoint');
    expect(DB::table('push_subscriptions')->count())->toBe(0);
})->with([
    'http://fcm.googleapis.com/x', 'https://evil.test/x', 'https://fcm.googleapis.com.evil.test/x', 'https://fcm.googleapis.com@evil.test/x',
    'https://fcm.googleapis.com:8443/x', 'https://127.0.0.1/x', 'https://evilpush.apple.com.pe/x', 'https://xfcm.googleapis.com/x', 'file:///etc/passwd',
]);

it('acepta las de Google, Mozilla, Apple y Windows', function (string $url) {
    expect(WebPush::trusted($url))->toBeTrue();
})->with([DIRECCION, 'https://updates.push.services.mozilla.com/wpush/v2/x', 'https://web.push.apple.com/x', 'https://wns2-by3p.notify.windows.com/w/?token=x']);

it('las llaves se crean una sola vez y quedan cifradas', function () {
    $estado = $this->as($this->co->owner)->getJson('/api/push')->assertOk()->json();
    $this->assertContrato($estado, 'micrositio', 'PushState');
    $uno = $estado['public_key'];
    $dos = $this->as($this->co->owner)->getJson('/api/push')->json('public_key');
    $fila = DB::table('platform_integrations')->where('kind', 'push')->get();
    expect($uno)->toBe($dos)->and($fila)->toHaveCount(1)->and($fila[0]->credentials)->not->toContain($uno)->and(strlen(WebPush::unb64($uno)))->toBe(65);
});

it('envía el aviso firmado, cifrado y solo a rutas de adentro', function () {
    Http::fake(['fcm.googleapis.com/*' => Http::response('', 201)]);
    ($this->encender)()->assertCreated();
    WebPush::deliver($this->co->tenant->id, $this->co->owner->id, 'Nueva cita', 'Lucía a las 10', 'https://evil.test');
    Http::assertSent(function ($request) {
        preg_match('/^vapid t=([^.]+)\.([^.]+)\.([^,]+), k=(.+)$/', $request->header('Authorization')[0], $partes);
        $datos = json_decode(WebPush::unb64($partes[2]), true);

        return $request->header('Content-Encoding')[0] === 'aes128gcm' && $datos['aud'] === 'https://fcm.googleapis.com' && strlen(WebPush::unb64($partes[3])) === 64
            && !str_contains($request->body(), 'Lucía') && $partes[4] === WebPush::publicKey();
    });
    expect(WebPush::internal('https://evil.test'))->toBe('/')->and(WebPush::internal('//evil.test'))->toBe('/')->and(WebPush::internal('/\\evil.test'))->toBe('/')->and(WebPush::internal('/agenda?d=1'))->toBe('/agenda?d=1');
});

it('un aviso del sistema llega al celular después de responder y respeta lo que la persona apagó', function () {
    Http::fake(['fcm.googleapis.com/*' => Http::response('', 201)]);
    ($this->encender)()->assertCreated();
    ($this->avisar)('/agenda', 'uno');
    Http::assertNothingSent();
    $this->app->terminate();
    Http::assertSentCount(1);

    DB::table('users')->where('id', $this->co->owner->id)->update(['notice_settings' => json_encode(['on' => [Notifier::categoryOf('survey.detractor') => false]])]);
    ($this->avisar)('/agenda', 'dos');
    expect(DB::table('user_notifications')->where('user_id', $this->co->owner->id)->count())->toBe(1);
});

it('si el celular ya no existe, se borra', function (int $codigo, int $quedan) {
    Http::fake(['fcm.googleapis.com/*' => Http::response('', $codigo)]);
    ($this->encender)()->assertCreated();
    WebPush::deliver($this->co->tenant->id, $this->co->owner->id, 'a', null, '/');
    expect(DB::table('push_subscriptions')->count())->toBe($quedan);
})->with([[404, 0], [410, 0], [500, 1]]);

it('al cerrar sesión se quita de ese dispositivo', function () {
    ($this->encender)()->assertCreated();
    $this->app['auth']->forgetGuards();
    $this->withToken($this->token)->postJson('/api/logout', ['push_endpoint' => DIRECCION])->assertOk();
    expect(DB::table('push_subscriptions')->count())->toBe(0);
});

it('si otra persona entra en el mismo celular, los avisos pasan a esa persona', function () {
    ($this->encender)()->assertCreated();
    $otra = $this->company(['name' => 'Otra']);
    ($this->encender)(DIRECCION, $otra->owner)->assertCreated();
    expect(DB::table('push_subscriptions')->pluck('user_id')->all())->toBe([$otra->owner->id]);
});

it('una persona desactivada o sin sesiones deja de recibir', function () {
    Http::fake();
    ($this->encender)()->assertCreated();
    DB::table('personal_access_tokens')->where('tokenable_id', $this->co->owner->id)->delete();
    expect(WebPush::deliver($this->co->tenant->id, $this->co->owner->id, 'a', null, '/'))->toBe(0)->and(DB::table('push_subscriptions')->count())->toBe(0);
    Http::assertNothingSent();
});

it('no va en los respaldos y en salud la agenda sin internet empieza apagada', function () {
    expect(TenantTables::KEEP)->toContain('push_subscriptions');
    $this->as($this->co->owner)->getJson('/api/push')->assertJsonPath('offline.default', true);
    DB::table('tenants')->where('id', $this->co->tenant->id)->update(['business_type_id' => DB::table('business_types')->where('group', 'Salud y bienestar')->value('id')]);
    $this->as($this->co->owner->fresh())->getJson('/api/push')->assertJsonPath('offline.default', false);
});

it('en una sesión de soporte no se encienden avisos ni se guarda la agenda', function () {
    $soporte = $this->co->owner->createToken('impersonation:' . $this->co->owner->id)->plainTextToken;
    $this->app['auth']->forgetGuards();
    $this->withToken($soporte)->getJson('/api/push')->assertOk()->assertJsonPath('public_key', null)->assertJsonPath('offline.allowed', false);
    $this->withToken($soporte)->postJson('/api/push', ($this->datos)())->assertForbidden();
});
