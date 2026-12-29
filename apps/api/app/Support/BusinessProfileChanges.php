<?php

namespace App\Support;

use App\Models\BusinessType;
use App\Models\Tenant;
use App\Models\TenantSetting;
use Illuminate\Support\Facades\DB;

class BusinessProfileChanges
{
    public const WORDS = [
        'client'     => 'Cliente (singular)',
        'clients'    => 'Clientes (plural)',
        'pro'        => 'Profesional (singular)',
        'pros'       => 'Profesionales (plural)',
        'dependent'  => 'Dependiente (singular)',
        'dependents' => 'Dependientes (plural)',
    ];

    public const DEPENDENT_KINDS = ['pet' => 'Mascotas', 'child' => 'Hijos o familiares'];

    public const WITHOUT_EFFECT = ['dependents.enabled', 'dependents.required', 'loyalty.enabled'];

    public static function of(Tenant $tenant, BusinessType $type, ?array $catalog = null): array
    {
        $parts = $tenant->outdatedProfileParts($type);
        $fresh = Tenant::profileFromType($type);
        $rows = [];

        foreach ($parts as $part) {
            $before = $tenant->businessProfile($part);
            $after = $fresh[$part];

            array_push($rows, ...match ($part) {
                'vocabulary'    => self::vocabulary($tenant, $before, $after),
                'default_rules' => self::rules($tenant, $before, $after, $catalog ?? self::catalog()),
                default         => self::dependents($tenant, $before, $after),
            });
        }

        return $rows;
    }

    public static function real(array $changes): array
    {
        $parts = array_column(array_filter($changes, fn (array $change) => $change['effect'] === 'changes'), 'part');

        return array_values(array_intersect(Tenant::PROFILE_PARTS, $parts));
    }

    public static function parts(Tenant $tenant, BusinessType $type, ?array $catalog = null): array
    {
        return self::real(self::of($tenant, $type, $catalog));
    }

    public static function catalog(): array
    {
        return array_column(RuleCatalog::templateCatalog(), null, 'key');
    }

    private static function vocabulary(Tenant $tenant, array $before, array $after): array
    {
        $own = self::own($tenant, 'vocabulary');
        $rows = [];

        foreach (self::changedKeys($before, $after) as $key) {
            if (isset(self::WORDS[$key])) {
                $default = Tenant::DEFAULT_VOCABULARY[$key];
                $rows[] = self::row('vocabulary', $key, self::WORDS[$key], $before[$key] ?? $default, $after[$key] ?? $default, $own[$key] ?? null);
                continue;
            }

            $word = str_replace('_gender', '', $key);

            if (in_array($word, Tenant::GENDERED, true)) {
                $gender = fn (array $words) => ($words[$key] ?? Tenant::suggestGender((string) ($words[$word] ?? Tenant::DEFAULT_VOCABULARY[$word]))) === 'f' ? 'Femenino' : 'Masculino';
                $mine = isset($own[$key]) || isset($own[$word]) ? $gender($own) : null;
                $rows[] = self::row('vocabulary', $key, 'Género de «' . Tenant::DEFAULT_VOCABULARY[$word] . '»', $gender($before), $gender($after), $mine);
            }
        }

        return $rows;
    }

    private static function rules(Tenant $tenant, array $before, array $after, array $catalog): array
    {
        $own = self::own($tenant, 'rules');
        $rows = [];

        foreach (self::changedKeys($before, $after) as $key) {
            $rule = $catalog[$key] ?? self::unlisted($key);

            if (in_array($key, self::WITHOUT_EFFECT, true)) {
                $current = self::ruleLabel($rule, RuleCatalog::value($tenant, $key));
                $rows[] = self::row('default_rules', $key, $rule['label'], $current, $current);
                continue;
            }

            $mine = $key === 'reminders.hours_before' ? self::ownReminderHours($tenant) : ($own[$key] ?? null);

            $rows[] = self::row(
                'default_rules',
                $key,
                $rule['label'],
                self::ruleLabel($rule, $before[$key] ?? $rule['factory']),
                self::ruleLabel($rule, $after[$key] ?? $rule['factory']),
                $mine === null ? null : self::ruleLabel($rule, $mine),
            );
        }

        return $rows;
    }

    private static function dependents(Tenant $tenant, array $before, array $after): array
    {
        $own = self::own($tenant, 'rules');
        $yes = fn (mixed $value) => $value ? 'Sí' : 'No';
        $mine = fn (string $field) => isset($own["dependents.{$field}"]) ? $yes($own["dependents.{$field}"]) : null;
        $kind = fn (array $value) => self::DEPENDENT_KINDS[$value['kind'] ?? ''] ?? (($value['kind'] ?? '') ?: 'Sin definir');
        $rows = [];

        foreach (self::changedKeys($before, $after) as $key) {
            if ($key === 'kind') {
                if ($own['dependents.enabled'] ?? $after['enabled'] ?? false) {
                    $rows[] = self::row('dependents', $key, 'Tipo de dependiente', $kind($before), $kind($after));
                }
                continue;
            }

            if (in_array($key, ['enabled', 'required'], true)) {
                $value = fn (array $profile) => $yes(($profile[$key] ?? false) && ($own['dependents.enabled'] ?? $profile['enabled'] ?? false));
                $rows[] = self::row('dependents', $key, RuleCatalog::RULES["dependents.{$key}"]['label'], $value($before), $value($after), $mine($key));
            }
        }

        return $rows;
    }

    private static function own(Tenant $tenant, string $field): array
    {
        $settings = $tenant->getRelationValue('settings');

        return $settings instanceof TenantSetting ? (array) ($settings->getAttribute($field) ?? []) : [];
    }

    private static function row(string $part, string $key, string $label, string $before, string $after, ?string $own = null): array
    {
        return [
            'part'   => $part,
            'key'    => $key,
            'label'  => $label,
            'before' => $own ?? $before,
            'after'  => $after,
            'effect' => $own !== null ? 'own' : ($before === $after ? 'none' : 'changes'),
        ];
    }

    private static function changedKeys(array $before, array $after): array
    {
        return array_values(array_filter(
            array_unique([...array_keys($before), ...array_keys($after)]),
            fn ($key) => ($before[$key] ?? null) !== ($after[$key] ?? null),
        ));
    }

    private static function unlisted(string $key): array
    {
        $rule = RuleCatalog::RULES[$key] ?? null;
        $factory = AppointmentFlow::RULE_DEFAULTS[$key] ?? $rule['def'] ?? null;

        return [
            'type'    => $rule['type'] ?? (is_bool($factory) ? 'bool' : 'text'),
            'label'   => $rule['label'] ?? "Otra regla ({$key})",
            'factory' => $factory,
            'options' => null,
        ];
    }

    private static function ruleLabel(array $rule, mixed $value): string
    {
        if ($rule['type'] === 'bool') {
            return $value ? 'Sí' : 'No';
        }

        if ($value === null || $value === '') {
            return 'Sin definir';
        }

        foreach ($rule['options'] ?? [] as $option) {
            if ((string) $option['value'] === (string) $value) {
                return $option['label'];
            }
        }

        if (is_bool($value)) {
            return $value ? 'Sí' : 'No';
        }

        return is_numeric($value) ? (string) round((float) $value, 4) : (is_scalar($value) ? (string) $value : 'Lista propia');
    }

    private static function ownReminderHours(Tenant $tenant): ?int
    {
        $options = DB::table('message_settings')->where('tenant_id', $tenant->id)->where('kind', 'reminder')->value('options');
        $hours = $options ? (json_decode($options, true)['hours'] ?? null) : null;

        return is_numeric($hours) ? (int) $hours : null;
    }
}
