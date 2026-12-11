<?php

namespace App\Support;

use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class Rooms
{
    public const NONE = 'none';
    public const OBSERVE = 'observe';
    public const DISABLE = 'disable';

    public const TYPES = [
        'sala'        => ['Sala', 'room'],
        'consultorio' => ['Consultorio', 'room'],
        'cabina'      => ['Cabina', 'room'],
        'sillon'      => ['Sillón', 'room'],
        'camilla'     => ['Camilla', 'room'],
        'mesa'        => ['Mesa de trabajo', 'room'],
        'topico'      => ['Tópico', 'room'],
        'sala_grupal' => ['Sala grupal', 'room'],
        'quirofano'   => ['Quirófano', 'room'],
        'equipo'      => ['Equipo', 'equipment'],
    ];

    public static function typed(): bool
    {
        static $has = null;

        return $has ??= Schema::hasColumn('rooms', 'space_type');
    }

    public static function typeOf(object $room): string
    {
        $type = $room->space_type ?? null;

        if ($type && isset(self::TYPES[$type]) && self::TYPES[$type][1] === ($room->kind ?? 'room')) {
            return $type;
        }

        return ($room->kind ?? null) === 'equipment' ? 'equipo' : 'sala';
    }

    public static function typeLabel(object $room): string
    {
        return self::TYPES[self::typeOf($room)][0];
    }

    public static function typeOptions(): array
    {
        return collect(self::TYPES)->map(fn (array $t, string $value) => ['value' => $value, 'label' => $t[0], 'kind' => $t[1]])->values()->all();
    }

    public static function hasParent(): bool
    {
        static $has = null;

        return $has ??= Schema::hasColumn('rooms', 'parent_id');
    }

    public static function mode(?Tenant $tenant): string
    {
        $mode = $tenant ? (string) AppointmentFlow::rule($tenant, 'resources.equipment_down') : self::NONE;

        return in_array($mode, [self::OBSERVE, self::DISABLE], true) ? $mode : self::NONE;
    }

    public static function listing(Tenant $tenant, ?string $branchId = null): Collection
    {
        $columns = ['id', 'branch_id', 'name', 'description', 'kind', 'status', 'created_at'];

        $all = DB::table('rooms')
            ->where('tenant_id', $tenant->id)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('name')
            ->get([...$columns, ...(self::hasParent() ? ['parent_id'] : []), ...(\App\Support\CatalogExtras::roomFields() ? ['capacity', 'maintenance_reason', 'maintenance_since'] : []), ...(self::typed() ? ['space_type'] : [])]);

        $mode = self::mode($tenant);
        $blocksNow = RoomBlocks::ready() ? DB::table('room_blocks')->where('tenant_id', $tenant->id)->where('starts_at', '<=', now())->where('ends_at', '>', now())->orderBy('ends_at')->get(['id', 'room_id', 'reason', 'ends_at'])->keyBy('room_id') : collect();
        $branchNames = DB::table('branches')->where('tenant_id', $tenant->id)->pluck('name', 'id');
        $roomNames = $all->pluck('name', 'id');
        $down = $all
            ->filter(fn (object $r) => $r->kind === 'equipment' && $r->status !== 'active' && !empty($r->parent_id ?? null))
            ->groupBy('parent_id');

        return $all->map(function (object $room) use ($branchNames, $roomNames, $down, $mode, $blocksNow, $tenant) {
            $block = $blocksNow[$room->id] ?? null;
            $downHere = $mode === self::NONE ? [] : ($down[$room->id] ?? collect())->pluck('name')->values()->all();
            $autoDown = $mode === self::DISABLE && $room->status === 'active' && $downHere !== [];

            return [
                'id'               => $room->id,
                'branch_id'        => $room->branch_id,
                'branch_name'      => $branchNames[$room->branch_id] ?? null,
                'name'             => $room->name,
                'description'      => $room->description,
                'kind'             => $room->kind,
                'type'             => self::typeOf($room),
                'type_label'       => self::typeLabel($room),
                'status'           => $room->status,
                'effective_status' => $autoDown ? 'inactive' : $room->status,
                'auto_down'        => $autoDown,
                'down_equipment'   => $downHere,
                'parent_id'        => $room->parent_id ?? null,
                'parent_name'      => !empty($room->parent_id ?? null) ? ($roomNames[$room->parent_id] ?? null) : null,
                'created_at'       => $room->created_at,
                'capacity'         => (int) ($room->capacity ?? 1),
                'maintenance_reason' => $room->maintenance_reason ?? null,
                'maintenance_since' => $room->maintenance_since ?? null,
                'block_now'        => $block ? ['id' => $block->id, 'reason' => $block->reason, 'ends_at' => Carbon::parse($block->ends_at)->setTimezone($tenant->zone())->format('Y-m-d\\TH:i')] : null,
            ];
        })->values();
    }

    public static function modeChanged(Tenant $tenant, string $oldMode): void
    {
        try {
            $newMode = self::mode($tenant);

            if ($oldMode === $newMode || ($oldMode !== self::DISABLE && $newMode === self::NONE) || !self::hasParent()) {
                return;
            }

            $down = DB::table('rooms')
                ->where('tenant_id', $tenant->id)
                ->where('kind', 'equipment')
                ->where('status', '!=', 'active')
                ->whereNotNull('parent_id')
                ->orderBy('name')
                ->get(['name', 'parent_id'])
                ->groupBy('parent_id');

            if ($down->isEmpty()) {
                return;
            }

            $rooms = DB::table('rooms')->whereIn('id', $down->keys())->where('status', 'active')->get(['id', 'name', 'branch_id']);
            $branches = DB::table('branches')->where('tenant_id', $tenant->id)->pluck('name', 'id');

            foreach ($rooms as $room) {
                $names = $down[$room->id]->pluck('name')->implode(', ');

                [$type, $title, $body] = match (true) {
                    $newMode === self::DISABLE => ['room.down', "{$room->name} quedó fuera de uso", "Configuración ahora apaga la sala si un equipo está fuera de uso. Equipo fuera de uso: {$names}."],
                    $oldMode === self::DISABLE => ['room.up', "{$room->name} volvió a estar en uso", "Configuración ya no apaga la sala por sus equipos. Sigue fuera de uso: {$names}."],
                    default                    => ['room.observed', 'Equipo fuera de uso en una sala', "{$names}, de {$room->name}, está fuera de uso. La sala sigue en uso."],
                };

                foreach (array_unique([...Notifier::adminIds($tenant->id), ...Notifier::managerIds($tenant->id, $room->branch_id)]) as $userId) {
                    Notifier::send($tenant->id, $userId, $type, $title, implode(' · ', array_filter([$body, $branches[$room->branch_id] ?? null])), '/rooms', 'room', $room->id);
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function equipmentChanged(Tenant $tenant, object $equipment, string $oldStatus, string $newStatus): void
    {
        try {
            $mode = self::mode($tenant);

            if ($mode === self::NONE || $oldStatus === $newStatus || $equipment->kind !== 'equipment' || empty($equipment->parent_id ?? null)) {
                return;
            }

            $room = DB::table('rooms')->where('id', $equipment->parent_id)->first();

            if (!$room) {
                return;
            }

            $branch = DB::table('branches')->where('id', $room->branch_id)->value('name');
            $wentDown = $newStatus !== 'active';
            $othersDown = DB::table('rooms')
                ->where('parent_id', $room->id)
                ->where('id', '!=', $equipment->id)
                ->where('kind', 'equipment')
                ->where('status', '!=', 'active')
                ->exists();

            if ($mode === self::DISABLE) {
                if ($room->status !== 'active' || $othersDown) {
                    return;
                }

                [$type, $title, $body] = $wentDown
                    ? ['room.down', "{$room->name} quedó fuera de uso", "Su equipo {$equipment->name} está fuera de uso. Volverá sola cuando el equipo vuelva."]
                    : ['room.up', "{$room->name} volvió a estar en uso", "Su equipo {$equipment->name} ya está en uso."];
            } else {
                [$type, $title, $body] = $wentDown
                    ? ['room.observed', 'Equipo fuera de uso en una sala', "{$equipment->name}, de {$room->name}, está fuera de uso. La sala sigue en uso."]
                    : ['room.up', 'Equipo de vuelta en uso', "{$equipment->name}, de {$room->name}, ya está en uso."];
            }

            foreach (array_unique([...Notifier::adminIds($tenant->id), ...Notifier::managerIds($tenant->id, $room->branch_id)]) as $userId) {
                if (Notifier::lastTypeFor($userId, 'room', $equipment->id) === $type) {
                    continue;
                }

                Notifier::send($tenant->id, $userId, $type, $title, implode(' · ', array_filter([$body, $branch])), '/rooms', 'room', $equipment->id);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
