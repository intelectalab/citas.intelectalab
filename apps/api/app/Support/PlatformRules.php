<?php

namespace App\Support;

use App\Models\PlatformSetting;
use Illuminate\Validation\Rule;

class PlatformRules
{
    public const SETTING = 'platform_rules';

    public const GROUPS = [
        'business' => 'Negocios',
        'money'    => 'Cobros y ofertas',
        'team'     => 'Equipo y conversaciones',
    ];

    public const RULES = [
        'weekly_summary'   => ['group' => 'business', 'type' => 'bool', 'def' => false, 'label' => 'Resumen de la semana encendido para todos', 'desc' => 'Apagado: cada negocio lo enciende en sus reglas, y así puedes probar con unos pocos. Encendido: lo reciben todos los que no lo hayan cambiado.'],
        'manual_whatsapp'  => ['group' => 'business', 'type' => 'bool', 'def' => true, 'label' => 'Ofrecer la conexión de WhatsApp con claves', 'desc' => 'Si se apaga, los negocios nuevos solo ven el botón para conectar con Meta. Quien ya usa sus claves no pierde nada. Solo se oculta cuando ese botón funciona.'],
        'courtesy_days'    => ['group' => 'money', 'type' => 'number', 'def' => 30, 'min' => 1, 'max' => 365, 'label' => 'Días máximos de una cortesía', 'desc' => 'Cuánto puede durar un módulo que regalas a un negocio.'],
        'courtesy_warn'    => ['group' => 'money', 'type' => 'number', 'def' => 3, 'min' => 1, 'max' => 30, 'label' => 'Avisar que termina una cortesía (días antes)', 'desc' => 'Le llega al negocio en la campana.'],
        'courtesy_repeat'  => ['group' => 'money', 'type' => 'bool', 'def' => true, 'label' => 'Una cortesía se puede repetir', 'desc' => 'Si se apaga, cada módulo se regala una sola vez a cada negocio.'],
        'offer_inactive'   => ['group' => 'money', 'type' => 'number', 'def' => 50, 'min' => 1, 'max' => 10000, 'label' => 'Clientes que dejaron de venir para ofrecer campañas', 'desc' => 'Desde cuántos sale el negocio en «A quién ofrecerle campañas».'],
        'overdue_replaces' => ['group' => 'money', 'type' => 'select', 'def' => 'all', 'options' => ['all' => 'A todos los recordatorios', 'first' => 'Solo al primero'], 'label' => '«Avisar que el cobro no pasó» reemplaza', 'desc' => 'Vale cuando esa automatización está encendida. El aviso de la campana y el de solo lectura salen siempre.'],
        'support_income'   => ['group' => 'team', 'type' => 'bool', 'def' => false, 'label' => 'Soporte ve el ingreso de cada empresa', 'desc' => 'En la lista de Empresas. Quien administra la plataforma lo ve siempre.'],
        'report_table'     => ['group' => 'team', 'type' => 'bool', 'def' => true, 'label' => 'El reporte por correo lleva la tabla', 'desc' => 'Si se apaga, el correo lleva solo un enlace y hay que entrar a la consola para ver los números.'],
        'chat_months'      => ['group' => 'team', 'type' => 'number', 'def' => 24, 'min' => 0, 'max' => 120, 'label' => 'Guardar las conversaciones de venta (meses)', 'desc' => 'Pasado ese tiempo sin mensajes se borran con sus notas. La ficha en Interesados se queda. 0 = no se borran.'],
    ];

    private const ELSEWHERE = [
        'courtesy_days'  => [Courtesies::SETTING, 'max_days'],
        'courtesy_warn'  => [Courtesies::SETTING, 'warn_days'],
        'offer_inactive' => [PlatformMargin::SETTING, 'min_inactive'],
    ];

    private static function stored(string $setting): array
    {
        $value = PlatformSetting::value($setting);

        return is_array($value) ? $value : [];
    }

    public static function get(string $key): bool|int|string
    {
        $rule = self::RULES[$key];
        [$setting, $field] = self::ELSEWHERE[$key] ?? [self::SETTING, $key];
        $value = self::stored($setting)[$field] ?? $rule['def'];

        return match ($rule['type']) {
            'bool'   => (bool) $value,
            'number' => max($rule['min'], min($rule['max'], (int) $value)),
            default  => isset($rule['options'][$value]) ? $value : $rule['def'],
        };
    }

    public static function values(): array
    {
        return array_combine(array_keys(self::RULES), array_map(self::get(...), array_keys(self::RULES)));
    }

    public static function present(): array
    {
        return [
            'groups' => self::GROUPS,
            'rules'  => array_map(fn (string $key, array $rule) => [
                'key'     => $key,
                'group'   => $rule['group'],
                'type'    => $rule['type'],
                'label'   => $rule['label'],
                'desc'    => $rule['desc'],
                'value'   => self::get($key),
                'factory' => $rule['def'],
                'min'     => $rule['min'] ?? null,
                'max'     => $rule['max'] ?? null,
                'options' => isset($rule['options']) ? array_map(fn ($value, $label) => ['value' => $value, 'label' => $label], array_keys($rule['options']), $rule['options']) : null,
            ], array_keys(self::RULES), self::RULES),
        ];
    }

    public static function validation(): array
    {
        return array_map(fn (array $rule) => ['sometimes', 'required', ...match ($rule['type']) {
            'bool'   => ['boolean'],
            'number' => ['integer', 'min:' . $rule['min'], 'max:' . $rule['max']],
            default  => [Rule::in(array_keys($rule['options']))],
        }], self::RULES);
    }

    public static function save(array $values): void
    {
        $settings = [];

        foreach (array_intersect_key($values, self::RULES) as $key => $value) {
            [$setting, $field] = self::ELSEWHERE[$key] ?? [self::SETTING, $key];
            $settings[$setting] ??= self::stored($setting);
            $settings[$setting][$field] = match (self::RULES[$key]['type']) {
                'bool'   => filter_var($value, FILTER_VALIDATE_BOOL),
                'number' => (int) $value,
                default  => (string) $value,
            };
        }

        PlatformSetting::put($settings);
    }

    public static function words(array $values): array
    {
        $shown = [];

        foreach ($values as $key => $value) {
            $rule = self::RULES[$key];
            $shown[$rule['label']] = $rule['type'] === 'bool' ? ($value ? 'Sí' : 'No') : ($rule['options'][$value] ?? $value);
        }

        return $shown;
    }
}
