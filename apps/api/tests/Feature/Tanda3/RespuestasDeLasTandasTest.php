<?php

use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Support\Addons;
use App\Support\Courtesies;
use App\Support\Files;
use App\Support\HomeMenu;
use App\Support\Notifier;
use App\Support\PlatformInbox\Conversations;
use App\Support\PlatformMargin;
use App\Support\PlatformRules;
use App\Support\RuleCatalog;
use App\Support\Rls;
use App\Support\WebPush;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Contrato/plataforma-helpers.php';
require_once __DIR__ . '/../Bandeja/helpers.php';
require_once __DIR__ . '/../ConectarWhatsApp/helpers.php';
require_once __DIR__ . '/../Micrositio/ayudas.php';

function rtDeSalud(object $co): Tenant
{
    DB::table('tenants')->where('id', $co->tenant->id)->update(['business_type_id' => DB::table('business_types')->where('group', 'Salud y bienestar')->value('id')]);
    \Tests\TestCase::forgetCaches();

    return rtNegocio($co);
}

function rtNegocio(object $co): Tenant
{
    return Tenant::with(['settings', 'businessType'])->findOrFail($co->tenant->id);
}

it('las reglas de la plataforma se ven, se guardan con límites y quedan en la bitácora', function () {
    $this->as(ctAdminPlataforma());
    $datos = $this->getJson('/api/admin/platform-rules')->assertOk()->json();
    $this->assertContrato($datos, 'plataforma', 'PlatformRules');
    expect(collect($datos['rules'])->pluck('value', 'key')->all())->toBe(collect(PlatformRules::RULES)->map(fn ($r) => $r['def'])->all());

    $this->putJson('/api/admin/platform-rules', ['courtesy_days' => 0])->assertJsonValidationErrors('courtesy_days');
    $this->putJson('/api/admin/platform-rules', ['chat_months' => 121])->assertJsonValidationErrors('chat_months');
    $this->putJson('/api/admin/platform-rules', ['overdue_replaces' => 'nada'])->assertJsonValidationErrors('overdue_replaces');
    expect(DB::table('audit_events')->where('action', 'platform.rules_changed')->count())->toBe(0);

    PlatformSetting::put(['addon_offer' => ['min_inactive' => 50, 'otro' => 'se queda']]);
    $this->putJson('/api/admin/platform-rules', ['courtesy_days' => 45, 'courtesy_warn' => 5, 'offer_inactive' => 80, 'support_income' => true, 'inventada' => 1])->assertOk();
    expect(Courtesies::config())->toMatchArray(['max_days' => 45, 'warn_days' => 5])->and(PlatformMargin::minInactive())->toBe(80)
        ->and(PlatformRules::get('support_income'))->toBeTrue()->and(PlatformSetting::value('addon_offer')['otro'])->toBe('se queda')
        ->and(PlatformSetting::value('platform_rules'))->not->toHaveKey('inventada')
        ->and(DB::table('audit_events')->where('action', 'platform.rules_changed')->count())->toBe(1);
});

it('soporte y los negocios no cambian las reglas de la plataforma', function () {
    $co = $this->company();
    foreach ([ctAdminPlataforma('soporte'), $co->owner] as $quien) {
        $this->as($quien)->getJson('/api/admin/platform-rules')->assertForbidden();
        $this->as($quien)->putJson('/api/admin/platform-rules', ['chat_months' => 1])->assertForbidden();
    }
    expect(PlatformRules::get('chat_months'))->toBe(24);
});

it('soporte no ve el ingreso de cada empresa hasta que se le permite', function () {
    $co = $this->company();
    $ingreso = fn (string $rol) => collect($this->as(ctAdminPlataforma($rol))->getJson('/api/tenants')->assertOk()->json())->firstWhere('id', $co->tenant->id)['mrr'];
    expect($ingreso('soporte'))->toBeNull()->and($ingreso('admin'))->not->toBeNull();
    PlatformRules::save(['support_income' => true]);
    expect($ingreso('soporte'))->not->toBeNull();
});

it('la misma cortesía se da una sola vez si así se elige', function () {
    $co = $this->company(['plan' => self::PLAN_ESENCIAL]);
    $this->as(ctAdminPlataforma());
    PlatformRules::save(['courtesy_repeat' => false]);
    $ruta = "/api/admin/tenants/{$co->tenant->id}/courtesy";
    $this->postJson($ruta, ['module' => 'marketing', 'days' => 2])->assertCreated();
    $this->travel(3)->days();
    Addons::expireDue();
    $this->postJson($ruta, ['module' => 'marketing', 'days' => 2])->assertStatus(409);
    PlatformRules::save(['courtesy_repeat' => true]);
    $this->postJson($ruta, ['module' => 'marketing', 'days' => 2])->assertCreated();
});

it('las conversaciones de venta viejas se borran con sus notas y 0 no borra nada', function () {
    $crear = function (int $meses): string {
        $id = (string) Str::uuid();
        DB::table('platform_conversations')->insert(['id' => $id, 'channel' => 'web', 'external_id' => $id, 'last_message_at' => now()->subMonths($meses), 'created_at' => now()->subMonths(60)]);
        DB::table('platform_conversation_notes')->insert(['conversation_id' => $id, 'body' => 'Nota']);
        DB::table('platform_messages')->insert(['conversation_id' => $id, 'direction' => 'in', 'channel' => 'web', 'body' => 'Hola', 'status' => 'received']);

        return $id;
    };
    [$vieja, $nueva] = Rls::bypass(fn () => [$crear(25), $crear(23)]);
    PlatformRules::save(['chat_months' => 0]);
    expect(Conversations::prune())->toBe(0);
    PlatformRules::save(['chat_months' => 24]);
    $this->artisan('platform-inbox:prune')->assertSuccessful();
    expect(DB::table('platform_conversations')->whereIn('id', [$vieja, $nueva])->pluck('id')->all())->toBe([$nueva])
        ->and(DB::table('platform_conversation_notes')->pluck('conversation_id')->all())->toBe([$nueva])
        ->and(DB::table('platform_messages')->where('conversation_id', $nueva)->count())->toBe(1)
        ->and(DB::table('platform_messages')->count())->toBe(1);
});

it('en salud vienen apagados el detalle en el celular y publicar las fotos propias, y el resumen sigue a la plataforma', function () {
    $co = $this->company();
    $valor = fn (string $regla) => RuleCatalog::value(rtNegocio($co), $regla);
    expect($valor('notices.phone_details'))->toBeTrue()->and($valor('booking.staff_photos'))->toBeTrue()->and($valor('notices.summary'))->toBeFalse();
    PlatformRules::save(['weekly_summary' => true]);
    expect($valor('notices.summary'))->toBeTrue();
    $this->setRules($co->tenant, ['notices.summary' => false]);
    expect($valor('notices.summary'))->toBeFalse();
    rtDeSalud($co);
    expect($valor('notices.phone_details'))->toBeFalse()->and($valor('booking.staff_photos'))->toBeFalse();
    $fila = collect(RuleCatalog::all(rtNegocio($co)))->firstWhere('key', 'notices.phone_details');
    expect($fila['changed'])->toBeFalse()->and($fila['factory'])->toBeFalse();
});

it('sin detalles, el aviso del celular no dice nombres pero la campana sí', function () {
    $co = $this->company();
    $vista = new ReflectionMethod(WebPush::class, 'discreet');
    $aviso = fn (string $tipo) => $vista->invoke(null, $co->tenant->id, $tipo, 'Lucía reservó', 'Limpieza a las 10');
    $tipo = Notifier::CATEGORIES['appointments']['prefixes'][0];
    expect($aviso($tipo))->toBe(['Lucía reservó', 'Limpieza a las 10']);
    $this->setRules($co->tenant, ['notices.phone_details' => false]);
    expect(implode(' ', $aviso($tipo)))->not->toContain('Lucía')->not->toContain('Limpieza')
        ->and($aviso('subscription.overdue'))->toBe(['Lucía reservó', 'Limpieza a las 10']);
});

it('si las fotos las publica otra persona, el profesional solo las sube', function () {
    Storage::fake(Files::name());
    $co = $this->company();
    $ana = $this->professional($co, 'Ana Torres');
    $cuenta = \App\Models\User::find($ana->user_id);
    $this->setRules($co->tenant, ['booking.staff_photos' => false]);
    $subir = fn (array $datos = []) => $this->as($cuenta)->post('/api/work-photos', $datos + ['professional_id' => $ana->id, 'after' => fotoConDatos()], ['Accept' => 'application/json']);
    $pagina = $this->as($cuenta)->getJson('/api/work-photos')->assertOk()->json();
    $this->assertContrato($pagina, 'micrositio', 'WorkPhotosPage');
    expect($pagina['can_publish'])->toBeFalse();
    $subir(['consent' => '1', 'published' => '1'])->assertJsonValidationErrors('published');
    $id = $subir(['consent' => '1'])->assertCreated()->json('id');
    $this->as($cuenta)->putJson("/api/work-photos/{$id}", ['consent' => true, 'published' => true])->assertJsonValidationErrors('published');
    $this->as($co->owner)->putJson("/api/work-photos/{$id}", ['consent' => true, 'published' => true])->assertOk();
    $this->as($cuenta)->putJson("/api/work-photos/{$id}", ['caption' => 'Rubio miel', 'consent' => true, 'published' => true])->assertOk();
});

it('«Mensajes» abre lo que toca según el canal y la regla', function () {
    $this->co = $this->company();
    $primero = fn () => HomeMenu::conversationsFirst(rtNegocio($this->co));
    expect($primero())->toBeFalse();
    bdWhatsApp($this);
    expect($primero())->toBeTrue();
    $this->assertContrato($this->as($this->co->owner)->getJson('/api/home/menu')->assertOk()->json(), 'inicio', 'HomeMenu');
    $this->setRules($this->co->tenant, ['crm.messages_open' => 'sent']);
    expect($primero())->toBeFalse();
});

it('cada sede ve solo sus conversaciones cuando se enciende', function () {
    $this->co = $this->company();
    bdWhatsApp($this, false);
    $dos = $this->branch($this->co, 'Sede Dos');
    $jefa = $this->staff($this->co, 'manager', $dos, 'Rosa Vega');
    expect($jefa->allows('messages.view'))->toBeTrue();
    DB::table('roles')->where('tenant_id', $this->co->tenant->id)->where('slug', 'manager')->update(['scope' => 'branch']);
    $propia = $this->customer($this->co->tenant, 'Lucía', 'Uno');
    $ajena = $this->customer($this->co->tenant, 'Marta', 'Dos');
    $servicio = $this->service($this->co->tenant);
    $chats = [];
    foreach ([[$propia, '51987000001', $dos->id], [$ajena, '51987000002', $this->co->branch->id], [null, '51987000003', null]] as [$persona, $numero, $sede]) {
        $chats[] = $chat = bdInbound($this, 'Hola', [], $numero)->id;
        DB::table('whatsapp_conversations')->where('id', $chat)->update(['customer_id' => $persona?->id, 'assigned_to' => null]);
        if ($persona) {
            $cita = $this->book($this->co, $persona, $servicio, $this->professional($this->co, 'Pro ' . $numero), $this->at($this->co->tenant))->assertCreated()->json('id');
            DB::table('appointments')->where('id', $cita)->update(['branch_id' => $sede]);
        }
    }
    $ve = fn (string $id) => bdAs($this, $jefa)->getJson("/api/whatsapp/conversations/{$id}")->status() === 200;
    expect(array_map($ve, $chats))->toBe([true, true, true]);
    $this->setRules($this->co->tenant, ['crm.own_branch_chats' => true]);
    expect(array_map($ve, $chats))->toBe([true, false, true]);
    DB::table('whatsapp_conversations')->where('id', $chats[1])->update(['assigned_to' => $jefa->id]);
    expect($ve($chats[1]))->toBeTrue();
    expect(bdAs($this, $this->co->owner)->getJson("/api/whatsapp/conversations/{$chats[1]}")->status())->toBe(200);
});

it('la agenda sin internet se oculta o no según la regla', function () {
    $co = $this->company();
    $yo = fn () => $this->as($co->owner)->getJson('/api/user')->assertOk()->json('offline_hide');
    expect($yo())->toBeTrue();
    $this->setRules($co->tenant, ['security.offline_hide' => false]);
    expect($yo())->toBeFalse();
});

it('la conexión con claves se oculta solo a negocios nuevos y solo si el botón de Meta funciona', function () {
    $this->co = $this->company();
    PlatformRules::save(['manual_whatsapp' => false]);
    $ver = fn () => bdAs($this, $this->co->owner)->getJson('/api/messaging/whatsapp')->assertOk()->json();
    $this->assertContrato($ver(), 'canales', 'WhatsAppSettings');
    expect($ver()['manual_allowed'])->toBeTrue();
    cwApp();
    \Tests\TestCase::forgetCaches();
    expect(\App\Support\MetaApp::ready())->toBeTrue()->and($ver()['manual_allowed'])->toBeFalse();
    bdAs($this, $this->co->owner)->putJson('/api/messaging/whatsapp', ['provider' => 'cloud', 'phone_number_id' => '1234567890', 'business_account_id' => '555', 'token' => 'EAA-prueba', 'app_secret' => 'x', 'verify_token' => 'y'])->assertForbidden();
});

it('el ícono de la app del panel se cambia desde las fotos del sitio', function () {
    Storage::fake(Files::name());
    $this->get('/api/site/app-icon/192')->assertNotFound();
    $this->get('/api/site/app-icon/64')->assertNotFound();
    $imagen = UploadedFile::fake()->image('icono.png', 800, 600);
    $this->as(ctAdminPlataforma())->post('/api/admin/site/images/app', ['file' => $imagen], ['Accept' => 'application/json'])->assertSuccessful();
    $icono = $this->get('/api/site/app-icon/192')->assertOk()->assertHeader('Content-Type', 'image/png')->getContent();
    expect(getimagesizefromstring($icono)[0])->toBe(192)->and(getimagesizefromstring($icono)[1])->toBe(192);
});
