<?php

namespace App\Support;

use App\Models\Holiday;
use App\Models\Tenant;
use Illuminate\Support\Facades\Schema;

class Holidays
{
    public const NATIONAL = [
        '01-01' => 'Año Nuevo',
        '05-01' => 'Día del Trabajo',
        '06-07' => 'Batalla de Arica y Día de la Bandera',
        '06-29' => 'San Pedro y San Pablo',
        '07-23' => 'Día de la Fuerza Aérea',
        '07-28' => 'Fiestas Patrias',
        '07-29' => 'Fiestas Patrias',
        '08-06' => 'Batalla de Junín',
        '08-30' => 'Santa Rosa de Lima',
        '10-08' => 'Combate de Angamos',
        '11-01' => 'Todos los Santos',
        '12-08' => 'Inmaculada Concepción',
        '12-09' => 'Batalla de Ayacucho',
        '12-25' => 'Navidad',
    ];

    public static function national(int $year): array
    {
        $easter = Complaints::easter($year);
        $days = self::NATIONAL + [
            $easter->copy()->subDays(3)->format('m-d') => 'Jueves Santo',
            $easter->copy()->subDays(2)->format('m-d') => 'Viernes Santo',
        ];
        ksort($days);

        return $days;
    }

    public static function available(): bool
    {
        static $has = null;

        return $has ??= Schema::hasTable('holidays');
    }

    public static function loadNational(Tenant $tenant, int $year, ?string $userId = null): int
    {
        if (!self::available()) {
            return 0;
        }

        $existing = Holiday::where('tenant_id', $tenant->id)
            ->whereNull('branch_id')
            ->whereYear('date', $year)
            ->get()
            ->map(fn (Holiday $holiday) => $holiday->date->format('m-d'))
            ->all();

        $added = 0;

        foreach (self::national($year) as $day => $name) {
            if (in_array($day, $existing, true)) {
                continue;
            }

            Holiday::create([
                'tenant_id'  => $tenant->id,
                'branch_id'  => null,
                'date'       => "{$year}-{$day}",
                'name'       => $name,
                'closed'     => true,
                'created_by' => $userId,
            ]);
            $added++;
        }

        return $added;
    }

    public static function on(Tenant $tenant, string $branchId, string $date, bool $closedOnly = false)
    {
        if (!self::available()) {
            return collect();
        }

        return Holiday::where('tenant_id', $tenant->id)
            ->where('date', $date)
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branchId))
            ->when($closedOnly, fn ($q) => $q->where('closed', true))
            ->orderBy('name')
            ->get();
    }

    public static function hasHours(): bool
    {
        static $has = null;

        return $has ??= self::available() && Schema::hasColumn('holidays', 'open_from');
    }

    public static function hours(?Holiday $holiday): ?array
    {
        if (!$holiday || !self::hasHours() || !$holiday->open_from || !$holiday->open_until) {
            return null;
        }

        return ['from' => substr((string) $holiday->open_from, 0, 5), 'until' => substr((string) $holiday->open_until, 0, 5)];
    }

    public static function closure(Tenant $tenant, string $branchId, string $date): ?array
    {
        $holidays = self::on($tenant, $branchId, $date, true);

        if ($holidays->isEmpty()) {
            return null;
        }

        $full = $holidays->first(fn (Holiday $h) => self::hours($h) === null);
        $holiday = $full ?? $holidays->first();

        return ['name' => $holiday->name] + (self::hours($holiday) ?? ['from' => null, 'until' => null]);
    }

    public static function fullDay(?array $closure): bool
    {
        return $closure !== null && $closure['from'] === null;
    }

    public static function allows(?array $closure, string $start, string $end): bool
    {
        if ($closure === null) {
            return true;
        }

        return $closure['from'] !== null && $closure['from'] <= $start && $end <= $closure['until'];
    }

    public static function clip(array $ranges, ?array $closure, string $startKey = 'opens', string $endKey = 'closes'): array
    {
        if ($closure === null) {
            return $ranges;
        }

        if ($closure['from'] === null) {
            return [];
        }

        return array_values(array_filter(array_map(fn (array $range) => array_merge($range, [
            $startKey => max($range[$startKey], $closure['from']),
            $endKey   => min($range[$endKey], $closure['until']),
        ]), $ranges), fn (array $range) => $range[$startKey] < $range[$endKey]));
    }

    public static function describe(?array $closure): string
    {
        if ($closure === null) {
            return '';
        }

        return $closure['from'] === null ? $closure['name'] : "{$closure['name']}: solo se atiende de {$closure['from']} a {$closure['until']}";
    }
}
