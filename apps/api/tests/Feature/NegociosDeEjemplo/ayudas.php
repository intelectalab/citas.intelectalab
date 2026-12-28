<?php

use App\Models\Tenant;
use App\Support\DemoBusinesses;
use Illuminate\Support\Facades\DB;

function negociosDeEjemplo(string $rubro = 'salon', bool $panel = false): Tenant
{
    DemoBusinesses::save(['page' => true, 'panel' => $panel, 'reviewed_at' => $panel ? now()->toIso8601String() : null]);
    DemoBusinesses::rebuild($rubro);

    return DemoBusinesses::visible(DemoBusinesses::slugFor($rubro));
}

function ponerCaptcha(bool $pasa = true): void
{
    config(['services.turnstile.site_key' => 'clave-de-prueba', 'services.turnstile.secret_key' => 'secreto-de-prueba']);
    Illuminate\Support\Facades\Http::fake(['challenges.cloudflare.com/*' => Illuminate\Support\Facades\Http::response(['success' => $pasa, 'error-codes' => $pasa ? [] : ['invalid-input-response']])]);
}

function encenderPanel(array $ajustes = []): void
{
    ponerCaptcha();
    DemoBusinesses::save(['page' => true, 'panel' => true, 'reviewed_at' => now()->toIso8601String()] + $ajustes);
}

function abrirPanel(object $test, string $rubro = 'salon'): object
{
    $datos = $test->postJson('/api/web/demo/panel', ['rubro' => $rubro])->assertCreated()->json();
    $token = DB::table('personal_access_tokens')->where('name', DemoBusinesses::TOKEN)->orderByDesc('id')->first();

    return (object) ['token' => $datos['token'], 'datos' => $datos, 'tenant' => DB::table('users')->where('id', $token->tokenable_id)->value('tenant_id')];
}

function conPanel(object $test, object $panel, string $metodo, string $ruta, array $datos = []): Illuminate\Testing\TestResponse
{
    app('auth')->forgetGuards();

    return $test->withHeader('Authorization', 'Bearer ' . $panel->token)->json($metodo, $ruta, $datos);
}

function fotoDeTablas(): array
{
    $tablas = ['appointments', 'customers', 'customer_consents', 'messages', 'slot_holds', 'notifications', 'audit_events', 'payment_links', 'sales'];

    return collect($tablas)->filter(fn ($t) => Illuminate\Support\Facades\Schema::hasTable($t))->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
}
