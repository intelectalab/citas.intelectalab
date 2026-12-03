<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class Uploads
{
    public const INFECTED = 'El archivo parece tener un virus y no se guardó. Revísalo con tu antivirus y vuelve a subirlo.';

    public const UNAVAILABLE = 'No pudimos revisar el archivo en este momento. Intenta de nuevo en unos minutos.';

    public const MISMATCH = 'El archivo no coincide con su tipo: sube una foto (PNG, JPG o WEBP) o un PDF.';

    private const SIGNATURES = [
        'png'  => ["\x89PNG\r\n\x1a\n"],
        'jpg'  => ["\xFF\xD8\xFF"],
        'jpeg' => ["\xFF\xD8\xFF"],
        'gif'  => ['GIF87a', 'GIF89a'],
        'pdf'  => ['%PDF-'],
        'zip'  => ["PK\x03\x04"],
        'docx' => ["PK\x03\x04"],
        'xlsx' => ["PK\x03\x04"],
        'doc'  => ["\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"],
    ];

    public static ?\Closure $scanner = null;

    public static function extension(UploadedFile $file, string $fallback = 'bin'): string
    {
        $guessed = strtolower((string) $file->guessExtension());

        return preg_match('/^[a-z0-9]{1,5}$/', $guessed) ? ($guessed === 'jpeg' ? 'jpg' : $guessed) : $fallback;
    }

    public static function matches(string $bytes, string $extension): bool
    {
        $extension = strtolower($extension);

        if ($extension === 'webp') {
            return str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP';
        }

        if ($extension === 'heic') {
            return substr($bytes, 4, 4) === 'ftyp';
        }

        foreach (self::SIGNATURES[$extension] ?? [] as $signature) {
            if (str_starts_with($bytes, $signature)) {
                return true;
            }
        }

        return !isset(self::SIGNATURES[$extension]);
    }

    public static function assertBytes(string $bytes, string $extension, string $field): void
    {
        if (!self::matches($bytes, $extension)) {
            throw ValidationException::withMessages([$field => self::MISMATCH]);
        }

        self::assertClean($bytes, $field);
    }

    public static function assertFile(UploadedFile $file, string $field): void
    {
        $path = $file->getRealPath();
        $head = $path ? (string) @file_get_contents($path, false, null, 0, 16) : '';
        $extension = self::extension($file, '');

        if ($extension !== '' && $head !== '' && !self::matches($head, $extension)) {
            throw ValidationException::withMessages([$field => self::MISMATCH]);
        }

        if ($path) {
            self::assertClean((string) @file_get_contents($path), $field);
        }
    }

    public static function enabled(): bool
    {
        return self::$scanner !== null || config('security.antivirus.driver', 'off') === 'clamav';
    }

    public static function assertClean(string $bytes, string $field): void
    {
        if (!self::enabled()) {
            return;
        }

        $result = self::scan($bytes);

        if ($result === 'infected') {
            throw ValidationException::withMessages([$field => self::INFECTED]);
        }

        if ($result === 'error' && config('security.antivirus.block_when_unavailable')) {
            throw ValidationException::withMessages([$field => self::UNAVAILABLE]);
        }
    }

    public static function scan(string $bytes): string
    {
        if (self::$scanner) {
            return (string) (self::$scanner)($bytes);
        }

        if (config('security.antivirus.driver') !== 'clamav') {
            return 'clean';
        }

        try {
            $socket = @fsockopen((string) config('security.antivirus.host'), (int) config('security.antivirus.port'), $code, $message, (int) config('security.antivirus.timeout', 10));

            if (!$socket) {
                ErrorLogs::capture(new \RuntimeException('El antivirus no respondió: el archivo se guardó sin revisar.'));

                return 'error';
            }

            stream_set_timeout($socket, (int) config('security.antivirus.timeout', 10));
            fwrite($socket, "zINSTREAM\0");

            foreach (str_split($bytes, 8192) as $chunk) {
                fwrite($socket, pack('N', strlen($chunk)) . $chunk);
            }

            fwrite($socket, pack('N', 0));
            $reply = trim((string) stream_get_contents($socket));
            fclose($socket);

            return match (true) {
                str_ends_with($reply, 'OK')    => 'clean',
                str_contains($reply, 'FOUND')  => 'infected',
                default                        => 'error',
            };
        } catch (\Throwable $e) {
            ErrorLogs::capture($e);

            return 'error';
        }
    }
}
