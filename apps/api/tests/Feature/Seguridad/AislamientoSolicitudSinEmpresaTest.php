<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('una solicitud sin empresa válida responde 404', function () {
    $fake = (string) Str::uuid();
    $urls = [
        'GET /api/public/booking/no-existe-esta-empresa',
        'GET /api/public/booking/no-existe-esta-empresa/catalog',
        'GET /api/kiosk/NOEXISTE',
        'GET /api/complaints-book/NOEXISTE',
        'POST /api/complaints-book/NOEXISTE',
        'GET /api/signup-info/NOEXISTE',
        "GET /api/branding/{$fake}/logo",
        "GET /api/webhooks/whatsapp/{$fake}",
        "POST /api/webhooks/whatsapp/{$fake}",
        'GET /api/pay/token-que-no-existe',
        'GET /api/public/appointment/token-que-no-existe',
        'GET /api/calendar/token-que-no-existe.ics',
        "GET /api/promotions/unsubscribe/{$fake}",
        "GET /api/data-exports/{$fake}/download",
    ];
    $wrong = [];

    foreach ($urls as $line) {
        [$method, $url] = explode(' ', $line, 2);
        $status = $this->json($method, $url)->getStatusCode();

        if ($status !== 404) {
            $wrong[] = "{$line} → {$status}";
        }
    }

    expect($wrong)->toBe([]);
});

it('una empresa borrada deja de responder en su dirección pública', function () {
    $co = $this->company();
    $slug = DB::table('tenants')->where('id', $co->tenant->id)->value('slug');

    $this->getJson("/api/public/booking/{$slug}")->assertOk();

    DB::table('tenants')->where('id', $co->tenant->id)->update(['deleted_at' => now()]);
    $this->getJson("/api/public/booking/{$slug}")->assertNotFound();
});

it('la API con una clave falsa responde 401, no 404', function () {
    $this->withHeader('Authorization', 'Bearer clave-falsa')->getJson('/api/v1/services')->assertUnauthorized();
});

it('un id de otra empresa en la ruta responde 404 aunque falten datos', function () {
    $mine = $this->company();
    $other = $this->company();
    $clienta = $this->customer($other->tenant, 'Clienta', 'Ajena');
    $propia = $this->customer($mine->tenant, 'Clienta', 'Propia');

    $this->as($mine->owner)->putJson("/api/customers/{$clienta->id}", [])->assertNotFound();
    $this->as($mine->owner)->getJson("/api/customers/{$clienta->id}")->assertNotFound();
    $this->as($mine->owner)->getJson("/api/customers/{$propia->id}")->assertOk();
});

it('las rutas públicas con token resuelven la empresa por el token y muestran su propia página si no existe', function () {
    $this->get('/api/pay/' . Str::random(40) . '/niubiz')->assertNotFound()->assertSee('data-niubiz-trouble', false);

    $co = $this->company();
    $token = Str::random(40);
    DB::table('payment_links')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $co->tenant->id, 'token' => $token, 'amount' => 50, 'currency' => 'PEN',
        'status' => 'pending', 'purpose' => 'sale', 'description' => 'Pago de prueba', 'provider' => 'simulated', 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->getJson("/api/pay/{$token}")->assertOk();
    expect(\App\Support\Rls::current()['tenant'])->toBeNull();
});
