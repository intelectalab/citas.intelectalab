<?php

use App\Models\AuditEvent;
use App\Models\User;
use App\Support\Branding;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company();
    $this->admin = User::forceCreate([
        'id' => (string) Str::uuid(), 'first_name' => 'Admin', 'last_name' => 'Letra', 'email' => 'letra.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
    $this->plataforma = fn (array $extra) => $this->as($this->admin)->putJson('/api/admin/personalization/brand', $extra + ['product_name' => 'CitasPro360', 'accent_color' => '#10B981']);
});

it('la empresa elige su letra, llega a sus páginas y puede volver a la de la plataforma', function () {
    $this->as($this->co->owner)->getJson('/api/branding')->assertOk()
        ->assertJsonPath('branding.font', null)->assertJsonPath('branding.colors.font', 'jakarta')->assertJsonPath('inherited.font', 'jakarta');

    $guardada = $this->putJson('/api/branding', ['font' => 'nunito'])->assertOk()->assertJsonPath('branding.font', 'nunito')->json();
    $this->assertContrato($guardada, 'configuracion', 'BrandData');
    $this->getJson('/api/user')->assertOk()->assertJsonPath('tenant.branding.colors.font', 'nunito');
    expect(Branding::publicColors($this->co->tenant->fresh())['font'])->toBe('nunito')
        ->and(AuditEvent::where('action', 'tenant.branding_changed')->latest('created_at')->first()->after_data['font'])->toBe('Nunito');

    $this->putJson('/api/branding', ['short_name' => 'SB'])->assertOk()->assertJsonPath('branding.font', 'nunito');
    $this->putJson('/api/branding', ['font' => null])->assertOk()->assertJsonPath('branding.colors.font', 'jakarta');
    $this->putJson('/api/branding', ['font' => 'comic'])->assertUnprocessable()->assertJsonValidationErrors('font');
});

it('la letra de la plataforma la heredan solo las empresas que no eligieron la suya', function () {
    $otra = $this->company();
    $this->as($otra->owner)->putJson('/api/branding', ['font' => 'nunito'])->assertOk();

    ($this->plataforma)(['font' => 'lora'])->assertOk()->assertJsonPath('look.brand.font', 'lora');
    $this->getJson('/api/platform')->assertOk()->assertJsonPath('look.brand.font', 'lora');

    expect(Branding::colors($this->co->tenant->fresh())['font'])->toBe('lora')
        ->and(Branding::colors($otra->tenant->fresh())['font'])->toBe('nunito');

    ($this->plataforma)([])->assertOk()->assertJsonPath('look.brand.font', 'lora');
    ($this->plataforma)(['font' => 'comic'])->assertUnprocessable();
    $this->postJson('/api/admin/personalization/brand/reset')->assertOk()->assertJsonPath('look.brand.font', 'jakarta');
});
