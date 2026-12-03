<?php

namespace App\Support;

use App\Models\BusinessType;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class BusinessTemplateVersions
{
    public const REASONS = [
        'initial'  => 'Versión con la que empezó',
        'created'  => 'Se creó el rubro',
        'updated'  => 'Se cambió la plantilla',
        'reset'    => 'Volvió a la plantilla de fábrica',
        'restored' => 'Volvió a una versión anterior',
    ];

    public const PARTS = [
        'template'      => 'servicios y ficha',
        'default_rules' => 'reglas',
        'modules_off'   => 'módulos',
        'vocabulary'    => 'vocabulario',
        'dependents'    => 'dependientes',
    ];

    public static ?string $reason = null;

    public static ?int $restoredFrom = null;

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready) {
            return true;
        }

        $has = Schema::hasTable('business_type_versions');
        self::$ready = $has ?: null;

        return $has;
    }

    public static function forget(): void
    {
        self::$ready = null;
    }

    public static function record(BusinessType $type): void
    {
        if (!self::ready()) {
            return;
        }

        $snapshot = self::snapshotOf($type);
        $last = DB::table('business_type_versions')->where('business_type_id', $type->id)->orderByDesc('number')->first();

        if ($last && self::same(json_decode((string) $last->snapshot, true) ?: [], $snapshot)) {
            return;
        }

        $actor = auth()->user();

        if (!$last && !$type->wasRecentlyCreated) {
            $original = [];

            foreach (BusinessTemplates::FACTORY_KEYS as $key) {
                $value = $type->getOriginal($key);
                $original[$key] = is_array($value) ? $value : (is_string($value) ? (json_decode($value, true) ?: []) : []);
            }

            if (!self::same($original, $snapshot)) {
                DB::table('business_type_versions')->insert([
                    'id'               => (string) Str::uuid(),
                    'business_type_id' => $type->id,
                    'number'           => 1,
                    'reason'           => 'initial',
                    'snapshot'         => json_encode($original, JSON_UNESCAPED_UNICODE),
                    'created_at'       => now(),
                ]);
                $last = (object) ['number' => 1];
            }
        }

        DB::table('business_type_versions')->insert([
            'id'               => (string) Str::uuid(),
            'business_type_id' => $type->id,
            'number'           => ($last->number ?? 0) + 1,
            'reason'           => self::$reason ?? ($last ? 'updated' : ($type->wasRecentlyCreated ? 'created' : 'initial')),
            'snapshot'         => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
            'actor_user_id'    => $actor instanceof User ? $actor->id : null,
            'actor_name'       => $actor instanceof User ? Person::name($actor) : null,
            'restored_from'    => self::$restoredFrom,
            'created_at'       => now(),
        ]);
    }

    public static function list(BusinessType $type): array
    {
        if (!self::ready()) {
            return [];
        }

        $rows = DB::table('business_type_versions')->where('business_type_id', $type->id)->orderByDesc('number')->get();

        if ($rows->isEmpty()) {
            self::record($type);
            $rows = DB::table('business_type_versions')->where('business_type_id', $type->id)->orderByDesc('number')->get();
        }

        $current = self::snapshotOf($type);
        $found = false;
        $rows = $rows->values();

        return $rows->map(function ($row, $index) use ($current, &$found, $rows) {
            $item = self::summary($row, $current);
            $item['current'] = $item['current'] && !$found;
            $found = $found || $item['current'];
            $previous = $rows->get($index + 1);
            $item['changes'] = $previous ? self::changes(json_decode((string) $previous->snapshot, true) ?: [], json_decode((string) $row->snapshot, true) ?: []) : null;

            return $item;
        })->values()->all();
    }

    public static function show(BusinessType $type, string $version): array
    {
        $row = self::find($type, $version);
        $snapshot = json_decode((string) $row->snapshot, true) ?: [];

        return self::summary($row, self::snapshotOf($type)) + ['snapshot' => $snapshot];
    }

    public static function restore(Request $request, BusinessType $type, string $version): BusinessType
    {
        $row = self::find($type, $version);
        $snapshot = json_decode((string) $row->snapshot, true) ?: [];

        if (!empty($snapshot['template'])) {
            TemplateSchema::assertValid($snapshot['template']);
        }

        $before = self::snapshotOf($type);
        self::$reason = 'restored';
        self::$restoredFrom = (int) $row->number;

        try {
            $type->fill(array_intersect_key($snapshot, array_flip(BusinessTemplates::FACTORY_KEYS)))->save();
        } finally {
            self::$reason = null;
            self::$restoredFrom = null;
        }

        Audit::log($request, 'business_type.updated', [
            'entity_type'  => 'business_type',
            'entity_id'    => $type->id,
            'entity_label' => $type->name,
            'before'       => ['versión' => 'Antes de volver: ' . self::describe($before)],
            'after'        => ['versión' => "Versión {$row->number}: " . self::describe($snapshot)],
        ]);

        return $type->fresh();
    }

    public static function snapshotOf(BusinessType $type): array
    {
        $out = [];

        foreach (BusinessTemplates::FACTORY_KEYS as $key) {
            $value = $type->getAttribute($key);
            $out[$key] = is_array($value) ? $value : (is_string($value) ? (json_decode($value, true) ?: []) : []);
        }

        return $out;
    }

    public static function describe(array $snapshot): string
    {
        $template = $snapshot['template'] ?? [];
        $services = collect($template['categories'] ?? [])->sum(fn ($c) => count($c['services'] ?? []));

        return sprintf('%d categorías, %d servicios, %d reglas', count($template['categories'] ?? []), $services, count($snapshot['default_rules'] ?? []));
    }

    public static function changes(array $before, array $after): ?string
    {
        $parts = [];

        foreach (self::PARTS as $key => $label) {
            if (!self::same($before[$key] ?? [], $after[$key] ?? [])) {
                $parts[] = $label;
            }
        }

        return $parts ? 'Cambió: ' . implode(', ', $parts) : null;
    }

    private static function find(BusinessType $type, string $version): object
    {
        abort_unless(self::ready(), 503, 'Falta actualizar la base de datos: ejecuta php artisan migrate.');

        $row = DB::table('business_type_versions')->where('business_type_id', $type->id)
            ->when(ctype_digit($version), fn ($q) => $q->where('number', (int) $version), fn ($q) => $q->where('id', $version))
            ->first();

        abort_if($row === null, 404, 'Esa versión no existe.');

        return $row;
    }

    private static function summary(object $row, array $current): array
    {
        $snapshot = json_decode((string) $row->snapshot, true) ?: [];

        return [
            'id'            => $row->id,
            'number'        => (int) $row->number,
            'reason'        => $row->reason,
            'reason_label'  => self::REASONS[$row->reason] ?? $row->reason,
            'restored_from' => $row->restored_from !== null ? (int) $row->restored_from : null,
            'by'            => $row->reason === 'initial' ? null : $row->actor_name,
            'at'            => \Illuminate\Support\Carbon::parse($row->created_at)->toIso8601String(),
            'summary'       => self::describe($snapshot),
            'current'       => self::same($snapshot, $current),
        ];
    }

    private static function same(array $a, array $b): bool
    {
        return self::normalize($a) === self::normalize($b);
    }

    private static function normalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn ($v) => self::normalize($v), $value);
    }
}
