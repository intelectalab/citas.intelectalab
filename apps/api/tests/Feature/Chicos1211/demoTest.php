<?php

use App\Support\CustomerStages;
use App\Support\Holidays;
use App\Support\PlatformPassword;
use Database\Seeders\EssentialDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

function platformHashes(): array
{
    return DB::table('users')->whereNull('tenant_id')->whereIn('email', PlatformPassword::ACCOUNTS)->pluck('password_hash', 'email')->all();
}

it('las cuentas de la plataforma nacen con la contraseña de prueba y se detectan', function () {
    expect(PlatformPassword::pending())->toBe(2);
    expect(array_unique(array_values(platformHashes())))->toBe([PlatformPassword::SAMPLE_HASH]);
});

it('fuera de producción y sin clave en el .env, el seed deja la contraseña de prueba', function () {
    config(['security.platform_password' => null]);

    expect(PlatformPassword::ensure(null))->toBe(0);
    expect(PlatformPassword::pending())->toBe(2);
});

it('el seed toma la contraseña de PLATFORM_ADMIN_PASSWORD y no la vuelve a cambiar', function () {
    config(['security.platform_password' => 'Una-clave-propia-2026']);

    (new EssentialDataSeeder())->run();

    expect(PlatformPassword::pending())->toBe(0);

    foreach (platformHashes() as $hash) {
        expect(Hash::check('Una-clave-propia-2026', $hash))->toBeTrue();
    }

    $before = platformHashes();
    config(['security.platform_password' => 'Otra-clave-distinta-99']);
    (new EssentialDataSeeder())->run();

    expect(platformHashes())->toBe($before);
});

it('en producción sin clave el seed se detiene con un mensaje claro', function () {
    config(['security.platform_password' => null]);
    app()->detectEnvironment(fn () => 'production');

    try {
        expect(fn () => PlatformPassword::ensure(null))->toThrow(RuntimeException::class, 'PLATFORM_ADMIN_PASSWORD');
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }

    expect(PlatformPassword::pending())->toBe(2);
});

it('no acepta una clave corta ni la de prueba', function () {
    expect(PlatformPassword::problem('corta'))->toContain('12 caracteres');
    expect(fn () => PlatformPassword::apply('corta'))->toThrow(RuntimeException::class);
    expect(PlatformPassword::pending())->toBe(2);
});

it('el comando del despliegue cambia la clave desde el .env y avisa cuando falta', function () {
    config(['security.platform_password' => null]);

    $this->artisan('plataforma:clave --revisar')->assertExitCode(1);
    $this->artisan('plataforma:clave --no-interaction')->assertExitCode(1);
    expect(PlatformPassword::pending())->toBe(2);

    config(['security.platform_password' => 'Clave-del-servidor-2026']);
    $this->artisan('plataforma:clave')->assertExitCode(0);

    expect(PlatformPassword::pending())->toBe(0);
    $this->artisan('plataforma:clave --revisar')->assertExitCode(0);
});

it('los datos de ejemplo no repiten las columnas del tablero ni los feriados de fábrica', function () {
    $board = file_get_contents(database_path('seeders/sql/demo/2026_10_22_tablero_de_clientes.sql'));
    $demo = file_get_contents(database_path('seeders/sql/demo.sql'));

    foreach (CustomerStages::DEFAULTS as $stage) {
        expect($board)->not->toContain("'{$stage['name']}'");
    }

    foreach (array_unique(Holidays::NATIONAL) as $name) {
        expect($demo)->not->toContain("'{$name}'");
    }

    expect($demo)->toContain("current_setting('demo.holidays')");
});
