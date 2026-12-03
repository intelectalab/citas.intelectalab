<?php

namespace App\Support;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;

class Files
{
    private static array $temporary = [];

    public static function cloud(): bool
    {
        $default = (string) config('filesystems.default');
        $disk = (array) config('filesystems.disks.' . $default, []);

        return ($disk['driver'] ?? null) === 's3'
            && filled($disk['key'] ?? null) && filled($disk['secret'] ?? null) && filled($disk['bucket'] ?? null)
            && class_exists(\League\Flysystem\AwsS3V3\AwsS3V3Adapter::class);
    }

    public static function name(): string
    {
        return self::cloud() ? (string) config('filesystems.default') : 'local';
    }

    public static function disk(): FilesystemAdapter
    {
        return Storage::disk(self::name());
    }

    public static function serve(string $path, array $headers = [])
    {
        if (!self::cloud()) {
            return response()->file(Storage::disk('local')->path($path), $headers);
        }

        return Storage::disk(self::name())->response($path, null, $headers);
    }

    public static function localPath(string $path): string
    {
        if (!self::cloud()) {
            return Storage::disk('local')->path($path);
        }

        $temp = tempnam(sys_get_temp_dir(), 'files-') . '.' . (pathinfo($path, PATHINFO_EXTENSION) ?: 'bin');
        file_put_contents($temp, (string) self::disk()->get($path));

        if (!self::$temporary) {
            register_shutdown_function(fn () => array_map(fn ($file) => @unlink($file), self::$temporary));
        }

        self::$temporary[] = $temp;

        return $temp;
    }
}
