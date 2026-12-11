<?php

namespace App\Support\Backups;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Encryption\Encrypter;
use RuntimeException;

class Vault
{
    public const MAGIC = "ERPRESP2\n";

    public const CHUNK = 4194304;

    public const OTHER_KEY = 'Este respaldo se guardó con otra clave de la aplicación (APP_KEY). Para abrirlo, pon esa clave anterior en APP_PREVIOUS_KEYS del archivo .env del servidor.';

    public const BROKEN = 'Este respaldo está incompleto o dañado.';

    private $handle;

    private string $file;

    private $deflate;

    private string $buffer = '';

    private int $sequence = 0;

    private function __construct(private Encrypter $encrypter)
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'vault');
        $this->handle = fopen($this->file, 'wb');
        $this->deflate = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
        fwrite($this->handle, self::MAGIC);
    }

    public static function writer(?Encrypter $encrypter = null): self
    {
        return new self($encrypter ?? self::current());
    }

    public static function current(): Encrypter
    {
        return app('encrypter');
    }

    public function write(string $plain): void
    {
        $this->buffer .= deflate_add($this->deflate, $plain, ZLIB_NO_FLUSH);

        while (strlen($this->buffer) >= self::CHUNK) {
            $this->emit(substr($this->buffer, 0, self::CHUNK));
            $this->buffer = (string) substr($this->buffer, self::CHUNK);
        }
    }

    private function emit(string $chunk): void
    {
        fwrite($this->handle, $this->encrypter->encryptString(pack('N', $this->sequence) . $chunk) . "\n");
        $this->sequence++;
    }

    public function finish(): string
    {
        $this->buffer .= deflate_add($this->deflate, '', ZLIB_FINISH);

        while ($this->buffer !== '') {
            $this->emit(substr($this->buffer, 0, self::CHUNK));
            $this->buffer = (string) substr($this->buffer, self::CHUNK);
        }

        fwrite($this->handle, $this->encrypter->encryptString('END' . pack('N', $this->sequence)) . "\n");
        fclose($this->handle);

        return $this->file;
    }

    public function discard(): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }

        @unlink($this->file);
    }

    public static function store(Filesystem $disk, string $path, string $file): int
    {
        $size = (int) filesize($file);
        $stream = fopen($file, 'rb');

        try {
            $disk->writeStream($path, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }

            @unlink($file);
        }

        return $size;
    }

    public static function open(Filesystem $disk, string $path, ?Encrypter $encrypter = null): string
    {
        $encrypter ??= self::current();
        $stream = $disk->readStream($path);

        if (!is_resource($stream)) {
            throw new RuntimeException('El archivo de este respaldo ya no existe.');
        }

        try {
            $head = (string) fread($stream, strlen(self::MAGIC));

            if ($head !== self::MAGIC) {
                $raw = gzdecode(self::decrypt($encrypter, $head . stream_get_contents($stream)));

                if ($raw === false) {
                    throw new RuntimeException(self::BROKEN);
                }

                return $raw;
            }

            $inflate = inflate_init(ZLIB_ENCODING_GZIP);
            $out = '';
            $sequence = 0;

            while (($line = fgets($stream)) !== false) {
                $plain = self::decrypt($encrypter, rtrim($line, "\n"));

                if (str_starts_with($plain, 'END')) {
                    if (unpack('N', substr($plain, 3))[1] !== $sequence) {
                        throw new RuntimeException(self::BROKEN);
                    }

                    return $out;
                }

                if (unpack('N', substr($plain, 0, 4))[1] !== $sequence) {
                    throw new RuntimeException(self::BROKEN);
                }

                $piece = inflate_add($inflate, substr($plain, 4));

                if ($piece === false) {
                    throw new RuntimeException(self::BROKEN);
                }

                $out .= $piece;
                $sequence++;
            }

            throw new RuntimeException(self::BROKEN);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    public static function recrypt(Filesystem $from, string $source, Encrypter $reader, Filesystem $to, string $target): void
    {
        $stream = $from->readStream($source);

        if (!is_resource($stream)) {
            throw new RuntimeException('El archivo de este respaldo ya no existe.');
        }

        $writer = self::current();
        $file = (string) tempnam(sys_get_temp_dir(), 'vault');
        $out = fopen($file, 'wb');

        try {
            $head = (string) fread($stream, strlen(self::MAGIC));

            if ($head !== self::MAGIC) {
                fwrite($out, $writer->encryptString(self::decrypt($reader, $head . stream_get_contents($stream))));
            } else {
                fwrite($out, self::MAGIC);

                while (($line = fgets($stream)) !== false) {
                    fwrite($out, $writer->encryptString(self::decrypt($reader, rtrim($line, "\n"))) . "\n");
                }
            }

            fclose($out);
            self::store($to, $target, $file);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }

            if (is_resource($out)) {
                fclose($out);
            }

            @unlink($file);
        }
    }

    private static function decrypt(Encrypter $encrypter, string $payload): string
    {
        try {
            return $encrypter->decryptString($payload);
        } catch (DecryptException $e) {
            throw new RuntimeException(str_contains($e->getMessage(), 'MAC') ? self::OTHER_KEY : self::BROKEN);
        }
    }

    public static function keyId(?string $raw = null): string
    {
        return substr(hash_hmac('sha256', 'erp-saas-respaldos', $raw ?? self::current()->getKey()), 0, 12);
    }

    public static function previousKeyIds(): array
    {
        return array_map(fn (string $raw) => self::keyId($raw), self::current()->getPreviousKeys());
    }

    public static function opens(?string $keyId): ?bool
    {
        if ($keyId === null || $keyId === '') {
            return null;
        }

        return $keyId === self::keyId() || in_array($keyId, self::previousKeyIds(), true);
    }
}
