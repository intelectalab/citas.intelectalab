<?php

namespace App\Support\Backups;

use App\Models\Backup;
use App\Models\User;
use App\Platform\AllTenants;
use App\Support\Files;
use App\Support\IntegrationLog;
use App\Support\Rls;
use Illuminate\Encryption\Encrypter;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class OffsiteCopy
{
    public const KIND = 'backup_storage';

    public const PROVIDER = 's3';

    public const KEEP_DAYS = 30;

    public const KEEP_NEWEST = 7;

    public const KEY_NOTICE = 'Guarda la clave de la aplicación (APP_KEY, en el archivo .env del servidor) en un lugar fuera de este servidor. Las copias van cifradas con ella: si se pierde el servidor y no tienes la clave, no se pueden abrir.';

    public const LOCAL_NOTICE = 'Tus respaldos solo están en este servidor';

    public const OFF = 'La copia fuera del servidor no está encendida. Guarda las claves del almacenamiento en la consola, en Integraciones.';

    public static function config(): ?array
    {
        if (!Schema::hasTable('platform_integrations')) {
            return null;
        }

        $row = Rls::bypass(fn () => DB::table('platform_integrations')->where('kind', self::KIND)->where('status', 'active')->first());

        if (!$row) {
            return null;
        }

        $settings = is_string($row->settings) ? (json_decode($row->settings, true) ?: []) : (array) $row->settings;

        try {
            $secret = $row->credentials ? (json_decode(Crypt::decryptString($row->credentials), true) ?: []) : [];
        } catch (\Throwable) {
            return null;
        }

        $config = [
            'bucket'     => $settings['bucket'] ?? null,
            'region'     => $settings['region'] ?? null,
            'endpoint'   => $settings['endpoint'] ?? null,
            'path_style' => (bool) ($settings['path_style'] ?? false),
            'key'        => $secret['key'] ?? null,
            'secret'     => $secret['secret'] ?? null,
            'updated_at' => $row->updated_at,
        ];

        return filled($config['bucket']) && filled($config['key']) && filled($config['secret']) ? $config : null;
    }

    public static function enabled(): bool
    {
        return self::config() !== null;
    }

    public static function disk(): Filesystem
    {
        $config = self::config();

        if (!$config) {
            throw new RuntimeException(self::OFF);
        }

        $fixed = config('filesystems.offsite_disk');

        if ($fixed) {
            return Storage::disk($fixed);
        }

        if (!class_exists(\League\Flysystem\AwsS3V3\AwsS3V3Adapter::class)) {
            throw new RuntimeException('Falta instalar en el servidor la librería league/flysystem-aws-s3-v3.');
        }

        return Storage::build(array_filter([
            'driver'                  => 's3',
            'key'                     => $config['key'],
            'secret'                  => $config['secret'],
            'region'                  => $config['region'] ?: 'us-east-1',
            'bucket'                  => $config['bucket'],
            'endpoint'                => $config['endpoint'],
            'use_path_style_endpoint' => $config['path_style'],
            'throw'                   => true,
            'report'                  => false,
        ], fn ($value) => $value !== null));
    }

    public static function lastPushAt(): ?string
    {
        if (!Schema::hasColumn('backups', 'offsite_at')) {
            return null;
        }

        $last = Rls::bypass(fn () => DB::table('backups')->max('offsite_at'));

        return $last ? Carbon::parse($last)->toIso8601String() : null;
    }

    public static function status(): array
    {
        $enabled = self::enabled();

        return [
            'enabled'      => $enabled,
            'last_push_at' => $enabled ? self::lastPushAt() : null,
            'key_notice'   => $enabled ? self::KEY_NOTICE : null,
        ];
    }

    public static function base(Backup $backup): string
    {
        return $backup->scope . '/' . ($backup->tenant_id ?? 'platform') . '/' . $backup->id;
    }

    public static function push(Backup $backup): void
    {
        if ($backup->status !== Backup::READY || !$backup->path) {
            return;
        }

        $base = self::base($backup);
        $disk = null;

        try {
            $disk = self::disk();
            $local = Files::disk();

            self::copy($local, $disk, $backup->path, "{$base}/data.json.gz.enc");

            if ($backup->excel_path) {
                self::copy($local, $disk, $backup->excel_path, "{$base}/datos.xlsx");
            }

            if ($backup->files_path) {
                foreach ($local->allFiles($backup->files_path) as $file) {
                    self::copy($local, $disk, $file, "{$base}/files/" . substr($file, strlen($backup->files_path) + 1));
                }
            }

            $name = $backup->tenant_id ? (string) Rls::bypass(fn () => DB::table('tenants')->where('id', $backup->tenant_id)->value('name')) : 'Plataforma';

            $disk->put("{$base}/manifest.json", json_encode([
                'id'          => $backup->id,
                'scope'       => $backup->scope,
                'tenant_id'   => $backup->tenant_id,
                'tenant_name' => $name,
                'created_at'  => $backup->created_at->toIso8601String(),
                'size_bytes'  => (int) $backup->size_bytes,
                'migrations'  => (array) $backup->schema_migrations,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            Rls::bypass(fn () => DB::table('backups')->where('id', $backup->id)->update(['offsite_at' => now()]));
        } catch (\Throwable $e) {
            $message = 'No se pudo subir la copia fuera del servidor del respaldo ' . $backup->id . ': ' . $e->getMessage();
            IntegrationLog::write(null, self::KIND, self::PROVIDER, 'send', false, $message);
            report(new RuntimeException($message, 0, $e));

            try {
                $disk?->deleteDirectory($base);
            } catch (\Throwable) {
            }
        }
    }

    private static function copy(Filesystem $from, Filesystem $to, string $source, string $target): void
    {
        $stream = $from->readStream($source);

        if (!is_resource($stream)) {
            throw new RuntimeException("No se pudo leer {$source}.");
        }

        try {
            $to->writeStream($target, $stream);
        } finally {
            if (get_resource_type($stream) !== 'Unknown') {
                fclose($stream);
            }
        }
    }

    public static function pushPending(): array
    {
        $result = ['uploaded' => 0, 'failed' => 0];

        if (!self::enabled() || !Schema::hasColumn('backups', 'offsite_at')) {
            return $result;
        }

        $pending = AllTenants::query(Backup::class, fn ($q) => $q->where('kind', Backup::AUTO)->where('status', Backup::READY)->whereNull('offsite_at')
            ->orderBy('created_at')->get());

        foreach ($pending as $backup) {
            self::push($backup);
            Rls::bypass(fn () => DB::table('backups')->where('id', $backup->id)->whereNotNull('offsite_at')->exists()) ? $result['uploaded']++ : $result['failed']++;
        }

        if ($result['uploaded'] > 0 && $result['failed'] === 0) {
            IntegrationLog::write(null, self::KIND, self::PROVIDER, 'send', true, "Copias subidas fuera del servidor: {$result['uploaded']}.");
        }

        return $result;
    }

    public static function entries(): array
    {
        $disk = self::disk();
        $entries = [];

        foreach (['tenant', 'platform'] as $scope) {
            foreach ($disk->directories($scope) as $owner) {
                foreach ($disk->directories($owner) as $copy) {
                    if (!$disk->exists("{$copy}/manifest.json")) {
                        continue;
                    }

                    $manifest = json_decode((string) $disk->get("{$copy}/manifest.json"), true);

                    if (is_array($manifest) && isset($manifest['id'], $manifest['scope'], $manifest['created_at'])) {
                        $entries[] = $manifest + ['directory' => $copy];
                    }
                }
            }
        }

        usort($entries, fn ($a, $b) => strcmp($b['created_at'], $a['created_at']));

        return $entries;
    }

    public static function find(string $id): ?array
    {
        foreach (self::entries() as $entry) {
            if ($entry['id'] === $id) {
                return $entry;
            }
        }

        return null;
    }

    public static function prune(): int
    {
        if (!self::enabled()) {
            return 0;
        }

        $disk = self::disk();
        $deleted = 0;
        $limit = now()->subDays(self::KEEP_DAYS);

        $purged = self::purgedTenants();

        foreach (collect(self::entries())->groupBy(fn ($e) => $e['scope'] . '|' . ($e['tenant_id'] ?? '')) as $group) {
            $first = $group->first();

            if ($first['scope'] === Backup::TENANT && isset($purged[(string) ($first['tenant_id'] ?? '')])) {
                foreach ($group as $entry) {
                    $disk->deleteDirectory($entry['directory']);
                    $deleted++;
                }

                continue;
            }

            foreach ($group->values()->slice(self::KEEP_NEWEST) as $entry) {
                if (Carbon::parse($entry['created_at'])->lt($limit)) {
                    $disk->deleteDirectory($entry['directory']);
                    $deleted++;
                }
            }
        }

        return $deleted;
    }

    public static function forget(string $tenantId): void
    {
        if (!self::enabled()) {
            return;
        }

        try {
            self::disk()->deleteDirectory(Backup::TENANT . "/{$tenantId}");
        } catch (\Throwable $e) {
            IntegrationLog::write(null, self::KIND, self::PROVIDER, 'send', false, 'No se pudieron borrar las copias fuera del servidor de una empresa purgada: ' . $e->getMessage());
            report($e);
        }
    }

    private static function purgedTenants(): array
    {
        if (!Schema::hasColumn('tenants', 'data_purged_at')) {
            return [];
        }

        return array_fill_keys(Rls::bypass(fn () => DB::table('tenants')->whereNotNull('data_purged_at')->pluck('id')->map(fn ($id) => (string) $id)->all()), true);
    }

    public static function encrypter(string $key): Encrypter
    {
        $key = trim($key);
        $raw = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;
        $cipher = (string) config('app.cipher');

        if ($raw === false || !Encrypter::supported($raw, $cipher)) {
            throw new RuntimeException('La clave que pasaste con --key no tiene el formato de una clave de la aplicación (APP_KEY).');
        }

        return new Encrypter($raw, $cipher);
    }

    public static function bring(array $entry, ?string $key): Backup
    {
        $disk = self::disk();
        $local = Files::disk();
        $source = $entry['directory'];
        $scope = $entry['scope'];
        $tenantId = $scope === Backup::TENANT ? $entry['tenant_id'] : null;

        $encrypted = (string) $disk->get("{$source}/data.json.gz.enc");

        try {
            $plain = $key ? self::encrypter($key)->decryptString($encrypted) : Crypt::decryptString($encrypted);
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            throw new RuntimeException($key
                ? 'La clave que pasaste con --key no abre esta copia.'
                : 'Esta copia no se abre con la clave de esta aplicación. Pasa la clave guardada fuera del servidor con --key.');
        }

        $backup = AllTenants::query(Backup::class, fn ($q) => $q->find($entry['id']));
        $directory = 'backups/' . ($tenantId ?? 'platform') . '/' . $entry['id'];

        $busy = AllTenants::query(Backup::class, fn ($q) => $q->where('scope', $scope)->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('id', '<>', $entry['id'])->whereIn('status', TenantBackups::BUSY_STATUSES)->exists());

        if ($busy || ($backup && in_array($backup->status, TenantBackups::BUSY_STATUSES, true))) {
            throw new RuntimeException(TenantBackups::BUSY);
        }

        $local->put("{$directory}/data.json.gz.enc", Crypt::encryptString($plain));
        unset($plain);

        if ($disk->exists("{$source}/datos.xlsx")) {
            self::copy($disk, $local, "{$source}/datos.xlsx", "{$directory}/datos.xlsx");
        }

        $filesPath = null;

        foreach ($disk->allFiles("{$source}/files") as $file) {
            self::copy($disk, $local, $file, "{$directory}/files/" . substr($file, strlen("{$source}/files/")));
            $filesPath = "{$directory}/files";
        }

        $values = [
            'path'              => "{$directory}/data.json.gz.enc",
            'excel_path'        => $local->exists("{$directory}/datos.xlsx") ? "{$directory}/datos.xlsx" : null,
            'files_path'        => $filesPath,
            'size_bytes'        => (int) ($entry['size_bytes'] ?? 0),
            'schema_migrations' => json_encode((array) ($entry['migrations'] ?? [])),
            'error'             => null,
            'status'            => Backup::RESTORING,
            'offsite_at'        => now(),
            'updated_at'        => now(),
        ];

        Rls::bypass(fn () => $backup
            ? DB::table('backups')->where('id', $backup->id)->update($values)
            : DB::table('backups')->insert($values + [
                'id'         => $entry['id'],
                'scope'      => $scope,
                'tenant_id'  => $tenantId,
                'kind'       => Backup::AUTO,
                'created_at' => $entry['created_at'],
            ]));

        return AllTenants::query(Backup::class, fn ($q) => $q->findOrFail($entry['id']));
    }

    public static function actor(): ?User
    {
        return Rls::bypass(fn () => User::whereNull('tenant_id')->orderBy('created_at')->get()->first(fn (User $user) => $user->isSaasAdmin()));
    }
}
