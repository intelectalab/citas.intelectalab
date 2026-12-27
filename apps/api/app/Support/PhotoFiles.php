<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class PhotoFiles
{
    public const MAX_KB = 10240;

    public const RULE = 'file|mimes:jpg,jpeg,png,webp|max:' . self::MAX_KB;

    public const TOP = 1600;

    public const SMALL = 640;

    public static function messages(string $field): array
    {
        return [
            "{$field}.required" => 'Elige una foto.',
            "{$field}.file"     => 'Sube la foto en JPG, PNG o WEBP.',
            "{$field}.mimes"    => 'Sube la foto en JPG, PNG o WEBP.',
            "{$field}.max"      => 'La foto pesa más de 10 MB. Usa una más liviana.',
            "{$field}.uploaded" => 'La foto no terminó de subir. Prueba con una más liviana.',
        ];
    }

    public static function store(UploadedFile $file, string $field, string $base): string
    {
        Uploads::assertFile($file, $field);

        return self::write((string) file_get_contents((string) $file->getRealPath()), $field, $base);
    }

    public static function write(string $bytes, string $field, string $base): string
    {
        $image = self::read($bytes, $field);
        $path = "{$base}.webp";
        Files::disk()->put($path, SiteImages::webp($image, min(self::TOP, imagesx($image))));
        Files::disk()->put(self::smallPath($path), SiteImages::webp($image, min(self::SMALL, imagesx($image))));

        return $path;
    }

    public static function rewrite(string $path, string $base): string
    {
        $bytes = Files::disk()->exists($path) ? (string) Files::disk()->get($path) : '';

        if ($bytes === '') {
            return $path;
        }

        try {
            $clean = self::write($bytes, 'photo', $base);
        } catch (ValidationException) {
            return $path;
        }

        if ($clean !== $path) {
            Files::disk()->delete($path);
        }

        return $clean;
    }

    public static function read(string $bytes, string $field): \GdImage
    {
        try {
            return SiteImages::read($bytes);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages([$field => collect($e->errors())->flatten()->first()]);
        }
    }

    public static function smallPath(string $path): string
    {
        return preg_replace('/\.webp$/', '-' . self::SMALL . '.webp', $path);
    }

    public static function sized(string $path, ?string $size): string
    {
        $small = self::smallPath($path);

        return $size === (string) self::SMALL && $small !== $path && Files::disk()->exists($small) ? $small : $path;
    }

    public static function delete(?string ...$paths): void
    {
        foreach (array_filter($paths) as $path) {
            Files::disk()->delete(array_unique([$path, self::smallPath($path)]));
        }
    }
}
