<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReviewPhoto
{
    public const MAX_KB = 5120;

    public const MAX_SIDE = 1600;

    public const RULE = 'file|mimes:jpg,jpeg,png,webp|max:' . self::MAX_KB;

    public const MESSAGES = [
        'photo.max'   => 'La foto pesa más de 5 MB. Usa una más liviana.',
        'photo.mimes' => 'Sube la foto en JPG, PNG o WEBP.',
        'photo.file'  => 'Sube la foto en JPG, PNG o WEBP.',
    ];

    public static function folder(string $tenantId): string
    {
        return "care-records/{$tenantId}/resenas";
    }

    public static function save(string $tenantId, object $survey, UploadedFile $file): string
    {
        $bytes = self::clean((string) $file->getRealPath());
        $path = self::folder($tenantId) . "/{$survey->id}-" . Str::lower(Str::random(8)) . '.jpg';
        Files::disk()->put($path, $bytes);
        $previous = DB::table('surveys')->where('id', $survey->id)->value('photo_path');
        DB::table('surveys')->where('id', $survey->id)->update(['photo_path' => $path, 'updated_at' => now()]);

        if ($previous && $previous !== $path) {
            Files::disk()->delete($previous);
        }

        Marketplace::touch($tenantId);

        return $path;
    }

    public static function remove(string $tenantId, object $survey): void
    {
        $previous = DB::table('surveys')->where('id', $survey->id)->value('photo_path');

        if (!$previous) {
            return;
        }

        DB::table('surveys')->where('id', $survey->id)->update(['photo_path' => null, 'updated_at' => now()]);
        Files::disk()->delete($previous);
        Marketplace::touch($tenantId);
    }

    public static function clean(string $absolute): string
    {
        $raw = (string) file_get_contents($absolute);

        if (!function_exists('imagecreatefromstring')) {
            return $raw;
        }

        $image = @imagecreatefromstring($raw);

        if ($image === false) {
            throw \Illuminate\Validation\ValidationException::withMessages(['photo' => 'No pudimos leer esa foto. Prueba con otra en JPG, PNG o WEBP.']);
        }

        $image = self::upright($image, $raw);
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, self::MAX_SIDE / max($width, $height, 1));
        $canvas = imagecreatetruecolor(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, imagesx($canvas), imagesy($canvas), $width, $height);
        ob_start();
        imagejpeg($canvas, null, 85);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);
        imagedestroy($canvas);

        return $bytes;
    }

    private static function upright(\GdImage $image, string $raw): \GdImage
    {
        if (!function_exists('exif_read_data') || !str_starts_with($raw, "\xFF\xD8")) {
            return $image;
        }

        $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($raw));
        $angle = [3 => 180, 6 => -90, 8 => 90][(int) ($exif['Orientation'] ?? 1)] ?? 0;

        if ($angle === 0) {
            return $image;
        }

        $rotated = imagerotate($image, $angle, 0);

        return $rotated instanceof \GdImage ? $rotated : $image;
    }
}
