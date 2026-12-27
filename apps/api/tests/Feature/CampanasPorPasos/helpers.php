<?php

use App\Support\MessageRates;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Saldo/helpers.php';
require_once __DIR__ . '/../AutomatizacionesPorPasos/helpers.php';

function campanaPlataforma(string $tenantId): void
{
    DB::table('tenant_integrations')->where('tenant_id', $tenantId)->where('kind', 'email')->delete();
    DB::table('platform_integrations')->where('kind', 'email')->delete();
    DB::table('platform_integrations')->insert([
        'id' => (string) Str::uuid(), 'kind' => 'email', 'provider' => 'api', 'status' => 'active',
        'settings' => json_encode(['transport' => 'api', 'service' => 'brevo', 'from_address' => 'avisos@plataforma.test', 'from_name' => 'Plataforma', 'test_ok' => true]),
        'credentials' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode(['password' => 'clave-plataforma'])), 'created_at' => now(), 'updated_at' => now(),
    ]);
    \App\Support\PlatformMail::forget();
}

function campanaGente(object $co, int $total, bool $email = true, bool $whatsapp = false, string $name = 'Persona'): array
{
    $people = [];
    $consents = [];

    for ($i = 1; $i <= $total; $i++) {
        $id = (string) Str::uuid();
        $people[] = ['id' => $id, 'tenant_id' => $co->tenant->id, 'code' => 'P-' . Str::random(8), 'first_name' => "{$name} {$i}", 'last_name' => 'Prueba', 'email' => Str::random(10) . '@correo.test',
            'phone' => $whatsapp ? '9' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT) : null, 'created_at' => now(), 'updated_at' => now()];

        foreach (['email' => $email, 'marketing' => $whatsapp] as $channel => $granted) {
            $consents[] = ['id' => (string) Str::uuid(), 'tenant_id' => $co->tenant->id, 'customer_id' => $id, 'channel' => $channel, 'granted' => $granted, 'granted_at' => $granted ? now() : null, 'source' => 'staff', 'created_at' => now(), 'updated_at' => now()];
        }
    }

    foreach (array_chunk($people, 500) as $chunk) {
        DB::table('customers')->insert($chunk);
    }

    foreach (array_chunk($consents, 500) as $chunk) {
        DB::table('customer_consents')->insert($chunk);
    }

    return array_column($people, 'id');
}

function campanaDatos(array $extra = []): array
{
    return $extra + ['name' => 'Campaña de prueba', 'group' => 'all', 'channel' => 'email', 'subject' => 'Hola [Nombre]', 'body' => '<p>Te esperamos</p>', 'send' => 'now'];
}

function campanaPrecio(): string
{
    return (string) MessageRates::current('email', 'marketing')->price;
}
