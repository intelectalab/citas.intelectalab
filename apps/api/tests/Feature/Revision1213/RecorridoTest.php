<?php

use Illuminate\Support\Facades\DB;

it('si crear a la primera persona del equipo falla por sus servicios, no queda guardada a medias', function () {
    $co = $this->company();
    $tipo = DB::table('type_documents')->value('id');
    $servicios = DB::table('services')->where('tenant_id', $co->tenant->id)->orderBy('name')->pluck('id')->all();
    expect(count($servicios))->toBeGreaterThan(1);

    $datos = [
        'display_name' => 'Camila Rojas', 'first_name' => 'Camila', 'last_name' => 'Rojas',
        'email' => 'camila@aurora.test', 'type_document_id' => $tipo, 'document_number' => '45879632',
        'service_ids' => array_slice($servicios, 1),
    ];

    $this->as($co->owner)->postJson('/api/professionals', $datos)->assertStatus(422)->assertJsonValidationErrors('service_ids');

    expect(DB::table('users')->where('email', 'camila@aurora.test')->exists())->toBeFalse()
        ->and(DB::table('professionals')->where('tenant_id', $co->tenant->id)->count())->toBe(0);

    $this->as($co->owner)->postJson('/api/professionals', ['service_ids' => $servicios] + $datos)->assertCreated();
});

it('al registrarse, la empresa se ve con su nombre comercial y la sede recibe la dirección del registro', function () {
    $this->postJson('/api/register-tenant', [
        'ruc' => '20609876540', 'company_name' => 'Salón Aurora Prueba SAC', 'commercial_name' => 'Salón Aurora',
        'phone' => '987654321', 'address' => 'Av. Larco 456', 'department' => 'Lima', 'district' => 'Miraflores',
        'first_name' => 'Valeria', 'last_name' => 'Ramos', 'email' => 'valeria.' . \Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(6)) . '@aurora.test',
        'password' => 'Clave-segura-123', 'plan_id' => self::PLAN_PROFESIONAL, 'accept_terms' => true,
        'form_token' => \App\Support\SignupGuard::token(now()->subMinute()),
    ])->assertCreated();

    $tenant = DB::table('tenants')->where('name', 'Salón Aurora')->first();
    expect($tenant)->not->toBeNull();

    $sede = DB::table('branches')->where('tenant_id', $tenant->id)->first();
    expect($sede->address)->toBe('Av. Larco 456')->and($sede->district)->toBe('Miraflores')->and($sede->department)->toBe('Lima');
    expect(DB::table('companies')->where('tenant_id', $tenant->id)->value('legal_name'))->toBe('Salón Aurora Prueba SAC');
    expect(DB::table('users')->where('tenant_id', $tenant->id)->value('last_login_at'))->not->toBeNull();
});

it('los avisos de cita dicen la dirección de la sede, no solo su nombre', function () {
    $sede = new \App\Models\Branch(['name' => 'Sede Principal', 'address' => 'Av. Larco 456', 'district' => 'Miraflores']);
    expect(\App\Support\Messaging::branchPlace($sede))->toBe('Sede Principal (Av. Larco 456, Miraflores)')
        ->and(\App\Support\Messaging::branchPlace(new \App\Models\Branch(['name' => 'Sede Norte'])))->toBe('Sede Norte')
        ->and(\App\Support\Messaging::branchPlace(null))->toBe('');
});
