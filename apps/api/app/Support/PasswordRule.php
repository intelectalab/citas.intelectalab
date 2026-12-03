<?php

namespace App\Support;

class PasswordRule
{
    public const MIN = 8;

    public const HINT = 'Al menos 8 caracteres, con una mayúscula, una minúscula y un número.';

    public const MISSING = 'La contraseña debe tener al menos una mayúscula, una minúscula y un número.';

    public static function rules(int $max = 100, bool $confirmed = false): array
    {
        return array_values(array_filter([
            'required',
            'string',
            'min:' . self::MIN,
            'max:' . $max,
            $confirmed ? 'confirmed' : null,
            'regex:/[a-z]/',
            'regex:/[A-Z]/',
            'regex:/[0-9]/',
        ]));
    }

    public static function messages(string $field = 'password', string $required = 'Escribe tu contraseña nueva.'): array
    {
        return [
            "{$field}.required"  => $required,
            "{$field}.min"       => 'La contraseña debe tener al menos ' . self::MIN . ' caracteres.',
            "{$field}.max"       => 'La contraseña es demasiado larga.',
            "{$field}.confirmed" => 'Las dos contraseñas no coinciden.',
            "{$field}.regex"     => self::MISSING,
        ];
    }

    public static function valid(string $password): bool
    {
        return mb_strlen($password) >= self::MIN
            && preg_match('/[a-z]/', $password)
            && preg_match('/[A-Z]/', $password)
            && preg_match('/[0-9]/', $password);
    }
}
