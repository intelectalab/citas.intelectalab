<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class TemplateSchema
{
    public const VERSION = 1;

    public const TOP_KEYS = ['categories', 'record_template', 'rooms', 'packages', 'memberships', 'roles'];

    public const SERVICE_KEYS = [
        'name'                 => 'string',
        'code'                 => 'string',
        'duration_minutes'     => 'int',
        'price'                => 'number',
        'buffer_after_minutes' => 'int',
        'uses_record'          => 'bool',
        'requires_deposit'     => 'bool',
        'online_booking'       => 'bool',
        'is_virtual'           => 'bool',
        'kind'                 => 'string',
        'capacity'             => 'int',
        'recall'               => 'object',
        'active'               => 'bool',
        'rooms'                => 'list',
    ];

    public static function errors(mixed $template): array
    {
        $errors = [];

        if (!is_array($template) || ($template !== [] && array_is_list($template))) {
            return ['La plantilla debe ser un objeto con categorías y servicios.'];
        }

        foreach (array_keys($template) as $key) {
            if (!in_array($key, self::TOP_KEYS, true)) {
                $errors[] = "La plantilla tiene una parte que no se conoce: «{$key}».";
            }
        }

        if (!isset($template['categories']) || !is_array($template['categories']) || !array_is_list($template['categories'])) {
            $errors[] = 'La plantilla necesita la lista de categorías («categories»).';

            return $errors;
        }

        $codes = [];
        $categoryNames = [];

        foreach ($template['categories'] as $c => $category) {
            $where = 'Categoría ' . ($c + 1);

            if (!is_array($category)) {
                $errors[] = "{$where}: debe ser un objeto.";
                continue;
            }

            if (!self::text($category['name'] ?? null, 120)) {
                $errors[] = "{$where}: falta el nombre o es muy largo.";
            } else {
                $lower = mb_strtolower(trim($category['name']));
                in_array($lower, $categoryNames, true) ? $errors[] = "{$where}: el nombre «{$category['name']}» está repetido." : $categoryNames[] = $lower;
                $where = "Categoría «{$category['name']}»";
            }

            if (!isset($category['services']) || !is_array($category['services']) || !array_is_list($category['services'])) {
                $errors[] = "{$where}: falta la lista de servicios.";
                continue;
            }

            foreach ($category['services'] as $s => $service) {
                $place = "{$where}, servicio " . ($s + 1);
                $errors = array_merge($errors, self::service($service, $place, $codes));
            }
        }

        if (array_key_exists('record_template', $template) && $template['record_template'] !== null) {
            $errors = array_merge($errors, self::record($template['record_template']));
        }

        foreach (['rooms' => 'Sala', 'packages' => 'Paquete', 'memberships' => 'Membresía'] as $part => $label) {
            if (!array_key_exists($part, $template)) {
                continue;
            }

            if (!is_array($template[$part]) || !array_is_list($template[$part])) {
                $errors[] = "«{$part}» debe ser una lista.";
                continue;
            }

            foreach ($template[$part] as $i => $item) {
                $errors = array_merge($errors, self::extra($part, $item, "{$label} " . ($i + 1), $codes));
            }
        }

        if (array_key_exists('roles', $template)) {
            $errors = array_merge($errors, self::roles($template['roles']));
        }

        return $errors;
    }

    public static function roles(mixed $roles): array
    {
        if ($roles === [] || $roles === null) {
            return [];
        }

        if (!is_array($roles) || array_is_list($roles)) {
            return ['«roles» debe ser un objeto con un rol por clave.'];
        }

        $errors = [];
        $known = Access::all();

        foreach ($roles as $slug => $role) {
            $label = Access::FACTORY[$slug]['name'] ?? $slug;

            if (!in_array($slug, Access::RUBRO_ROLES, true)) {
                $errors[] = "Rol «{$slug}»: solo se cambian los roles de fábrica (menos Administrador).";
                continue;
            }

            if (!is_array($role) || array_is_list($role)) {
                $errors[] = "Rol {$label}: debe ser un objeto.";
                continue;
            }

            foreach (array_keys($role) as $key) {
                if (!in_array($key, ['name', 'description', 'scope', 'permissions'], true)) {
                    $errors[] = "Rol {$label}: tiene un dato que no se conoce: «{$key}».";
                }
            }

            if (isset($role['name']) && !self::text($role['name'], 60)) {
                $errors[] = "Rol {$label}: el nombre es muy largo.";
            }

            if (isset($role['description']) && (!is_string($role['description']) || mb_strlen($role['description']) > 300)) {
                $errors[] = "Rol {$label}: la descripción es muy larga.";
            }

            if (isset($role['scope']) && !isset(Access::SCOPES[$role['scope']])) {
                $errors[] = "Rol {$label}: «qué ve» debe ser toda la empresa, solo su sede o solo lo suyo.";
            }

            if (isset($role['permissions'])) {
                if (!is_array($role['permissions']) || !array_is_list($role['permissions'])) {
                    $errors[] = "Rol {$label}: los permisos deben ser una lista.";
                } elseif ($unknown = array_diff($role['permissions'], $known)) {
                    $errors[] = "Rol {$label}: hay permisos que no existen: " . implode(', ', array_slice($unknown, 0, 3)) . '.';
                }
            }
        }

        return $errors;
    }

    public static function assertValid(mixed $template, string $field = 'template'): void
    {
        $errors = self::errors($template);

        if ($errors) {
            throw ValidationException::withMessages([$field => array_slice($errors, 0, 10)]);
        }
    }

    public static function checkAll(): array
    {
        if (!Schema::hasTable('business_types')) {
            return [];
        }

        $bad = [];

        foreach (DB::table('business_types')->get(['slug', 'template']) as $row) {
            $template = is_string($row->template) ? json_decode($row->template, true) : $row->template;
            $errors = self::errors($template ?? []);

            if ($errors) {
                $bad[$row->slug] = $errors;
            }
        }

        return $bad;
    }

    private static function service(mixed $service, string $place, array &$codes): array
    {
        if (!is_array($service)) {
            return ["{$place}: debe ser un objeto."];
        }

        $errors = [];

        if (self::text($service['name'] ?? null, 150)) {
            $place = "Servicio «{$service['name']}»";
        } else {
            $errors[] = "{$place}: falta el nombre o es muy largo.";
        }

        foreach ($service as $key => $value) {
            $type = self::SERVICE_KEYS[$key] ?? null;

            if ($type === null) {
                $errors[] = "{$place}: tiene un dato que no se conoce: «{$key}».";
            } elseif (!self::is($value, $type)) {
                $errors[] = "{$place}: «{$key}» no tiene el tipo correcto.";
            }
        }

        $duration = self::int($service['duration_minutes'] ?? null);
        if ($duration === null || $duration < 1 || $duration > 1440) {
            $errors[] = "{$place}: la duración debe ser un número de minutos entre 1 y 1440.";
        }

        $price = $service['price'] ?? null;
        if (!is_numeric($price) || (float) $price < 0) {
            $errors[] = "{$place}: el precio debe ser un número desde 0.";
        }

        if (isset($service['kind']) && !in_array($service['kind'], ['individual', 'group'], true)) {
            $errors[] = "{$place}: el tipo debe ser individual o grupal.";
        }

        if (isset($service['capacity']) && (self::int($service['capacity']) ?? 0) < 1) {
            $errors[] = "{$place}: el cupo debe ser 1 o más.";
        }

        if (isset($service['recall'])) {
            $recall = $service['recall'];
            if (!is_array($recall) || !self::text($recall['label'] ?? null, 150) || (self::int($recall['days'] ?? null) ?? 0) < 1) {
                $errors[] = "{$place}: el control debe tener un nombre y los días (1 o más).";
            }
        }

        if (isset($service['rooms']) && is_array($service['rooms'])) {
            foreach ($service['rooms'] as $room) {
                if (!self::text($room, 60)) {
                    $errors[] = "{$place}: cada tipo de sala debe ser un texto corto.";
                    break;
                }
            }
        }

        if (isset($service['code']) && is_string($service['code']) && $service['code'] !== '') {
            $code = mb_strtolower($service['code']);
            if (in_array($code, $codes, true)) {
                $errors[] = "{$place}: el código «{$service['code']}» está repetido.";
            } elseif (mb_strlen($service['code']) > 30) {
                $errors[] = "{$place}: el código es muy largo (máximo 30).";
            } else {
                $codes[] = $code;
            }
        }

        return $errors;
    }

    private static function record(mixed $record): array
    {
        if (!is_array($record)) {
            return ['La ficha del rubro debe ser un objeto.'];
        }

        $errors = [];

        if (!self::text($record['name'] ?? null, 150)) {
            $errors[] = 'La ficha del rubro necesita un nombre.';
        }

        foreach (array_keys($record) as $key) {
            if (!in_array($key, ['name', 'fields', 'consent_text', 'require_consent'], true)) {
                $errors[] = "La ficha del rubro tiene un dato que no se conoce: «{$key}».";
            }
        }

        if (isset($record['require_consent']) && !is_bool($record['require_consent'])) {
            $errors[] = 'En la ficha, «require_consent» debe ser verdadero o falso.';
        }

        if (isset($record['consent_text']) && !is_string($record['consent_text'])) {
            $errors[] = 'En la ficha, el texto del consentimiento debe ser un texto.';
        }

        $fields = $record['fields'] ?? [];

        if (!is_array($fields) || !array_is_list($fields)) {
            return array_merge($errors, ['Los campos de la ficha deben ser una lista.']);
        }

        $keys = [];

        foreach ($fields as $i => $field) {
            $place = 'Campo ' . ($i + 1) . ' de la ficha';

            if (!is_array($field)) {
                $errors[] = "{$place}: debe ser un objeto.";
                continue;
            }

            if (self::text($field['label'] ?? null, 150)) {
                $place = "Campo «{$field['label']}» de la ficha";
            } else {
                $errors[] = "{$place}: falta el nombre.";
            }

            if (!self::text($field['key'] ?? null, 60)) {
                $errors[] = "{$place}: falta la clave.";
            } elseif (in_array($field['key'], $keys, true)) {
                $errors[] = "{$place}: la clave «{$field['key']}» está repetida.";
            } else {
                $keys[] = $field['key'];
            }

            if (!in_array($field['type'] ?? null, RecordFields::TYPES, true)) {
                $errors[] = "{$place}: el tipo no se conoce.";
            }

            if (in_array($field['type'] ?? null, ['select', 'multiselect'], true) && (empty($field['options']) || !is_array($field['options']))) {
                $errors[] = "{$place}: una lista para elegir necesita sus opciones.";
            }

            if (isset($field['required']) && !is_bool($field['required'])) {
                $errors[] = "{$place}: «required» debe ser verdadero o falso.";
            }

        }

        return $errors;
    }

    private static function extra(string $part, mixed $item, string $place, array $codes): array
    {
        if (!is_array($item)) {
            return ["{$place}: debe ser un objeto."];
        }

        $errors = [];

        if (!self::text($item['name'] ?? null, $part === 'rooms' ? 100 : 150)) {
            $errors[] = "{$place}: falta el nombre.";
        } else {
            $place = "{$place} «{$item['name']}»";
        }

        if ($part === 'rooms') {
            if (isset($item['kind']) && !in_array($item['kind'], BusinessTemplates::ROOM_KINDS, true)) {
                $errors[] = "{$place}: debe ser sala o equipo.";
            }

            return $errors;
        }

        $price = $item['price'] ?? null;
        if (!is_numeric($price) || (float) $price < 0) {
            $errors[] = "{$place}: el precio debe ser un número desde 0.";
        }

        if ($part === 'packages' && (self::int($item['validity_days'] ?? null) ?? 0) < 1) {
            $errors[] = "{$place}: la vigencia debe ser de 1 día o más.";
        }

        if ($part === 'memberships' && isset($item['discount_percent']) && (!is_numeric($item['discount_percent']) || $item['discount_percent'] < 0 || $item['discount_percent'] > 100)) {
            $errors[] = "{$place}: el descuento debe estar entre 0 y 100.";
        }

        $items = $item['items'] ?? [];

        if ($part === 'packages' && (!is_array($items) || $items === [])) {
            $errors[] = "{$place}: necesita al menos un servicio.";
        }

        foreach (is_array($items) ? $items : [] as $line) {
            $code = is_array($line) ? ($line['code'] ?? null) : null;

            if (!is_string($code) || !in_array(mb_strtolower($code), $codes, true)) {
                $errors[] = "{$place}: usa un servicio que no está en la plantilla" . (is_string($code) ? " («{$code}»)." : '.');
            }

            if (!is_array($line) || (self::int($line['sessions'] ?? null) ?? 0) < 1) {
                $errors[] = "{$place}: cada servicio necesita la cantidad de sesiones (1 o más).";
            }
        }

        return $errors;
    }

    private static function int(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && preg_match('/^\d+$/', $value) ? (int) $value : null;
    }

    private static function text(mixed $value, int $max): bool
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value) <= $max;
    }

    private static function is(mixed $value, string $type): bool
    {
        return match ($type) {
            'string' => is_string($value) || $value === null,
            'int'    => self::int($value) !== null,
            'number' => is_numeric($value),
            'bool'   => is_bool($value),
            'object' => is_array($value) && ($value === [] || !array_is_list($value)),
            'list'   => is_array($value) && array_is_list($value),
            default  => false,
        };
    }
}
