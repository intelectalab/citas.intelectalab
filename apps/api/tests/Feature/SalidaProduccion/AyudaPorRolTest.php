<?php

use App\Models\User;
use Database\Seeders\HelpGuidesSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function ayudaPlataforma(): User
{
    return User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Admin', 'last_name' => 'Plataforma', 'email' => 'ayuda.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

function guiasVistas($response): array
{
    return collect($response->assertOk()->json('items'))
        ->where('category', HelpGuidesSeeder::CATEGORY)->pluck('slug')->values()->all();
}

it('cada rol tiene su guía de primeros pasos ya cargada y solo ve la suya', function () {
    $co = $this->company();
    $esperado = [
        'owner'        => 'primeros-pasos-administrador',
        'manager'      => 'primeros-pasos-gerente',
        'reception'    => 'primeros-pasos-recepcion',
        'cashier'      => 'primeros-pasos-caja',
        'professional' => 'primeros-pasos-profesional',
    ];

    expect(DB::table('help_articles')->where('category', HelpGuidesSeeder::CATEGORY)->count())->toBe(6);

    foreach ($esperado as $rol => $slug) {
        $user = $rol === 'owner' ? $co->owner : $this->staff($co, $rol);
        expect(guiasVistas($this->as($user)->getJson('/api/help/articles')))->toBe([$slug]);
    }
});

it('la guía del cliente sale en su portal y no en el panel del equipo', function () {
    $co = $this->company();
    $clienta = $this->customer($co->tenant);

    $items = $this->as($clienta)->getJson('/api/portal/help')->assertOk()->json('items');
    expect(collect($items)->pluck('title')->all())->toBe(['Primeros pasos en tu portal'])
        ->and($items[0]['body'])->toContain('Reservar');
    expect(guiasVistas($this->as($co->owner)->getJson('/api/help/articles')))->not->toContain('primeros-pasos-portal-cliente');
});

it('la consola puede limitar un artículo a ciertos roles y quitar el límite', function () {
    $admin = ayudaPlataforma();
    $co = $this->company();
    $caja = $this->staff($co, 'cashier');
    $recepcion = $this->staff($co, 'reception');

    $roles = collect($this->as($admin)->getJson('/api/admin/help-articles')->assertOk()->json('roles'))->pluck('value');
    expect($roles)->toContain('cashier')->toContain('customer');

    $art = $this->as($admin)->postJson('/api/admin/help-articles', ['title' => 'Cierre de caja paso a paso', 'category' => 'Caja', 'body' => '<p>Cuenta el efectivo.</p>', 'roles' => ['cashier']])
        ->assertCreated()->assertJsonPath('roles', ['cashier'])->json();

    $titulos = fn ($u) => collect($this->as($u)->getJson('/api/help/articles')->json('items'))->pluck('title')->all();
    expect($titulos($caja))->toContain('Cierre de caja paso a paso')
        ->and($titulos($recepcion))->not->toContain('Cierre de caja paso a paso');

    $this->as($admin)->putJson("/api/admin/help-articles/{$art['id']}", ['roles' => []])->assertOk()->assertJsonPath('roles', []);
    expect($titulos($recepcion))->toContain('Cierre de caja paso a paso');

    $this->as($admin)->postJson('/api/admin/help-articles', ['title' => 'X', 'category' => 'Y', 'body' => '<p>Z</p>', 'roles' => ['jefe']])->assertStatus(422);
});

it('volver a sembrar no duplica las guías ni pisa lo editado en la consola', function () {
    DB::table('help_articles')->where('slug', 'primeros-pasos-caja')->update(['title' => 'Editado en la consola']);
    (new HelpGuidesSeeder())->run();

    expect(DB::table('help_articles')->where('category', HelpGuidesSeeder::CATEGORY)->count())->toBe(6)
        ->and(DB::table('help_articles')->where('slug', 'primeros-pasos-caja')->value('title'))->toBe('Editado en la consola');
});
