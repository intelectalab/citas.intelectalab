<?php

namespace App\Support;

use App\Models\Tenant;
use App\Models\User;
use App\Support\Backups\Restorer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class WeeklyDigest
{
    public const TYPE = 'digest.weekly';

    public const FROM_HOUR = 8;

    public const UNTIL_HOUR = 12;

    public const MISSES = 3;

    public const MISS_PERCENT = 10;

    private const DAYS = ['domingos', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábados'];

    public static function run(): int
    {
        $sent = 0;
        $tenants = Tenant::where('status', 'active')->whereNotIn('id', Restorer::pausedTenants())->with(['settings', 'activeSubscription.plan'])->get();

        TenantJobs::forEachTenant($tenants, function (Tenant $tenant) use (&$sent) {
            try {
                $sent += self::send($tenant) ? 1 : 0;
            } catch (\Throwable $e) {
                report($e);
            }
        });

        return $sent;
    }

    public static function due(Tenant $tenant): bool
    {
        $now = now($tenant->zone());

        return $now->isMonday() && $now->hour >= self::FROM_HOUR && $now->hour < self::UNTIL_HOUR;
    }

    public static function send(Tenant $tenant): bool
    {
        if (!self::due($tenant)) {
            return false;
        }

        $users = User::where('tenant_id', $tenant->id)->where('status', 'active')->whereIn('id', Notifier::adminIds($tenant->id))->get()
            ->filter(fn (User $user) => Notifier::wants($tenant->id, $user->id, self::TYPE));

        if ($users->isEmpty()) {
            return false;
        }

        $week = now($tenant->zone())->startOfDay()->subWeek();
        $key = 'weekly-digest:' . $week->toDateString();
        $done = DB::table('user_notifications')->where('tenant_id', $tenant->id)->where('dedupe_key', $key)->pluck('user_id')->all();
        $users = $users->reject(fn (User $user) => in_array($user->id, $done, true));

        if ($users->isEmpty() || !($digest = self::build($tenant, $week))) {
            return false;
        }

        foreach ($users as $user) {
            $lines = array_filter([$user->allows('reports.money') ? $digest['sold'] : null, $digest['visits'], $digest['clients'], $digest['advice']]);
            Notifier::send($tenant->id, $user->id, self::TYPE, "Tu semana del {$digest['range']}", implode(' ', $lines), '/home', 'tenant', $tenant->id, $key);

            if ($user->is_owner && $user->phone && ($template = PlatformWhatsApp::template('weekly'))) {
                PlatformWhatsApp::direct((string) $user->phone, null, $template, [$tenant->name, $digest['range'], implode(' ', array_filter([$digest['sold'], $digest['visits'], $digest['clients']])), $digest['advice']]);
            }
        }

        return true;
    }

    private static function figures(Tenant $tenant, Carbon $from): array
    {
        $to = $from->copy()->addWeek();
        $between = fn ($query, string $column) => $query->where($column, '>=', $from->toIso8601String())->where($column, '<', $to->toIso8601String());
        $visits = $between(DB::table('appointments')->where('tenant_id', $tenant->id), 'starts_at')->groupBy('status')->selectRaw('status, count(*) AS total')->pluck('total', 'status');

        return [
            'sold'    => $tenant->hasModule('pos') ? HomeBoard::collected($tenant->id, Currency::of($tenant), null, $from, $to) : null,
            'done'    => (int) ($visits[AppointmentFlow::COMPLETED] ?? 0),
            'missed'  => (int) ($visits[AppointmentFlow::NO_SHOW] ?? 0),
            'clients' => $between(DB::table('customers')->where('tenant_id', $tenant->id)->whereNull('deleted_at'), 'created_at')->count(),
            'active'  => (int) $visits->sum(),
        ];
    }

    private static function versus(float $now, float $before, callable $show): string
    {
        return $now === $before ? 'igual que la semana anterior' : 'la semana anterior: ' . $show($before);
    }

    public static function build(Tenant $tenant, Carbon $week): ?array
    {
        $now = self::figures($tenant, $week);
        $before = self::figures($tenant, $week->copy()->subWeek());

        if ($now['active'] + $before['active'] + $now['clients'] + $before['clients'] === 0 && !((float) $now['sold']) && !((float) $before['sold'])) {
            return null;
        }

        $money = fn (float $value) => Currency::format($value, Currency::of($tenant));
        $whole = fn (float $value) => (string) (int) $value;
        $sunday = $week->copy()->addDays(6);
        $words = $tenant->vocabulary();
        $clients = mb_strtolower($words['clients'] ?? 'Clientes');
        $new = ($words['client_gender'] ?? null) === 'f' ? 'nuevas' : 'nuevos';
        $day = fn (Carbon $at, string $format) => $at->copy()->locale('es')->isoFormat($format);

        return [
            'range'   => $day($week, $week->month === $sunday->month ? 'D' : 'D [de] MMMM') . ' al ' . $day($sunday, 'D [de] MMMM'),
            'sold'    => $now['sold'] === null ? null : 'Vendiste ' . $money($now['sold']) . ' (' . self::versus($now['sold'], (float) $before['sold'], $money) . ').',
            'visits'  => 'Citas atendidas: ' . $now['done'] . ' (' . self::versus($now['done'], $before['done'], $whole) . '). Faltas: ' . $now['missed'] . ' (' . self::versus($now['missed'], $before['missed'], $whole) . ').',
            'clients' => ucfirst($clients) . " {$new}: " . $now['clients'] . ' (' . self::versus($now['clients'], $before['clients'], $whole) . ').',
            'advice'  => self::advice($tenant, $now),
        ];
    }

    private static function advice(Tenant $tenant, array $now): string
    {
        $expected = $now['done'] + $now['missed'];

        if ($now['missed'] >= self::MISSES && $now['missed'] * 100 >= self::MISS_PERCENT * $expected) {
            return 'Idea: pide un adelanto en tus servicios más largos para tener menos faltas.';
        }

        $quiet = QuietHours::suggestions($tenant)[0] ?? null;

        if ($quiet) {
            return 'Idea: los ' . self::DAYS[$quiet['weekday']] . " de {$quiet['starts_local']} a {$quiet['ends_local']} es cuando menos se llena tu agenda. Prueba un precio en horas vacías.";
        }

        return 'Tu agenda se mantiene pareja: buen trabajo.';
    }
}
