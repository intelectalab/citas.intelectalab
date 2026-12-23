<?php

namespace App\Support\Backups;

use App\Models\Backup;
use App\Platform\AllTenants;
use App\Support\Files;
use App\Support\Rls;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class Attachments
{
    public const MANIFEST = 'files.json';

    public const VERSION = 2;

    public static function owner(?string $tenantId): string
    {
        return $tenantId ?: 'platform';
    }

    public static function blobs(?string $tenantId): string
    {
        return 'backups/' . self::owner($tenantId) . '/blobs';
    }

    public static function blob(?string $tenantId, string $hash): string
    {
        return self::blobs($tenantId) . '/' . substr($hash, 0, 2) . "/{$hash}";
    }

    public static function shared(Backup $backup): bool
    {
        return (bool) $backup->files_path && str_ends_with((string) $backup->files_path, '/' . self::MANIFEST);
    }

    public static function parse(?string $json): array
    {
        $data = json_decode((string) $json, true);

        if (!is_array($data)) {
            return ['folders' => [], 'files' => []];
        }

        if (($data['version'] ?? null) === self::VERSION && is_array($data['files'] ?? null)) {
            return ['folders' => array_values((array) ($data['folders'] ?? [])), 'files' => $data['files']];
        }

        $files = [];

        foreach ($data as $relative => $entry) {
            $files[StoredFolders::LEGACY . "/{$relative}"] = $entry;
        }

        return ['folders' => [StoredFolders::LEGACY], 'files' => $files];
    }

    public static function encode(array $folders, array $files): string
    {
        return json_encode(['version' => self::VERSION, 'folders' => array_values($folders), 'files' => (object) $files], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function document(Backup $backup): array
    {
        $disk = Files::disk();

        return self::parse(self::shared($backup) && $disk->exists($backup->files_path) ? $disk->get($backup->files_path) : null);
    }

    public static function manifest(Backup $backup): array
    {
        return self::document($backup)['files'];
    }

    public static function folders(Backup $backup): array
    {
        if (self::shared($backup)) {
            return self::document($backup)['folders'];
        }

        return $backup->tenant_id ? [StoredFolders::LEGACY] : [];
    }

    public static function files(Backup $backup): array
    {
        if (!$backup->files_path) {
            return [];
        }

        $list = [];

        if (self::shared($backup)) {
            foreach (self::manifest($backup) as $key => $entry) {
                $list[$key] = self::blob($backup->tenant_id, $entry['hash']);
            }

            return $list;
        }

        foreach (Files::disk()->allFiles($backup->files_path) as $file) {
            $list[StoredFolders::LEGACY . substr($file, strlen($backup->files_path))] = $file;
        }

        return $list;
    }

    public static function capture(Backup $backup, string $directory): array
    {
        $disk = Files::disk();
        $tenantId = $backup->tenant_id;
        $known = self::latestManifest($backup);
        $sources = StoredFolders::files($tenantId);
        $manifest = [];
        $written = 0;
        $total = 0;

        foreach ($sources as $key => $file) {
            try {
                $size = (int) $disk->size($file);
                $modified = (int) $disk->lastModified($file);
                $previous = $known[$key] ?? null;

                if ($previous && (int) $previous['size'] === $size && (int) ($previous['modified'] ?? -1) === $modified && $disk->exists(self::blob($tenantId, $previous['hash']))) {
                    $manifest[$key] = ['hash' => $previous['hash'], 'size' => $size, 'modified' => $modified, 'owned' => false];
                    $total += $size;
                    continue;
                }

                [$hash, $added] = self::keep($disk, $file, $tenantId);
            } catch (\Throwable $e) {
                if ($disk->exists($file)) {
                    throw $e;
                }

                continue;
            }

            $manifest[$key] = ['hash' => $hash, 'size' => $size, 'modified' => $modified, 'owned' => $added];
            $written += $added ? $size : 0;
            $total += $size;
        }

        foreach ($manifest as $key => $entry) {
            if (!$entry['owned'] && !$disk->exists(self::blob($tenantId, $entry['hash']))) {
                [, $added] = self::keep($disk, $sources[$key], $tenantId);
                $manifest[$key]['owned'] = $added;
                $written += $added ? $entry['size'] : 0;
            }
        }

        $path = "{$directory}/" . self::MANIFEST;
        $disk->put($path, self::encode(array_keys(StoredFolders::of($tenantId)), $manifest));

        return ['path' => $path, 'written' => $written, 'total' => $total];
    }

    public static function restore(Backup $backup): void
    {
        $disk = Files::disk();
        $tenantId = $backup->tenant_id;
        $folders = self::folders($backup);
        $referenced = $tenantId ? StoredFolders::referenced($tenantId) : [];
        $wanted = [];
        $failed = 0;

        foreach (self::files($backup) as $key => $file) {
            $rule = StoredFolders::rule($key, $tenantId);

            if ($rule === null) {
                continue;
            }

            $target = StoredFolders::path($key, $tenantId);

            if (in_array($rule, [StoredFolders::LINKED, StoredFolders::HISTORY], true) && !isset($referenced[$target])) {
                continue;
            }

            $wanted[$target] = true;

            if (in_array($rule, [StoredFolders::HISTORY, StoredFolders::SHARED], true) && $disk->exists($target)) {
                continue;
            }

            try {
                self::copy($disk, $file, $disk, $target);
            } catch (\Throwable $e) {
                report($e);
                $failed++;
            }
        }

        if ($failed) {
            throw new RuntimeException("No se pudieron reponer {$failed} archivos del respaldo {$backup->id}.");
        }

        $newer = $tenantId ? StoredFolders::newerProfessionals($tenantId, $backup->created_at) : [];

        foreach ($folders as $folder) {
            if (!in_array(StoredFolders::of($tenantId)[$folder] ?? null, [StoredFolders::MIRROR, StoredFolders::LINKED], true)) {
                continue;
            }

            foreach ($disk->allFiles(StoredFolders::root($folder, $tenantId)) as $file) {
                if (!isset($wanted[$file]) && !isset($referenced[$file]) && !isset($newer[substr($file, 0, (int) strrpos($file, '.'))])) {
                    $disk->delete($file);
                }
            }
        }
    }

    private static function keep(Filesystem $disk, string $file, ?string $tenantId): array
    {
        $stream = $disk->readStream($file);

        if (!is_resource($stream)) {
            throw new RuntimeException("No se pudo leer {$file}.");
        }

        $copy = fopen('php://temp/maxmemory:2097152', 'w+b');
        $context = hash_init('sha256');

        try {
            while (!feof($stream)) {
                $piece = (string) fread($stream, 1048576);
                hash_update($context, $piece);
                fwrite($copy, $piece);
            }

            $hash = hash_final($context);
            $target = self::blob($tenantId, $hash);

            if ($disk->exists($target)) {
                return [$hash, false];
            }

            rewind($copy);
            self::write($disk, $target, $copy);

            return [$hash, true];
        } finally {
            fclose($stream);

            if (is_resource($copy)) {
                fclose($copy);
            }
        }
    }

    private static function latestManifest(Backup $backup): array
    {
        $previous = AllTenants::query(Backup::class, fn ($q) => self::own($q, $backup->tenant_id)
            ->where('id', '<>', $backup->id)->whereIn('status', [Backup::READY, Backup::INCOMPATIBLE])
            ->where('files_path', 'like', '%/' . self::MANIFEST)->orderByDesc('created_at')->first());

        return $previous ? self::manifest($previous) : [];
    }

    public static function release(Backup $backup): void
    {
        if (!self::shared($backup)) {
            return;
        }

        $owned = array_filter(self::manifest($backup), fn ($entry) => !empty($entry['owned']));

        if ($owned === []) {
            return;
        }

        $tenantId = $backup->tenant_id;
        $disk = Files::disk();
        $others = AllTenants::query(Backup::class, fn ($q) => self::own($q, $tenantId)
            ->where('id', '<>', $backup->id)->where('files_path', 'like', '%/' . self::MANIFEST)->orderBy('created_at')->get());
        $busy = $others->contains(fn (Backup $b) => in_array($b->status, [Backup::QUEUED, Backup::RUNNING], true));
        $manifests = $others->mapWithKeys(fn (Backup $b) => [$b->id => self::manifest($b)])->all();
        $hashes = [];

        foreach ($owned as $entry) {
            $hashes[$entry['hash']] = (int) $entry['size'];
        }

        $moved = [];

        foreach ($hashes as $hash => $size) {
            $heir = null;

            foreach ($others as $other) {
                foreach ($manifests[$other->id] as $relative => $entry) {
                    if ($entry['hash'] === $hash) {
                        $heir = [$other->id, $relative];
                        break 2;
                    }
                }
            }

            if ($heir) {
                $manifests[$heir[0]][$heir[1]]['owned'] = true;
                $moved[$heir[0]] = ($moved[$heir[0]] ?? 0) + $size;
            } elseif (!$busy) {
                $disk->delete(self::blob($tenantId, $hash));
            }
        }

        foreach ($moved as $id => $bytes) {
            $other = $others->firstWhere('id', $id);
            $disk->put($other->files_path, self::encode(self::folders($other), $manifests[$id]));
            Rls::bypass(fn () => DB::table('backups')->where('id', $id)->increment('size_bytes', $bytes));
        }
    }

    public static function sweep(?string $tenantId): int
    {
        $disk = Files::disk();
        $root = self::blobs($tenantId);

        if (!$disk->directoryExists($root)) {
            return 0;
        }

        $backups = AllTenants::query(Backup::class, fn ($q) => self::own($q, $tenantId)->get());

        if ($backups->contains(fn (Backup $b) => in_array($b->status, [Backup::QUEUED, Backup::RUNNING], true))) {
            return 0;
        }

        $used = [];

        foreach ($backups as $backup) {
            foreach (self::manifest($backup) as $entry) {
                $used[$entry['hash']] = true;
            }
        }

        $limit = now()->subMinutes(TenantBackups::STUCK_MINUTES)->getTimestamp();
        $deleted = 0;

        foreach ($disk->allFiles($root) as $file) {
            if (!isset($used[basename($file)]) && $disk->lastModified($file) < $limit) {
                $disk->delete($file);
                $deleted++;
            }
        }

        return $deleted;
    }

    public static function copy(Filesystem $from, string $source, Filesystem $to, string $target): void
    {
        $stream = $from->readStream($source);

        if (!is_resource($stream)) {
            throw new RuntimeException("No se pudo leer {$source}.");
        }

        try {
            self::write($to, $target, $stream);
        } finally {
            if (get_resource_type($stream) !== 'Unknown') {
                fclose($stream);
            }
        }
    }

    private static function own($query, ?string $tenantId)
    {
        return $tenantId
            ? $query->where('scope', Backup::TENANT)->where('tenant_id', $tenantId)
            : $query->where('scope', Backup::PLATFORM)->whereNull('tenant_id');
    }

    private static function write(Filesystem $disk, string $target, $stream): void
    {
        if ($disk->writeStream($target, $stream) === false) {
            throw new RuntimeException("No se pudo guardar {$target}.");
        }
    }
}
