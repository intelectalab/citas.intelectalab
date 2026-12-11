<?php

namespace App\Support;

use App\Models\BusinessType;
use App\Models\SaasModule;
use App\Models\Tenant;
use App\Models\TenantSetting;
use Illuminate\Support\Facades\DB;

class BusinessTypeChange
{
    private const WORDS = [
        'client'     => 'Cómo se llama a quien atiende',
        'clients'    => 'Y en plural',
        'pro'        => 'Cómo se llama a quien da el servicio',
        'pros'       => 'Y en plural',
        'dependent'  => 'Cómo se llama al dependiente',
        'dependents' => 'Y en plural',
    ];

    public static function preview(Tenant $tenant, BusinessType $type, bool $install): array
    {
        $tenant->loadMissing(['businessType', 'settings']);
        $after = self::simulate($tenant, $type);

        $wordsBefore = $tenant->vocabulary();
        $wordsAfter = $after->vocabulary();
        $words = [];

        foreach (self::WORDS as $key => $label) {
            if (($wordsBefore[$key] ?? null) !== ($wordsAfter[$key] ?? null)) {
                $words[] = ['key' => $key, 'label' => $label, 'from' => $wordsBefore[$key] ?? null, 'to' => $wordsAfter[$key] ?? null];
            }
        }

        $names = SaasModule::pluck('name', 'key');
        $offBefore = array_values(array_unique(array_merge($tenant->modules_off ?? [], $tenant->settings->modules_off ?? [])));
        $offAfter = array_values(array_unique(array_merge($tenant->modules_off ?? [], $after->settings->modules_off ?? [])));
        $modules = [
            'turn_off' => array_values(array_map(fn ($key) => $names[$key] ?? $key, array_diff($offAfter, $offBefore))),
            'turn_on'  => array_values(array_map(fn ($key) => $names[$key] ?? $key, array_diff($offBefore, $offAfter))),
        ];

        $rulesBefore = $tenant->rules();
        $rulesAfter = $after->rules();
        $rules = [];

        foreach (array_unique(array_merge(array_keys($rulesBefore), array_keys($rulesAfter))) as $key) {
            $from = $rulesBefore[$key] ?? AppointmentFlow::RULE_DEFAULTS[$key] ?? null;
            $to = $rulesAfter[$key] ?? AppointmentFlow::RULE_DEFAULTS[$key] ?? null;

            if ($from === $to) {
                continue;
            }

            $kit = isset(RuleCatalog::RULES[$key]) ? $key : (array_search($key, RuleCatalog::ALIASES, true) ?: null);
            $rules[] = [
                'key'   => $key,
                'label' => $kit ? RuleCatalog::RULES[$kit]['label'] : (RuleCatalog::TEMPLATE_RULES[$key]['label'] ?? $key),
                'from'  => self::show($from),
                'to'    => self::show($to),
            ];
        }

        $dependentsBefore = $tenant->dependents();
        $dependentsAfter = $after->dependents();

        $catalog = null;

        if ($install) {
            $hasCatalog = DB::table('service_categories')->where('tenant_id', $tenant->id)->exists() || DB::table('services')->where('tenant_id', $tenant->id)->exists();
            $template = $type->template ?? [];
            $services = collect($template['categories'] ?? [])->sum(fn ($c) => count($c['services'] ?? []));

            $catalog = [
                'blocked'         => $hasCatalog,
                'categories'      => count($template['categories'] ?? []),
                'services'        => $services,
                'record_template' => $template['record_template']['name'] ?? null,
                'rooms'           => count($template['rooms'] ?? []),
                'packages'        => count($template['packages'] ?? []),
                'memberships'     => count($template['memberships'] ?? []),
            ];
        }

        return [
            'from'       => $tenant->businessType?->name,
            'to'         => $type->name,
            'words'      => $words,
            'modules'    => $modules,
            'rules'      => $rules,
            'dependents' => ($dependentsBefore['enabled'] ?? false) === ($dependentsAfter['enabled'] ?? false) ? null : ['from' => (bool) $dependentsBefore['enabled'], 'to' => (bool) $dependentsAfter['enabled'], 'kind' => $dependentsAfter['kind'] ?? null],
            'catalog'    => $catalog,
            'untouched'  => 'Sus clientes, citas, ventas, servicios y fichas no se tocan.',
        ];
    }

    private static function simulate(Tenant $tenant, BusinessType $type): Tenant
    {
        $after = clone $tenant;
        $after->business_type_id = $type->id;
        $after->setRelation('businessType', $type);
        $after->fillBusinessProfile();

        $settings = $tenant->settings ? clone $tenant->settings : new TenantSetting(['tenant_id' => $tenant->id]);
        $settings->modules_off = Tenant::startingModulesOff($type);
        $after->setRelation('settings', $settings);

        return $after;
    }

    private static function show(mixed $value): string
    {
        return match (true) {
            $value === null  => '—',
            is_bool($value)  => $value ? 'Sí' : 'No',
            is_array($value) => json_encode($value, JSON_UNESCAPED_UNICODE),
            default          => (string) $value,
        };
    }
}
