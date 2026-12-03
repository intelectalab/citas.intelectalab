<?php

namespace App\Support;

class PersonalData
{
    public const EMAIL = '[correo]';

    public const NUMBER = '[número]';

    public const HIDDEN = '[oculto]';

    private const NAME_KEYS = 'first_name|last_name|full_name|name|nombre|nombres|apellido|apellidos|email|correo|phone|telefono|teléfono|celular|document_number|documento|dni|ruc|address|direccion|dirección|to_name|to_address|customer_name|holder|titular|password|contraseña|token';

    public static function mask(?string $text): string
    {
        $text = (string) $text;

        if ($text === '') {
            return '';
        }

        $text = preg_replace('/[A-Za-z0-9._%+\-]+(?:@|%40)[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/u', self::EMAIL, $text) ?? $text;
        $text = preg_replace('/\b(Key|Clave) \(([^)]*)\)=\((.*?)\)/u', '$1 ($2)=(' . self::HIDDEN . ')', $text) ?? $text;
        $text = preg_replace('/\bDETAIL:.*$/mu', 'DETAIL: ' . self::HIDDEN, $text) ?? $text;
        $text = preg_replace('/(["\']\b(?:' . self::NAME_KEYS . ')\b["\']\s*(?:=>|=|:)\s*|\b(?:' . self::NAME_KEYS . ')\b\s*(?:=>|=)\s*)("[^"]*"|\'[^\']*\'|[^\s,;&)}\]]+)/iu', '$1' . self::HIDDEN, $text) ?? $text;
        $text = preg_replace('/(?<![\w.:\/\-])\+?\d(?:[ ]?\d){6,14}(?![\w:\/\-]|\.\d)/u', self::NUMBER, $text) ?? $text;

        return $text;
    }

    public static function maskPath(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        return self::mask(strtok($url, '?#') ?: $url);
    }

    public static function maskDeep(mixed $value, int $depth = 0): mixed
    {
        if (is_string($value)) {
            return self::mask($value);
        }

        if (is_array($value) && $depth < 5) {
            return array_map(fn ($item) => self::maskDeep($item, $depth + 1), $value);
        }

        return $value;
    }

    public static function exceptionMessage(\Throwable $e): string
    {
        if ($e instanceof \Illuminate\Database\QueryException) {
            $driver = trim((string) strtok((string) ($e->getPrevious()?->getMessage() ?? $e->getMessage()), "\n"));

            return self::mask(preg_replace('/\s*\(Connection: .*$/s', '', $driver) . ' (SQL: ' . $e->getSql() . ')');
        }

        return self::mask($e->getMessage() ?: get_class($e));
    }
}
