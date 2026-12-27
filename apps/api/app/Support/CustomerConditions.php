<?php

namespace App\Support;

use App\Models\Tenant;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CustomerConditions
{
    public const MAX = 5;

    public const FIELDS = [
        'days_without_visit' => ['label' => 'Días sin venir', 'kind' => 'number', 'min' => 1, 'max' => 3650, 'ops' => ['gte', 'lte']],
        'visits'             => ['label' => 'Visitas', 'kind' => 'number', 'min' => 0, 'max' => 10000, 'ops' => ['gte', 'lte']],
        'spend'              => ['label' => 'Gasto de los últimos 12 meses', 'kind' => 'money', 'min' => 0, 'max' => 10000000, 'ops' => ['gte', 'lte']],
        'service'            => ['label' => 'Se hizo un servicio', 'kind' => 'service', 'ops' => ['is', 'is_not']],
        'professional'       => ['label' => 'Se atendió con', 'kind' => 'professional', 'ops' => ['is', 'is_not']],
        'source'             => ['label' => 'Cómo nos conoció', 'kind' => 'source', 'ops' => ['is', 'is_not']],
        'has_next'           => ['label' => 'Tiene una próxima cita', 'kind' => 'boolean', 'ops' => ['is']],
    ];

    public const OPS = ['gte' => 'es igual o mayor que', 'lte' => 'es igual o menor que', 'is' => 'es', 'is_not' => 'no es'];

    public static function catalog(Tenant $tenant): array
    {
        $professionals = DB::table('professionals')->where('tenant_id', $tenant->id)->orderBy('display_name')->get(['id', 'display_name as name']);
        $services = DB::table('services')->where('tenant_id', $tenant->id)->orderBy('name')->get(['id', 'name']);

        return collect(self::FIELDS)->map(fn ($field, $key) => [
            'key'     => $key,
            'label'   => $field['label'],
            'kind'    => $field['kind'],
            'ops'     => array_map(fn ($op) => ['key' => $op, 'label' => self::OPS[$op]], $field['ops']),
            'options' => match ($field['kind']) {
                'service'      => $services->map(fn ($s) => ['key' => $s->id, 'label' => $s->name])->all(),
                'professional' => $professionals->map(fn ($p) => ['key' => $p->id, 'label' => (string) $p->name])->all(),
                'source'       => array_map(fn ($s) => ['key' => $s, 'label' => $s], CustomerSources::options($tenant)),
                default        => [],
            },
        ])->values()->all();
    }

    public static function clean(Tenant $tenant, array $conditions, string $path = 'conditions'): array
    {
        if (count($conditions) > self::MAX) {
            throw ValidationException::withMessages([$path => 'Puedes poner hasta ' . self::MAX . ' condiciones.']);
        }

        return array_map(fn ($condition, $i) => self::one($tenant, (array) $condition, "{$path}.{$i}"), $conditions, array_keys($conditions));
    }

    public static function one(Tenant $tenant, array $condition, string $path = 'condition'): array
    {
        $key = is_string($condition['field'] ?? null) ? $condition['field'] : '';
        $field = self::FIELDS[$key] ?? null;

        if (!$field) {
            throw ValidationException::withMessages([$path => 'Elige una condición de la lista.']);
        }

        $op = in_array($condition['op'] ?? null, $field['ops'], true) ? $condition['op'] : $field['ops'][0];
        $value = $condition['value'] ?? null;

        if ($field['kind'] === 'boolean') {
            return ['field' => $key, 'op' => 'is', 'value' => filter_var($value, FILTER_VALIDATE_BOOL)];
        }

        if (in_array($field['kind'], ['number', 'money'], true)) {
            if (!is_numeric($value) || $value < $field['min'] || $value > $field['max'] || ($field['kind'] === 'number' && (float) $value !== floor((float) $value))) {
                throw ValidationException::withMessages([$path => "Escribe un número válido en «{$field['label']}»."]);
            }

            return ['field' => $key, 'op' => $op, 'value' => $field['kind'] === 'number' ? (int) $value : round((float) $value, 2)];
        }

        $valid = match ($field['kind']) {
            'service'      => is_string($value) && Str::isUuid($value) && DB::table('services')->where('tenant_id', $tenant->id)->where('id', $value)->exists(),
            'professional' => is_string($value) && Str::isUuid($value) && DB::table('professionals')->where('tenant_id', $tenant->id)->where('id', $value)->exists(),
            default        => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 60,
        };

        if (!$valid) {
            throw ValidationException::withMessages([$path => "Elige un valor en «{$field['label']}»."]);
        }

        return ['field' => $key, 'op' => $op, 'value' => $value];
    }

    public static function apply(Builder $query, array $conditions): Builder
    {
        foreach ($conditions as $condition) {
            $value = $condition['value'];
            $not = ($condition['op'] ?? 'is') === 'is_not';

            match ($condition['field']) {
                'days_without_visit' => $query->where('v.last_visit', $condition['op'] === 'lte' ? '>=' : '<=', now()->subDays((int) $value)->toIso8601String()),
                'visits'       => $query->whereRaw('coalesce(v.visits, 0) ' . self::sign($condition['op']) . ' ?', [(int) $value]),
                'spend'        => $query->whereRaw('coalesce(s.spent, 0) ' . self::sign($condition['op']) . ' ?', [(float) $value]),
                'service'      => $query->whereExists(self::attended('service_id', (string) $value), 'and', $not),
                'professional' => $query->whereExists(self::attended('professional_id', (string) $value), 'and', $not),
                'source'       => $not ? $query->whereRaw('c.heard_from IS DISTINCT FROM ?', [$value]) : $query->where('c.heard_from', $value),
                'has_next'     => $query->whereExists(self::upcoming(), 'and', !$value),
                default        => $query,
            };
        }

        return $query;
    }

    public static function meets(Tenant $tenant, string $customerId, array $condition): bool
    {
        return self::apply(Campaigns::customers($tenant, ['group' => 'all', 'only_ids' => [$customerId]]), [$condition])->exists();
    }

    public static function upcoming(): \Closure
    {
        return fn ($q) => $q->select(DB::raw(1))->from('appointments as un')->whereColumn('un.customer_id', 'c.id')
            ->whereIn('un.status', [AppointmentFlow::PENDING, AppointmentFlow::CONFIRMED])->where('un.starts_at', '>', now()->toIso8601String());
    }

    public static function label(Tenant $tenant, array $condition): string
    {
        $field = self::FIELDS[$condition['field']] ?? null;

        if (!$field) {
            return '';
        }

        $value = $condition['value'];
        $text = match ($field['kind']) {
            'boolean'      => $value ? 'sí' : 'no',
            'money'        => Currency::format((float) $value, Currency::of($tenant)),
            'service'      => (string) (DB::table('services')->where('tenant_id', $tenant->id)->where('id', $value)->value('name') ?? '—'),
            'professional' => (string) (DB::table('professionals')->where('tenant_id', $tenant->id)->where('id', $value)->value('display_name') ?? '—'),
            default        => (string) $value,
        };

        return $field['kind'] === 'boolean' ? "{$field['label']}: {$text}" : "{$field['label']} " . self::OPS[$condition['op']] . " {$text}";
    }

    private static function sign(string $op): string
    {
        return $op === 'lte' ? '<=' : '>=';
    }

    private static function attended(string $column, string $value): \Closure
    {
        return fn ($q) => $q->select(DB::raw(1))->from('appointments as ca')->whereColumn('ca.customer_id', 'c.id')
            ->where('ca.status', AppointmentFlow::COMPLETED)->where("ca.{$column}", $value);
    }
}
