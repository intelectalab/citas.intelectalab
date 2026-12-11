<?php

namespace App\Support;

use Illuminate\Support\Str;

class RecordFields
{
    public const TYPES = ['text', 'textarea', 'number', 'select', 'multiselect', 'date', 'boolean', 'scale', 'odontogram', 'next_control'];

    public const TOOTH_STATES = ['caries', 'restored', 'missing', 'crown', 'treatment'];

    public const FACE_STATES = ['caries', 'restored', 'treatment'];

    public const FACES = ['V' => 'vestibular', 'L' => 'lingual o palatina', 'M' => 'mesial', 'D' => 'distal', 'O' => 'oclusal o incisal'];

    public static function validTooth(string $tooth): bool
    {
        return (bool) preg_match('/^([1-4][1-8]|[5-8][1-5])$/', $tooth);
    }

    public static function teeth(mixed $raw): ?array
    {
        $teeth = [];

        foreach (is_array($raw) ? $raw : [] as $tooth => $state) {
            if (!self::validTooth((string) $tooth)) {
                continue;
            }

            if (is_string($state) && in_array($state, self::TOOTH_STATES, true)) {
                $teeth[(string) $tooth] = $state;
                continue;
            }

            if (is_array($state)) {
                $faces = array_filter($state, fn ($value, $face) => isset(self::FACES[$face]) && in_array($value, self::FACE_STATES, true), ARRAY_FILTER_USE_BOTH);

                if ($faces) {
                    $teeth[(string) $tooth] = $faces;
                }
            }
        }

        return $teeth ?: null;
    }

    public static function clean(array $fields): array
    {
        $taken = collect($fields)->pluck('key')->filter()->all();
        $clean = [];

        foreach ($fields as $field) {
            $label = trim((string) ($field['label'] ?? ''));
            $type = in_array($field['type'] ?? null, self::TYPES, true) ? $field['type'] : 'text';
            $key = (string) ($field['key'] ?? '');

            if ($key === '') {
                $base = Str::slug($label, '_') ?: 'campo';
                $base = substr($base, 0, 50);
                $key = $base;
                for ($n = 2; in_array($key, $taken, true); $n++) {
                    $key = "{$base}_{$n}";
                }
                $taken[] = $key;
            }

            $item = ['key' => $key, 'label' => $label, 'type' => $type, 'required' => !empty($field['required'])];

            if (in_array($type, ['select', 'multiselect'], true)) {
                $item['options'] = collect($field['options'] ?? [])->map(fn ($o) => trim((string) $o))->filter()->unique()->values()->all();
            }
            if (in_array($type, ['text', 'textarea'], true) && trim((string) ($field['placeholder'] ?? '')) !== '') {
                $item['placeholder'] = trim((string) $field['placeholder']);
            }
            if ($type === 'number' && is_numeric($field['step'] ?? null)) {
                $item['step'] = (float) $field['step'];
            }
            if ($type === 'next_control' && (int) ($field['days'] ?? 0) >= 1) {
                $item['days'] = (int) $field['days'];
            }
            if (!empty($field['for_customer'])) {
                $item['for_customer'] = true;
            }

            $clean[] = $item;
        }

        return $clean;
    }

    public static function problems(array $fields): array
    {
        $problems = [];

        foreach ($fields as $index => $field) {
            $name = $field['label'] !== '' ? "\"{$field['label']}\"" : 'número ' . ($index + 1);

            if ($field['label'] === '') {
                $problems[] = 'Ponle nombre al campo ' . ($index + 1) . '.';
            }
            if (in_array($field['type'], ['select', 'multiselect'], true) && empty($field['options'])) {
                $problems[] = "El campo {$name} es una lista y no tiene opciones.";
            }
        }

        if (collect($fields)->pluck('key')->duplicates()->isNotEmpty()) {
            $problems[] = 'Hay dos campos con la misma clave interna.';
        }

        return $problems;
    }

    public static function values(array $fields, array $data, bool $strict = false): array
    {
        $values = [];
        $errors = [];

        foreach ($fields as $field) {
            $key = $field['key'];
            $value = self::value($field, $data[$key] ?? null);

            if ($value !== null) {
                $values[$key] = $value;
            } elseif ($strict && !empty($field['required'])) {
                $errors[$key] = "Falta llenar \"{$field['label']}\".";
            }
        }

        return [$values, $errors];
    }

    public static function nextControl(array $fields, array $data): ?array
    {
        foreach ($fields as $field) {
            $date = $data[$field['key']]['date'] ?? null;

            if ($field['type'] === 'next_control' && $date) {
                return ['label' => $field['label'], 'date' => $date];
            }
        }

        return null;
    }

    public const TOOTH_LABELS = ['caries' => 'Caries', 'restored' => 'Restaurada', 'crown' => 'Corona', 'treatment' => 'En tratamiento', 'missing' => 'Ausente'];

    public static function display(array $field, mixed $value): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '';
        }

        $day = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}/', $v) ? substr($v, 8, 2) . '/' . substr($v, 5, 2) . '/' . substr($v, 0, 4) : (string) $v;

        return match ($field['type'] ?? 'text') {
            'boolean'      => $value ? 'Sí' : 'No',
            'multiselect'  => implode(', ', array_map('strval', (array) $value)),
            'scale'        => "{$value} de 10",
            'date'         => $day($value),
            'next_control' => $day(((array) $value)['date'] ?? ''),
            'odontogram'   => collect((array) $value)->map(fn ($state, $tooth) => "Pieza {$tooth}: " . (is_array($state)
                ? collect($state)->map(fn ($s, $face) => (self::TOOTH_LABELS[$s] ?? $s) . ' en ' . (self::FACES[$face] ?? $face))->implode(', ')
                : (self::TOOTH_LABELS[$state] ?? $state)))->implode('; '),
            default        => is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE),
        };
    }

    public static function asText(array $fields, array $data): string
    {
        return collect($fields)
            ->map(fn (array $field) => ($text = self::display($field, $data[$field['key']] ?? null)) !== '' ? "{$field['label']}: {$text}" : null)
            ->filter()
            ->implode("\n");
    }

    private static function value(array $field, mixed $raw): mixed
    {
        $date = fn ($value) => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) ? $value : null;

        switch ($field['type']) {
            case 'number':
                return is_numeric($raw) ? $raw + 0 : null;

            case 'select':
                return is_string($raw) && in_array($raw, $field['options'] ?? [], true) ? $raw : null;

            case 'multiselect':
                $chosen = array_values(array_intersect($field['options'] ?? [], is_array($raw) ? $raw : []));
                return $chosen ?: null;

            case 'date':
                return $date($raw);

            case 'boolean':
                return is_bool($raw) ? $raw : null;

            case 'scale':
                return is_numeric($raw) && $raw >= 0 && $raw <= 10 ? (int) $raw : null;

            case 'odontogram':
                return self::teeth($raw);

            case 'next_control':
                $value = $date(is_array($raw) ? ($raw['date'] ?? null) : $raw);
                return $value ? ['date' => $value] : null;

            default:
                $text = is_scalar($raw) ? trim((string) $raw) : '';
                return $text === '' ? null : mb_substr($text, 0, 10000);
        }
    }
}
