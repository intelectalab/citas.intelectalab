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
use Illuminate\Support\Str;
use RuntimeException;

class OffsiteCopy
{
    public const KIND = 'backup_storage';

    public const PROVIDER = 's3';

    public const KEEP_DAYS = 30;

    public const KEEP_NEWEST = 7;

    public const KEY_NOTICE = 'Guarda la clave de la aplicación (APP_KEY, en el archivo .env del servidor) en un lugar fuera de este servidor. Las copias van cifradas con ella: si se pierde el servidor y no tienes la clave, no se pueden abrir.';

    public const LOCAL_NOTICE = 'Tus respaldos solo están en este servidor';

    public const OTHER_KEY = 'Esta copia se hizo con otra clave de la aplicación (APP_KEY). Pasa esa clave con --key, o ponla en APP_PREVIOUS_KEYS del archivo .env.';

    public const OFF = 'La copia fuera del servidor no está encendida. Guarda las claves del almacenamiento en la consola, en Integraciones.';

    public const EXCEL = 'datos.xlsx.enc';

    public const LISTING = Attachments::MANIFEST . '.enc';

    public const LOCKED = 'La clave de la aplicación (APP_KEY) de este servidor cambió y ya no abre las claves del almacenamiento: la copia fuera del servidor está detenida. Vuelve a guardar las claves en Integraciones, o pon la clave anterior en APP_PREVIOUS_KEYS del archivo .env.';

    public const ENV = [
        'bucket'     => 'BACKUPS_S3_BUCKET',
        'region'     => 'BACKUPS_S3_REGION',
        'endpoint'   => 'BACKUPS_S3_ENDPOINT',
        'path_style' => 'BACKUPS_S3_PATH_STYLE',
        'key'        => 'BACKUPS_S3_KEY',
        'secret'     => 'BACKUPS_S3_SECRET',
    ];

    private static function row(): ?object
    {
        if (!Schema::hasTable('platform_integrations')) {
            return null;
        }

        return Rls::bypass(fn () => DB::table('platform_integrations')->where('kind', self::KIND)->first());
    }

    private static function settings(?object $row): array
    {
        if (!$row) {
            return [];
        }

        return is_string($row->settings) ? (json_decode($row->settings, true) ?: []) : (array) $row->settings;
    }

    public static function locked(): bool
    {
        $row = self::row();

        if (!$row || $row->status !== 'active' || !$row->credentials) {
            return false;
        }

        try {
            Crypt::decryptString($row->credentials);
        } catch (\Throwable) {
            return true;
        }

        return false;
    }

    public static function config(): ?array
    {
        $row = self::row();

        if (!$row || $row->status !== 'active') {
            return null;
        }

        $settings = self::settings($row);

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

    public static function save(array $settings, array $secret): void
    {
        $row = self::row();
        $keys = self::settings($row)['key_ids'] ?? [];
        $values = [
            'provider'    => self::PROVIDER,
            'mode'        => 'production',
            'status'      => 'active',
            'settings'    => json_encode($settings + ($keys ? ['key_ids' => $keys] : [])),
            'credentials' => Crypt::encryptString(json_encode($secret)),
            'updated_at'  => now(),
        ];

        Rls::bypass(fn () => $row
            ? DB::table('platform_integrations')->where('id', $row->id)->update($values)
            : DB::table('platform_integrations')->insert($values + ['id' => (string) Str::uuid(), 'kind' => self::KIND, 'created_at' => now()]));
    }

    public static function given(array $options): ?array
    {
        $value = fn (string $field) => trim((string) ($options[$field] ?? '')) ?: trim((string) config("backups.offsite.{$field}", ''));

        $settings = [
            'bucket'     => $value('bucket'),
            'region'     => $value('region') ?: 'us-east-1',
            'endpoint'   => $value('endpoint') ?: null,
            'path_style' => filter_var($value('path_style') ?: false, FILTER_VALIDATE_BOOLEAN),
        ];
        $secret = ['key' => $value('key'), 'secret' => $value('secret')];

        if ($settings['bucket'] === '' && $secret['key'] === '' && $secret['secret'] === '') {
            return null;
        }

        $missing = array_keys(array_filter(['bucket' => $settings['bucket'], 'key' => $secret['key'], 'secret' => $secret['secret']], fn ($v) => $v === ''));

        if ($missing) {
            $names = ['bucket' => '--bucket (o ' . self::ENV['bucket'] . ')', 'key' => '--access-key (o ' . self::ENV['key'] . ')', 'secret' => '--secret-key (o ' . self::ENV['secret'] . ')'];
            throw new RuntimeException('Faltan datos del almacenamiento: ' . implode(', ', array_map(fn ($m) => $names[$m], $missing)) . '.');
        }

        return ['settings' => $settings, 'secret' => $secret];
    }

    public static function ensure(array $options): ?string
    {
        $given = self::given($options);

        if (!$given) {
            return null;
        }

        $current = self::config();

        if ($current && $current['bucket'] === $given['settings']['bucket'] && $current['key'] === $given['secret']['key'] && $current['secret'] === $given['secret']['secret']
            && ($current['region'] ?: 'us-east-1') === $given['settings']['region'] && $current['endpoint'] === $given['settings']['endpoint'] && $current['path_style'] === $given['settings']['path_style']) {
            return null;
        }

        self::save($given['settings'], $given['secret']);

        return $current
            ? 'Se cambiaron las claves del almacenamiento guardadas en este servidor por las que pasaste.'
            : 'Se guardaron las claves del almacenamiento en este servidor (Integraciones de la plataforma), con el bucket ' . $given['settings']['bucket'] . '.';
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
            'key_warning'  => self::keyWarning(),
        ];
    }

    public static function keyWarning(): ?string
    {
        if (self::locked()) {
            return self::LOCKED;
        }

        $row = self::row();

        if (!$row || $row->status !== 'active') {
            return null;
        }

        $current = Vault::keyId();
        $previous = Vault::previousKeyIds();
        $since = now()->subDays(self::KEEP_DAYS);
        $old = collect(self::settings($row)['key_ids'] ?? [])
            ->filter(fn ($at, $id) => $id !== $current && Carbon::parse($at)->gte($since));

        if ($old->isEmpty()) {
            return null;
        }

        $last = Carbon::parse($old->max())->setTimezone('America/Lima');
        $until = $last->copy()->addDays(self::KEEP_DAYS)->format('d/m/Y');
        $date = $last->format('d/m/Y');

        if ($old->keys()->every(fn ($id) => in_array($id, $previous, true))) {
            return "La clave de la aplicación (APP_KEY) cambió. Las copias fuera del servidor hechas hasta el {$date} están cifradas con la clave anterior; este servidor las abre porque esa clave está en APP_PREVIOUS_KEYS. No la quites ni la pierdas hasta el {$until}.";
        }

        return "La clave de la aplicación (APP_KEY) cambió. Las copias fuera del servidor hechas hasta el {$date} solo se abren con la clave anterior, y este servidor ya no la tiene. Ponla en APP_PREVIOUS_KEYS del archivo .env o guárdala fuera del servidor hasta el {$until}: sin ella esas copias no sirven.";
    }

    private static function rememberKey(): void
    {
        $row = self::row();

        if (!$row) {
            return;
        }

        $settings = self::settings($row);
        $keys = (array) ($settings['key_ids'] ?? []);
        $keys[Vault::keyId()] = now()->toIso8601String();
        $settings['key_ids'] = $keys;

        Rls::bypass(fn () => DB::table('platform_integrations')->where('id', $row->id)->update(['settings' => json_encode($settings)]));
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

            if (Vault::previousKeyIds() !== []) {
                Vault::recrypt($local, $backup->path, Vault::current(), $disk, "{$base}/data.json.gz.enc");
            } else {
                self::copy($local, $disk, $backup->path, "{$base}/data.json.gz.enc");
            }

            if ($backup->excel_path) {
                Vault::seal($local, $backup->excel_path, $disk, "{$base}/" . self::EXCEL);
            }

            if ($backup->files_path) {
                self::sealFiles($local, self::inventory($backup, $local), $disk, self::owner($backup->scope, $backup->tenant_id), $base, Attachments::folders($backup));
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
                'key_id'      => Vault::keyId(),
                'encrypted'   => true,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            Rls::bypass(fn () => DB::table('backups')->where('id', $backup->id)->update(['offsite_at' => now()]));
            self::rememberKey();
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

    private static function owner(string $scope, ?string $tenantId): string
    {
        return $scope . '/' . Attachments::owner($tenantId);
    }

    private static function inventory(Backup $backup, Filesystem $local): array
    {
        $saved = Attachments::manifest($backup);
        $items = [];

        foreach (Attachments::files($backup) as $key => $file) {
            $items[$key] = [
                'source' => $file,
                'hash'   => $saved[$key]['hash'] ?? self::digest($local, $file),
                'size'   => (int) ($saved[$key]['size'] ?? $local->size($file)),
            ];
        }

        return $items;
    }

    private static function digest(Filesystem $disk, string $file): string
    {
        $stream = $disk->readStream($file);

        if (!is_resource($stream)) {
            throw new RuntimeException("No se pudo leer {$file}.");
        }

        try {
            $context = hash_init('sha256');
            hash_update_stream($context, $stream);

            return hash_final($context);
        } finally {
            fclose($stream);
        }
    }

    private static function sealFiles(Filesystem $from, array $items, Filesystem $to, string $owner, string $base, array $folders): void
    {
        $files = [];

        foreach ($items as $key => $item) {
            $blob = Vault::label($item['hash']);

            if (!$to->exists("{$owner}/blobs/{$blob}")) {
                Vault::seal($from, $item['source'], $to, "{$owner}/blobs/{$blob}", $item['check'] ?? null);
            }

            $files[$key] = ['hash' => $item['hash'], 'size' => $item['size'], 'blob' => $blob];
        }

        Vault::sealText(Attachments::encode($folders, $files), $to, "{$base}/" . self::LISTING);
    }

    private static function listing(Filesystem $disk, string $directory, Encrypter $reader): ?array
    {
        if ($disk->exists("{$directory}/" . self::LISTING)) {
            return Attachments::parse(Vault::open($disk, "{$directory}/" . self::LISTING, $reader));
        }

        $plain = "{$directory}/" . Attachments::MANIFEST;

        return $disk->exists($plain) ? Attachments::parse($disk->get($plain)) : null;
    }

    private static function encryptOld(array $entry): array
    {
        $disk = self::disk();
        $base = $entry['directory'];
        $owner = self::owner($entry['scope'], $entry['tenant_id'] ?? null);

        if (($entry['key_id'] ?? null) !== Vault::keyId()) {
            Vault::recrypt($disk, "{$base}/data.json.gz.enc", Vault::current(), $disk, "{$base}/data.json.gz.enc");
        }

        if ($disk->exists("{$base}/datos.xlsx")) {
            Vault::seal($disk, "{$base}/datos.xlsx", $disk, "{$base}/" . self::EXCEL, self::digest($disk, "{$base}/datos.xlsx"));
        }

        if ($disk->exists("{$base}/" . Attachments::MANIFEST)) {
            $saved = Attachments::parse($disk->get("{$base}/" . Attachments::MANIFEST));
            $items = array_map(fn (array $item) => ['source' => "{$owner}/blobs/{$item['hash']}", 'hash' => $item['hash'], 'size' => (int) $item['size'], 'check' => $item['hash']], $saved['files']);
            self::sealFiles($disk, $items, $disk, $owner, $base, $saved['folders']);
        } elseif (($loose = $disk->allFiles("{$base}/files")) !== []) {
            $items = [];

            foreach ($loose as $file) {
                $hash = self::digest($disk, $file);
                $items[StoredFolders::LEGACY . substr($file, strlen("{$base}/files"))] = ['source' => $file, 'hash' => $hash, 'size' => (int) $disk->size($file), 'check' => $hash];
            }

            self::sealFiles($disk, $items, $disk, $owner, $base, [StoredFolders::LEGACY]);
        }

        $entry = ['key_id' => Vault::keyId(), 'encrypted' => true] + $entry;
        $disk->put("{$base}/manifest.json", json_encode(array_diff_key($entry, ['directory' => 0]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $disk->delete(["{$base}/datos.xlsx", "{$base}/" . Attachments::MANIFEST]);
        $disk->deleteDirectory("{$base}/files");

        return $entry;
    }

    private static function copy(Filesystem $from, Filesystem $to, string $source, string $target): void
    {
        $stream = $from->readStream($source);

        if (!is_resource($stream)) {
            throw new RuntimeException("No se pudo leer {$source}.");
        }

        try {
            if ($to->writeStream($target, $stream) === false) {
                throw new RuntimeException("No se pudo guardar {$target}.");
            }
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
        $converted = 0;
        $plain = 0;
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

            $kept = [];

            foreach ($group->values() as $i => $entry) {
                if ($i >= self::KEEP_NEWEST && Carbon::parse($entry['created_at'])->lt($limit)) {
                    $disk->deleteDirectory($entry['directory']);
                    $deleted++;
                    continue;
                }

                if (empty($entry['encrypted'])) {
                    try {
                        $entry = self::encryptOld($entry);
                        $converted++;
                    } catch (\Throwable $e) {
                        report(new RuntimeException("No se pudo cifrar la copia antigua {$entry['id']}: " . $e->getMessage(), 0, $e));
                        $plain++;
                    }
                }

                $kept[] = $entry;
            }

            self::sweepBlobs($disk, self::owner($first['scope'], $first['tenant_id'] ?? null), $kept);
        }

        if ($converted > 0) {
            self::rememberKey();
            IntegrationLog::write(null, self::KIND, self::PROVIDER, 'send', true, "Copias antiguas que se cifraron: {$converted}.");
        }

        if ($plain > 0) {
            IntegrationLog::write(null, self::KIND, self::PROVIDER, 'send', false, "Quedan {$plain} copias antiguas con archivos sin cifrar fuera del servidor. Se vuelve a intentar cada noche.");
        }

        return $deleted;
    }

    private static function sweepBlobs(Filesystem $disk, string $owner, array $kept): void
    {
        $root = "{$owner}/blobs";

        if (!$disk->directoryExists($root)) {
            return;
        }

        $used = [];
        $closed = [];

        foreach ($kept as $entry) {
            if (!empty($entry['encrypted']) && Vault::opens($entry['key_id'] ?? null) === false) {
                $closed[$entry['key_id']] = true;

                continue;
            }

            try {
                $saved = self::listing($disk, $entry['directory'], Vault::current());
            } catch (\Throwable $e) {
                report($e);

                return;
            }

            foreach ($saved['files'] ?? [] as $item) {
                $used[$item['blob'] ?? $item['hash'] ?? ''] = true;
            }
        }

        $limit = now()->subDay()->getTimestamp();

        foreach ($disk->allFiles($root) as $file) {
            $name = substr($file, strlen($root) + 1);

            if (!isset($used[$name]) && !isset($closed[strtok($name, '/')]) && $disk->lastModified($file) < $limit) {
                $disk->delete($file);
            }
        }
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

        $keyId = $entry['key_id'] ?? null;

        if ($key && $keyId && Vault::keyId(self::encrypter($key)->getKey()) !== $keyId) {
            throw new RuntimeException('La clave que pasaste con --key no es la clave con que se hizo esta copia.');
        }

        if (!$key && Vault::opens($keyId) === false) {
            throw new RuntimeException(self::OTHER_KEY);
        }

        $reader = $key ? self::encrypter($key) : Vault::current();

        $backup = AllTenants::query(Backup::class, fn ($q) => $q->find($entry['id']));
        $directory = 'backups/' . ($tenantId ?? 'platform') . '/' . $entry['id'];

        $busy = AllTenants::query(Backup::class, fn ($q) => $q->where('scope', $scope)->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('id', '<>', $entry['id'])->whereIn('status', TenantBackups::BUSY_STATUSES)->exists());

        if ($busy || ($backup && in_array($backup->status, TenantBackups::BUSY_STATUSES, true))) {
            throw new RuntimeException(TenantBackups::BUSY);
        }

        $existed = $local->directoryExists($directory);
        $added = [];

        try {
            try {
                Vault::recrypt($disk, "{$source}/data.json.gz.enc", $reader, $local, "{$directory}/data.json.gz.enc");
            } catch (RuntimeException $e) {
                throw new RuntimeException($e->getMessage() === Vault::OTHER_KEY ? ($key ? 'La clave que pasaste con --key no abre esta copia.' : self::OTHER_KEY) : $e->getMessage(), 0, $e);
            }

            if ($disk->exists("{$source}/" . self::EXCEL)) {
                Vault::unseal($disk, "{$source}/" . self::EXCEL, $reader, $local, "{$directory}/datos.xlsx");
            } elseif ($disk->exists("{$source}/datos.xlsx")) {
                self::copy($disk, $local, "{$source}/datos.xlsx", "{$directory}/datos.xlsx");
            }

            $filesPath = null;
            $saved = self::listing($disk, $source, $reader);

            if ($saved) {
                $manifest = [];
                $blobs = self::owner($scope, $tenantId) . '/blobs';

                foreach ($saved['files'] as $name => $item) {
                    $blob = Attachments::blob($tenantId, $item['hash']);
                    $owned = !$local->exists($blob);

                    if ($owned) {
                        isset($item['blob'])
                            ? Vault::unseal($disk, "{$blobs}/{$item['blob']}", $reader, $local, $blob)
                            : self::copy($disk, $local, "{$blobs}/{$item['hash']}", $blob);
                        $added[] = $blob;
                    }

                    $manifest[$name] = ['hash' => $item['hash'], 'size' => (int) $item['size'], 'modified' => 0, 'owned' => $owned];
                }

                $filesPath = "{$directory}/" . Attachments::MANIFEST;
                $local->put($filesPath, Attachments::encode($saved['folders'], $manifest));
            } else {
                foreach ($disk->allFiles("{$source}/files") as $file) {
                    self::copy($disk, $local, $file, "{$directory}/files/" . substr($file, strlen("{$source}/files/")));
                    $filesPath = "{$directory}/files";
                }
            }
        } catch (\Throwable $e) {
            $local->delete($added);

            if (!$existed) {
                $local->deleteDirectory($directory);
            }

            throw $e instanceof RuntimeException && $e->getMessage() === Vault::OTHER_KEY ? new RuntimeException(Vault::BROKEN, 0, $e) : $e;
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
