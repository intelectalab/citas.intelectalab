<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class TenantStanding
{
    private const CALM = ['near', 'failed'];

    public static function all(?PlatformReports $reports = null, ?array $overdue = null): Collection
    {
        $reports ??= new PlatformReports();
        $health = collect(TenantHealth::report()['rows'])->keyBy('id');
        $owing = collect($overdue ?? Dunning::overdueList())->keyBy(fn ($row) => $row['tenant']['id'] ?? '');

        $rows = [];

        foreach ($reports->tenants() as $tenant) {
            $row = $health[$tenant->id] ?? null;
            $debt = $owing[$tenant->id] ?? null;
            [$text, $tone] = self::reason($tenant->status, $row, $debt);

            $rows[$tenant->id] = [
                'id'          => $tenant->id,
                'status'      => $tenant->status,
                'state_label' => PlatformReports::STATUSES[$tenant->status],
                'reason'      => $text,
                'tone'        => $tone,
                'score'       => $row['score'] ?? 0,
                'risk'        => ($row['level'] ?? null) === 'high',
                'owes'        => $debt !== null,
                'trial'       => $tenant->status === 'trial',
                'signals'     => $row['signals'] ?? [],
            ];
        }

        return collect($rows);
    }

    public static function order(array $a, array $b): int
    {
        return [$b['score'], $b['owes'], $b['tone'] === 'muted' ? 0 : 1] <=> [$a['score'], $a['owes'], $a['tone'] === 'muted' ? 0 : 1];
    }

    public static function reason(string $status, ?array $row, ?array $debt): array
    {
        if (in_array($status, ['suspended', 'canceled'], true)) {
            return [PlatformReports::STATUSES[$status], 'muted'];
        }

        if ($debt) {
            $days = (int) $debt['day'];

            return [$days === 0 ? 'Su pago venció hoy' : 'Su pago venció hace ' . self::days($days), 'late'];
        }

        $signals = array_column($row['signals'] ?? [], 'key');
        $left = $row['trial_days_left'] ?? null;

        return match (true) {
            in_array('leaving', $signals, true)    => ['Pidió la baja', 'risk'],
            in_array('overdue', $signals, true)    => [PlatformReports::STATUSES[$status], 'late'],
            in_array('trial_soon', $signals, true) => [$left === 0 ? 'Su prueba termina hoy' : 'Su prueba termina en ' . self::days((int) $left), 'trial'],
            in_array('idle', $signals, true)       => [$row['days_away'] === null ? 'Nadie ha ingresado todavía' : 'No entra hace ' . self::days((int) $row['days_away']), 'risk'],
            in_array('no_data', $signals, true)    => ['Todavía no carga sus datos', $status === 'trial' ? 'trial' : 'risk'],
            $status === 'trial'                    => [$left === null ? 'En prueba' : 'En prueba, le quedan ' . self::days((int) $left), 'trial'],
            in_array('low_use', $signals, true)    => ['Lo usa poco', 'watch'],
            (bool) array_intersect($signals, self::CALM) => [collect($row['signals'])->firstWhere('key', in_array('near', $signals, true) ? 'near' : 'failed')['label'], 'watch'],
            default                                => ['Al día', 'ok'],
        };
    }

    private static function days(int $days): string
    {
        return $days . ($days === 1 ? ' día' : ' días');
    }

    public static function since(?string $date): ?string
    {
        return $date ? Carbon::parse($date)->locale('es')->isoFormat('D [de] MMMM') : null;
    }
}
