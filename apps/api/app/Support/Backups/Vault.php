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
        $this->append($this->encrypter->encryptString(pack('N', $this->sequence) . $chunk) . "\n");
        $this->sequence++;
    }

    private function append(string $line): void
    {
        if (fwrite($this->handle, $line) !== strlen($line)) {
            throw new RuntimeException('No hay espacio en el servidor para cifrar el respaldo.');
        }
    }

    public function finish(): string
    {
        $this->buffer .= deflate_add($this->deflate, '', ZLIB_FINISH);

        while ($this->buffer !== '') {
            $this->emit(substr($this->buffer, 0, self::CHUNK));
            $this->buffer = (string) substr($this->buffer, self::CHUNK);
        }

        $this->append($this->encrypter->encryptString('END' . pack('N', $this->sequence)) . "\n");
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
            if ($disk->writeStream($path, $stream) === false) {
                throw new RuntimeException("No se pudo guardar {$path}.");
            }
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
        $out = '';

        self::read($disk, $path, $encrypter ?? self::current(), function (string $piece) use (&$out) {
            $out .= $piece;
        });

        return $out;
    }

    public static function seal(Filesystem $from, string $source, Filesystem $to, string $target, ?string $hash = null): void
    {
        $stream = $from->readStream($source);

        if (!is_resource($stream)) {
            throw new RuntimeException("No se pudo leer {$source}.");
        }

        $vault = self::writer();
        $context = hash_init('sha256');

        try {
            while (!feof($stream)) {
                $piece = fread($stream, 1048576);

                if ($piece === false) {
                    throw new RuntimeException("No se pudo leer {$source}.");
                }

                hash_update($context, $piece);
                $vault->write($piece);
            }

            if ($hash !== null && hash_final($context) !== $hash) {
                throw new RuntimeException("El archivo {$source} está incompleto o dañado.");
            }

            self::store($to, $target, $vault->finish());
        } finally {
            fclose($stream);
            $vault->discard();
        }
    }

    public static function sealText(string $text, Filesystem $to, string $target): void
    {
        $vault = self::writer();

        try {
            $vault->write($text);
            self::store($to, $target, $vault->finish());
        } finally {
            $vault->discard();
        }
    }

    public static function unseal(Filesystem $from, string $source, Encrypter $reader, Filesystem $to, string $target): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'vault');
        $out = fopen($file, 'wb');

        try {
            self::read($from, $source, $reader, function (string $piece) use ($out) {
                if (fwrite($out, $piece) !== strlen($piece)) {
                    throw new RuntimeException('No hay espacio en el servidor para abrir un archivo de la copia.');
                }
            });

            fclose($out);
            self::store($to, $target, $file);
        } finally {
            if (is_resource($out)) {
                fclose($out);
            }

            @unlink($file);
        }
    }

    private static function read(Filesystem $disk, string $path, Encrypter $encrypter, callable $sink): void
    {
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

                $sink($raw);

                return;
            }

            $inflate = inflate_init(ZLIB_ENCODING_GZIP);
            $sequence = 0;

            while (($line = fgets($stream)) !== false) {
                $plain = self::decrypt($encrypter, rtrim($line, "\n"));

                if (str_starts_with($plain, 'END')) {
                    if (unpack('N', substr($plain, 3))[1] !== $sequence) {
                        throw new RuntimeException(self::BROKEN);
                    }

                    return;
                }

                if (unpack('N', substr($plain, 0, 4))[1] !== $sequence) {
                    throw new RuntimeException(self::BROKEN);
                }

                $piece = inflate_add($inflate, substr($plain, 4));

                if ($piece === false) {
                    throw new RuntimeException(self::BROKEN);
                }

                $sink($piece);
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

    public static function label(string $hash): string
    {
        return self::keyId() . '/' . hash_hmac('sha256', "erp-saas-archivo:{$hash}", self::current()->getKey());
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
