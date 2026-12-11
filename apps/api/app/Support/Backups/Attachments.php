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

    public static function blobs(string $tenantId): string
    {
        return "backups/{$tenantId}/blobs";
    }

    public static function blob(string $tenantId, string $hash): string
    {
        return self::blobs($tenantId) . '/' . substr($hash, 0, 2) . "/{$hash}";
    }

    public static function shared(Backup $backup): bool
    {
        return (bool) $backup->files_path && str_ends_with((string) $backup->files_path, '/' . self::MANIFEST);
    }

    public static function manifest(Backup $backup): array
    {
        if (!self::shared($backup)) {
            return [];
        }

        $disk = Files::disk();

        if (!$disk->exists($backup->files_path)) {
            return [];
        }

        $data = json_decode((string) $disk->get($backup->files_path), true);

        return is_array($data) ? $data : [];
    }

    public static function files(Backup $backup): array
    {
        if (!$backup->files_path) {
            return [];
        }

        if (self::shared($backup)) {
            $list = [];

            foreach (self::manifest($backup) as $relative => $entry) {
                $list[$relative] = self::blob((string) $backup->tenant_id, $entry['hash']);
            }

            return $list;
        }

        $list = [];

        foreach (Files::disk()->allFiles($backup->files_path) as $file) {
            $list[substr($file, strlen($backup->files_path) + 1)] = $file;
        }

        return $list;
    }

    public static function capture(Backup $backup, string $directory): array
    {
        $disk = Files::disk();
        $tenantId = (string) $backup->tenant_id;
        $source = "care-records/{$tenantId}";
        $known = self::latestManifest($backup);
        $manifest = [];
        $written = 0;
        $total = 0;

        foreach ($disk->allFiles($source) as $file) {
            $relative = substr($file, strlen($source) + 1);
            $size = (int) $disk->size($file);
            $modified = (int) $disk->lastModified($file);
            $previous = $known[$relative] ?? null;

            if ($previous && (int) $previous['size'] === $size && (int) ($previous['modified'] ?? -1) === $modified && $disk->exists(self::blob($tenantId, $previous['hash']))) {
                $manifest[$relative] = ['hash' => $previous['hash'], 'size' => $size, 'modified' => $modified, 'owned' => false];
                $total += $size;
                continue;
            }

            [$hash, $added] = self::keep($disk, $file, $tenantId);
            $manifest[$relative] = ['hash' => $hash, 'size' => $size, 'modified' => $modified, 'owned' => $added];
            $written += $added ? $size : 0;
            $total += $size;
        }

        if ($manifest === []) {
            return ['path' => null, 'written' => 0, 'total' => 0];
        }

        foreach ($manifest as $relative => $entry) {
            if (!$entry['owned'] && !$disk->exists(self::blob($tenantId, $entry['hash']))) {
                [, $added] = self::keep($disk, "{$source}/{$relative}", $tenantId);
                $manifest[$relative]['owned'] = $added;
                $written += $added ? $entry['size'] : 0;
            }
        }

        $path = "{$directory}/" . self::MANIFEST;
        $disk->put($path, json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return ['path' => $path, 'written' => $written, 'total' => $total];
    }

    private static function keep(Filesystem $disk, string $file, string $tenantId): array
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
            $disk->writeStream($target, $copy);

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
        $previous = AllTenants::query(Backup::class, fn ($q) => $q->where('scope', Backup::TENANT)->where('tenant_id', $backup->tenant_id)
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

        $tenantId = (string) $backup->tenant_id;
        $disk = Files::disk();
        $others = AllTenants::query(Backup::class, fn ($q) => $q->where('scope', Backup::TENANT)->where('tenant_id', $tenantId)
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
            $disk->put($other->files_path, json_encode($manifests[$id], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            Rls::bypass(fn () => DB::table('backups')->where('id', $id)->increment('size_bytes', $bytes));
        }
    }

    public static function sweep(string $tenantId): int
    {
        $disk = Files::disk();
        $root = self::blobs($tenantId);

        if (!$disk->directoryExists($root)) {
            return 0;
        }

        $backups = AllTenants::query(Backup::class, fn ($q) => $q->where('scope', Backup::TENANT)->where('tenant_id', $tenantId)->get());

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
            $to->writeStream($target, $stream);
        } finally {
            if (get_resource_type($stream) !== 'Unknown') {
                fclose($stream);
            }
        }
    }
}
