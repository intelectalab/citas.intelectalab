<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Professional;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ProfessionalHistory
{
    public const SETUP = ['professional_schedules', 'professional_specialties', 'service_professionals', 'availability_blocks', 'commission_rules', 'calendar_feeds', 'customers'];

    private static ?array $references = null;

    public static function references(): array
    {
        return self::$references ??= collect(DB::select(<<<'SQL'
            SELECT cl.relname AS table_name, a.attname AS column_name
            FROM pg_constraint c
            JOIN pg_class cl ON cl.oid = c.conrelid
            JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY (c.conkey)
            WHERE c.contype = 'f' AND c.confrelid = 'public.professionals'::regclass
            SQL))
            ->map(fn ($row) => [$row->table_name, $row->column_name])
            ->all();
    }

    public static function has(Professional $professional): bool
    {
        foreach (self::references() as [$table, $column]) {
            if (in_array($table, self::SETUP, true)) {
                continue;
            }

            if (DB::table($table)->where($column, $professional->id)->exists()) {
                return true;
            }
        }

        return false;
    }

    public static function forget(Professional $professional): void
    {
        DB::transaction(function () use ($professional) {
            foreach (self::references() as [$table, $column]) {
                if (in_array($table, self::SETUP, true) && $table !== 'customers') {
                    DB::table($table)->where($column, $professional->id)->delete();
                }
            }

            $professional->delete();
        });
    }

    public static function future(Professional $professional)
    {
        return Appointment::where('tenant_id', $professional->tenant_id)
            ->where('professional_id', $professional->id)
            ->where('starts_at', '>', now())
            ->whereIn('status', [AppointmentFlow::PENDING, AppointmentFlow::CONFIRMED, AppointmentFlow::CHECKED_IN]);
    }

    public static function futureList(Professional $professional): array
    {
        return self::future($professional)
            ->with(['customer:id,first_name,last_name', 'branch:id,name,timezone', 'service:id,name'])
            ->orderBy('starts_at')
            ->limit(20)
            ->get()
            ->map(fn (Appointment $a) => self::row($a))
            ->all();
    }

    public static function transferOptions(Professional $professional): array
    {
        $future = self::future($professional)->get(['service_id', 'branch_id']);

        if ($future->isEmpty()) {
            return [];
        }

        $services = $future->pluck('service_id')->unique()->values()->all();
        $branches = $future->pluck('branch_id')->unique()->values()->all();
        $assigned = DB::table('service_professionals')->whereIn('service_id', $services)->get(['service_id', 'professional_id'])->groupBy('service_id');

        return Professional::where('tenant_id', $professional->tenant_id)
            ->where('id', '!=', $professional->id)
            ->where(fn ($q) => $q->whereNull('status_id')->orWhereNotIn('status_id', DB::table('statuses')->where('slug', 'inactive')->select('id')))
            ->whereIn('id', \App\Models\ProfessionalSchedule::whereIn('branch_id', $branches)->select('professional_id'))
            ->orderBy('display_name')
            ->get()
            ->filter(function (Professional $p) use ($services, $assigned) {
                foreach ($services as $serviceId) {
                    $people = ($assigned[$serviceId] ?? collect())->pluck('professional_id')->all();

                    if ($people === [] || in_array($p->id, $people, true)) {
                        return true;
                    }
                }

                return false;
            })
            ->map(fn (Professional $p) => ['id' => $p->id, 'display_name' => $p->display_name])
            ->values()
            ->all();
    }

    public static function transfer(Tenant $tenant, Professional $from, Professional $to, ?User $user, bool $apply): array
    {
        $to->loadMissing('status');
        $moved = [];
        $blocked = [];

        DB::beginTransaction();

        try {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['appointments:' . $tenant->id]);

            $appointments = self::future($from)
                ->with(['customer:id,first_name,last_name', 'branch', 'service.status'])
                ->orderBy('starts_at')
                ->lockForUpdate()
                ->get();

            foreach ($appointments as $appointment) {
                $row = self::row($appointment);
                $reason = self::cannotMove($tenant, $appointment, $to);

                if ($reason !== null) {
                    $blocked[] = $row + ['reason' => $reason];

                    continue;
                }

                $appointment->update(['professional_id' => $to->id]);

                if ($apply) {
                    AppointmentEvents::record($appointment, $appointment->status, $appointment->status, $user, "Se pasó de {$from->display_name} a {$to->display_name} al desactivar a {$from->display_name}", ['notify', 'payment_links', 'packages', 'messaging']);
                }

                $moved[] = $row;
            }

            $apply ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        return ['to' => ['id' => $to->id, 'display_name' => $to->display_name], 'moved' => $moved, 'blocked' => $blocked];
    }

    private static function cannotMove(Tenant $tenant, Appointment $appointment, Professional $to): ?string
    {
        $service = $appointment->service;
        $branch = $appointment->branch;

        if (!$service instanceof Service || !$branch instanceof Branch) {
            return 'La cita no tiene servicio o sede.';
        }

        $start = Carbon::parse($appointment->starts_at)->setTimezone(AppointmentScheduler::timezone($branch, $tenant));
        $duration = (int) $appointment->starts_at->diffInMinutes($appointment->ends_at);
        $check = (new AppointmentScheduler($tenant))->check($service, $to, $branch, $start, $duration, $appointment->id);

        if ($check['ok']) {
            return null;
        }

        $first = $check['reasons'][0];

        return $first['message'] . ($first['detail'] !== '' ? " ({$first['detail']})" : '');
    }

    private static function row(Appointment $a): array
    {
        return [
            'id'        => $a->id,
            'code'      => $a->code,
            'starts_at' => $a->starts_at->copy()->setTimezone($a->branch?->timezone ?: 'America/Lima')->format('Y-m-d\TH:i'),
            'customer'  => $a->customer ? Person::name($a->customer) : null,
            'service'   => $a->service?->name,
            'branch'    => $a->branch?->name,
        ];
    }
}
