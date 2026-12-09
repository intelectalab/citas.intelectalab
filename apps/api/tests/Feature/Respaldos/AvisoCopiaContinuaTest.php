<?php

use App\Models\PlatformSetting;
use App\Support\PlatformMail;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    PlatformMail::$outbox = [];
});

afterEach(function () {
    PlatformMail::$outbox = null;
});

it('avisa al correo de soporte que la copia continua falla', function () {
    PlatformSetting::put(['support_email' => 'soporte@plataforma.test']);

    $this->artisan('pitr:aviso', ['mensaje' => 'la copia de la noche del 2026-12-08 falló'])->assertExitCode(0);

    expect(PlatformMail::$outbox)->toHaveCount(1)
        ->and(PlatformMail::$outbox[0]['to'])->toBe('soporte@plataforma.test')
        ->and(PlatformMail::$outbox[0]['subject'])->toContain('copia continua')
        ->and(PlatformMail::$outbox[0]['body'])->toContain('la copia de la noche del 2026-12-08 falló');
});

it('arma la copia continua fuera del servidor con las claves de Respaldos', function () {
    DB::table('platform_integrations')->insert([
        'id' => (string) Str::uuid(), 'kind' => 'backup_storage', 'provider' => 's3', 'mode' => 'production', 'status' => 'active',
        'settings' => json_encode(['bucket' => 'respaldos-prueba', 'region' => 'auto', 'endpoint' => 'https://cuenta.r2.cloudflarestorage.com/', 'path_style' => true]),
        'credentials' => Crypt::encryptString(json_encode(['key' => 'AKIATEST', 'secret' => 'secreto-de-prueba'])),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->artisan('pitr:s3-env', ['--dias' => 14])
        ->expectsOutput('PGBACKREST_REPO2_S3_BUCKET=respaldos-prueba')
        ->expectsOutput('PGBACKREST_REPO2_S3_ENDPOINT=cuenta.r2.cloudflarestorage.com')
        ->expectsOutput('PGBACKREST_REPO2_S3_KEY_SECRET=secreto-de-prueba')
        ->expectsOutput('PGBACKREST_REPO2_S3_URI_STYLE=path')
        ->expectsOutput('PGBACKREST_REPO2_CIPHER_TYPE=aes-256-cbc')
        ->expectsOutput('PGBACKREST_REPO2_RETENTION_FULL=14')
        ->assertExitCode(0);
});

it('sin claves de Respaldos no arma la copia fuera del servidor', function () {
    $this->artisan('pitr:s3-env')->assertExitCode(1);
});

it('no envía nada si la plataforma no tiene correo de soporte', function () {
    PlatformSetting::put(['support_email' => null]);

    $this->artisan('pitr:aviso', ['mensaje' => 'algo falló'])->assertExitCode(1);

    expect(PlatformMail::$outbox)->toBe([]);
});
