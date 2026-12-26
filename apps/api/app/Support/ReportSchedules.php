<?php

namespace App\Support;

use App\Models\AuditEvent;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Backups\Restorer;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ReportSchedules
{
    public const HOUR = 8;

    public const MAX_RECIPIENTS = 5;

    public const LIMIT = 30;

    public const FREQUENCIES = ['daily' => 'Cada día', 'weekly' => 'Cada lunes', 'monthly' => 'El primero de cada mes'];

    public const AUDIT = 'report.scheduled';

    public static function next(Tenant $tenant, string $frequency, ?Carbon $after = null): Carbon
    {
        $now = ($after ?? now())->copy()->setTimezone($tenant->zone());
        $at = $now->copy()->setTime(self::HOUR, 0);

        $at = match ($frequency) {
            'weekly'  => $at->startOfWeek(Carbon::MONDAY)->setTime(self::HOUR, 0),
            'monthly' => $at->startOfMonth()->setTime(self::HOUR, 0),
            default   => $at,
        };

        while ($at->lte($now)) {
            $at = match ($frequency) {
                'weekly'  => $at->addWeek(),
                'monthly' => $at->addMonthNoOverflow(),
                default   => $at->addDay(),
            };
        }

        return $at->utc();
    }

    public static function present(object $row): array
    {
        return [
            'id'              => $row->id,
            'saved_report_id' => $row->saved_report_id,
            'name'            => $row->name ?? null,
            'frequency'       => $row->frequency,
            'format'          => $row->format,
            'recipients'      => json_decode((string) $row->recipients, true) ?: [],
            'active'          => (bool) $row->active,
            'next_run_at'     => Carbon::parse($row->next_run_at)->toIso8601String(),
            'last_run_at'     => $row->last_run_at ? Carbon::parse($row->last_run_at)->toIso8601String() : null,
            'last_error'      => $row->last_error,
        ];
    }

    private static function rows(User $user)
    {
        return DB::table('report_schedules as p')->join('saved_reports as r', 'r.id', '=', 'p.saved_report_id')
            ->where('p.tenant_id', $user->tenant_id)->where('p.user_id', $user->id)->select(['p.*', 'r.name']);
    }

    public static function listFor(User $user): array
    {
        return self::rows($user)->orderByRaw('lower(r.name)')->orderBy('p.created_at')->get()->map(fn (object $row) => self::present($row))->all();
    }

    public static function own(User $user, string $id): object
    {
        $row = Str::isUuid($id) ? DB::table('report_schedules')->where('tenant_id', $user->tenant_id)->where('id', $id)->first() : null;
        abort_unless($row !== null, 404, 'Ese envío ya no existe.');
        abort_unless($row->user_id === $user->id, 403, 'Solo quien programó el envío puede cambiarlo.');

        return $row;
    }

    public static function emails(array $recipients): array
    {
        return array_values(array_unique(array_map(fn (string $email) => Str::lower(trim($email)), $recipients)));
    }

    public static function outsiders(string $tenantId, array $recipients): array
    {
        $team = DB::table('users')->where('tenant_id', $tenantId)->where('status', 'active')->whereIn(DB::raw('lower(email)'), $recipients)->pluck('email')
            ->map(fn (string $email) => Str::lower($email))->all();

        return array_values(array_diff($recipients, $team));
    }

    private static function check(User $user, array $data, ?object $before): array
    {
        $saved = SavedReports::find($user, $data['saved_report_id']);

        if (!$saved) {
            ReportQuery::fail('saved_report_id', 'Ese reporte guardado ya no existe.');
        }

        $query = SavedReports::query($saved);

        if (($query['period'] ?? null) === 'custom') {
            ReportQuery::fail('saved_report_id', 'Este reporte tiene fechas fijas y saldría siempre igual. Guárdalo con un periodo como «Últimos 7 días».');
        }

        ReportBuilder::resolve($user, $query);
        $recipients = self::emails($data['recipients']);
        $known = $before ? (json_decode((string) $before->recipients, true) ?: []) : [];
        $outsiders = self::outsiders($user->tenant_id, $recipients);
        $new = $before && $before->saved_report_id === $saved->id ? array_values(array_diff($outsiders, $known)) : $outsiders;

        if ($new && !filter_var($data['confirm_external'] ?? false, FILTER_VALIDATE_BOOL)) {
            throw ValidationException::withMessages(['confirm_external' => 'Estos correos no son de tu equipo y recibirán datos de tu negocio: ' . implode(', ', $new) . '. Confirma para continuar.']);
        }

        return [$saved, $recipients, $outsiders];
    }

    private static function audit(User $user, object $saved, array $data, array $recipients, array $outsiders, ?Request $request): void
    {
        AuditEvent::create([
            'tenant_id'     => $user->tenant_id,
            'actor_user_id' => $user->id,
            'action'        => self::AUDIT,
            'entity_type'   => 'reports',
            'ip_address'    => $request?->ip(),
            'user_agent'    => mb_substr((string) $request?->userAgent(), 0, 500),
            'after_data'    => [
                'title'      => $saved->name,
                'frequency'  => self::FREQUENCIES[$data['frequency']],
                'format'     => $data['format'],
                'recipients' => $recipients,
                'outside'    => $outsiders,
            ],
        ]);
    }

    public static function save(User $user, array $data, ?string $id = null, ?Request $request = null): array
    {
        $before = $id ? self::own($user, $id) : null;
        $tenant = ReportBuilder::tenantOf($user);
        [$saved, $recipients, $outsiders] = self::check($user, $data, $before);
        $active = (bool) ($data['active'] ?? true);
        $values = [
            'saved_report_id' => $saved->id,
            'frequency'       => $data['frequency'],
            'format'          => $data['format'],
            'recipients'      => json_encode($recipients),
            'active'          => $active,
            'updated_at'      => now(),
        ];

        if (!$before && DB::table('report_schedules')->where('tenant_id', $tenant->id)->where('user_id', $user->id)->count() >= self::LIMIT) {
            ReportQuery::fail('saved_report_id', 'Ya tienes ' . self::LIMIT . ' envíos programados. Quita uno que no uses.');
        }

        if (!$before || $before->frequency !== $data['frequency'] || ($active && !$before->active)) {
            $values += ['next_run_at' => self::next($tenant, $data['frequency']), 'last_error' => null];
        }

        if ($before) {
            DB::table('report_schedules')->where('id', $before->id)->update($values);
        } else {
            $id = (string) Str::uuid();
            DB::table('report_schedules')->insert($values + ['id' => $id, 'tenant_id' => $tenant->id, 'user_id' => $user->id, 'created_at' => now()]);
        }

        self::audit($user, $saved, $data, $recipients, $outsiders, $request);

        return self::present(self::rows($user)->where('p.id', $id)->first());
    }

    public static function delete(User $user, string $id): void
    {
        DB::table('report_schedules')->where('id', self::own($user, $id)->id)->delete();
    }

    public static function runDue(): array
    {
        $due = Rls::bypass(fn () => DB::table('report_schedules as p')->join('tenants as t', 't.id', '=', 'p.tenant_id')
            ->where('p.active', true)->where('p.next_run_at', '<=', now())->where('t.status', 'active')
            ->whereNotIn('p.tenant_id', Restorer::pausedTenants())->orderBy('p.next_run_at')->limit(500)->get(['p.id', 'p.tenant_id']));
        $done = ['sent' => 0, 'stopped' => 0, 'failed' => 0];

        TenantJobs::forEachTenant($due, function (object $row) use (&$done) {
            $result = self::runOne($row->id);

            if ($result) {
                $done[$result]++;
            }
        });

        return $done;
    }

    public static function runOne(string $id): ?string
    {
        $row = DB::table('report_schedules')->where('id', $id)->where('active', true)->first();
        $tenant = $row ? Tenant::with('settings')->find($row->tenant_id) : null;

        if (!$row || !$tenant || Carbon::parse($row->next_run_at)->isFuture()) {
            return null;
        }

        $claimed = DB::table('report_schedules')->where('id', $id)->where('active', true)->where('next_run_at', $row->next_run_at)
            ->update(['next_run_at' => self::next($tenant, $row->frequency), 'last_run_at' => now(), 'updated_at' => now()]);

        if ($claimed !== 1) {
            return null;
        }

        $user = User::where('tenant_id', $tenant->id)->find($row->user_id);
        $reason = self::blocked($tenant, $user, $row);

        if ($reason !== null) {
            self::stop($tenant, $row, $reason);

            return 'stopped';
        }

        try {
            $error = self::send($tenant, $user, $row);
        } catch (\Throwable $e) {
            report($e);
            $error = $e instanceof ValidationException ? $e->getMessage() : 'No se pudo preparar el reporte. Se intentará en el próximo envío.';
        }

        DB::table('report_schedules')->where('id', $id)->update(['last_error' => $error === null ? null : mb_substr($error, 0, 200)]);

        return $error === null ? 'sent' : 'failed';
    }

    private static function blocked(Tenant $tenant, ?User $user, object $row): ?string
    {
        return match (true) {
            !$user || $user->status !== 'active' => 'La cuenta de quien lo programó ya no está activa.',
            !$tenant->hasModule(ReportBuilder::MODULE) => 'Tu plan ya no incluye Analítica avanzada.',
            !$user->allows('reports.view') || !$user->allows('data.export') || Access::scopeOf($user) === 'own' => 'Quien lo programó ya no tiene permiso para ver o descargar reportes.',
            SavedReports::find($user, $row->saved_report_id) === null => 'El reporte ya no está compartido con quien lo programó.',
            default => null,
        };
    }

    private static function stop(Tenant $tenant, object $row, string $reason): void
    {
        DB::table('report_schedules')->where('id', $row->id)->update(['active' => false, 'last_error' => mb_substr($reason, 0, 200), 'updated_at' => now()]);
        $name = DB::table('saved_reports')->where('id', $row->saved_report_id)->value('name') ?? 'un reporte';

        foreach (Notifier::adminIds($tenant->id) as $adminId) {
            Notifier::send($tenant->id, $adminId, 'report.schedule_stopped', 'Se detuvo un reporte por correo', "«{$name}» ya no se enviará. {$reason}", '/reports', 'report_schedule', $row->id, "report-stopped:{$row->id}:{$adminId}:" . now()->format('YmdHi'));
        }
    }

    private static function send(Tenant $tenant, User $user, object $row): ?string
    {
        $saved = SavedReports::find($user, $row->saved_report_id);
        $export = ReportExports::scheduled($user, SavedReports::query($saved), $row->format, $saved->name);
        $url = $export->status === 'ready' ? DataExports::url($export) : null;

        if (!$url) {
            return $export->error ?: 'No se pudo preparar el reporte. Se intentará en el próximo envío.';
        }

        $failed = [];
        $body = '<p>Hola:</p><p>Ya está listo el reporte <strong>' . e($saved->name) . '</strong> de ' . e($tenant->name) . '.</p>'
            . '<p>' . e((string) $export->title) . '</p>'
            . '<p><a href="' . e($url) . '">Descargar el reporte</a></p>'
            . '<p>El enlace vence en ' . DataExports::DAYS . ' días. No lo reenvíes a personas de fuera: tiene datos del negocio.</p>'
            . '<p style="font-size:12px;color:#64748b">' . e(Person::name($user)) . ' programó este envío en Reportes. Si no quieres recibirlo, pídele que quite tu correo.</p>';

        foreach (json_decode((string) $row->recipients, true) ?: [] as $email) {
            if (!PlatformMail::trySend($email, 'Reporte: ' . $saved->name, $body, $tenant)) {
                $failed[] = $email;
            }
        }

        return $failed ? 'No se pudo enviar a: ' . implode(', ', $failed) . '.' : null;
    }
}
