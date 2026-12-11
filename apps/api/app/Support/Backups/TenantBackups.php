<?php

namespace App\Support\Backups;

use App\Jobs\RunBackup;
use App\Models\Backup;
use App\Models\Tenant;
use App\Models\User;
use App\Platform\AllTenants;
use App\Support\Files;
use App\Support\Person;
use App\Support\Queues;
use App\Support\Rls;
use App\Support\Subscriptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

class TenantBackups
{
    public const KEEP_AUTO = 7;

    public const KEEP_MANUAL = 5;

    public const KEEP_PRE_RESTORE_DAYS = 30;

    public const KEEP_FAILED_DAYS = 7;

    public const LINK_MINUTES = 30;

    public const STUCK_MINUTES = 60;

    public const INTERRUPTED = 'El respaldo se interrumpió. Vuelve a intentarlo.';

    public const BUSY = 'Ya hay un respaldo en curso';

    public const SUSPENDED = 'Tu empresa está suspendida: puedes ver y descargar tus respaldos, pero no hacer uno nuevo ni restaurar.';

    public const ADMIN_SUSPENDED = 'Esta empresa está suspendida: se pueden ver y descargar sus respaldos, pero no hacer uno nuevo ni restaurar.';

    public const BUSY_STATUSES = [Backup::QUEUED, Backup::RUNNING, Backup::RESTORING];

    public static function request(Tenant $tenant, ?User $user, string $kind, bool $enqueue = true, ?string $restoring = null): Backup
    {
        self::assertOpen($tenant, $kind);

        return Rls::asTenant($tenant->id, function () use ($tenant, $user, $kind, $enqueue, $restoring) {
            $backup = DB::transaction(function () use ($tenant, $user, $kind, $restoring) {
                DB::table('tenants')->where('id', $tenant->id)->lockForUpdate()->value('id');

                self::sweepRows($tenant->id);

                $exempt = $kind === Backup::PRE_RESTORE ? $restoring : null;
                abort_if(
                    Backup::where('scope', Backup::TENANT)->whereIn('status', self::BUSY_STATUSES)
                        ->when($exempt, fn ($q) => $q->where(fn ($q) => $q->where('id', '<>', $exempt)->orWhere('status', '<>', Backup::RESTORING)))
                        ->exists(),
                    409,
                    self::BUSY
                );

                return Backup::create([
                    'scope'     => Backup::TENANT,
                    'tenant_id' => $tenant->id,
                    'kind'      => $kind,
                    'status'    => Backup::QUEUED,
                    'created_by' => $user?->id,
                ]);
            });

            $id = $backup->id;
            if ($enqueue) {
                Queues::run(new RunBackup($id, $tenant->id), fn () => self::execute($id), $tenant->id);
            }

            return $backup->refresh();
        });
    }

    public static function sweep(Tenant $tenant): int
    {
        return Rls::asTenant($tenant->id, fn () => self::sweepRows($tenant->id));
    }

    private static function sweepRows(string $tenantId): int
    {
        $limit = now()->subMinutes(self::STUCK_MINUTES);
        $restoreLimit = now()->subHours(Restorer::STUCK_HOURS);

        $swept = Backup::where('scope', Backup::TENANT)->whereIn('status', [Backup::QUEUED, Backup::RUNNING])
            ->whereRaw('coalesce(started_at, created_at) < ?', [$limit])
            ->update(['status' => Backup::FAILED, 'error' => self::INTERRUPTED, 'finished_at' => now()]);

        $swept += Backup::where('scope', Backup::TENANT)->where('status', Backup::RESTORING)->where('updated_at', '<', $restoreLimit)
            ->update(['status' => Backup::READY, 'error' => Restorer::INTERRUPTED, 'updated_at' => now()]);

        $swept += DB::table('tenants')->where('id', $tenantId)->where('restoring_since', '<', $restoreLimit)->update(['restoring_since' => null]);

        return $swept;
    }

    public static function assertOpen(Tenant $tenant, string $kind): void
    {
        if ($kind === Backup::MANUAL && ($tenant->status !== 'active' || Subscriptions::lockedFor($tenant))) {
            abort(423, $tenant->status !== 'active' ? self::SUSPENDED : Subscriptions::lockMessage($tenant));
        }
    }

    public static function locked(Tenant $tenant): bool
    {
        return $tenant->status !== 'active' || Subscriptions::lockedFor($tenant);
    }

    public static function execute(string $backupId): void
    {
        $taken = Backup::where('id', $backupId)->where('status', Backup::QUEUED)->update(['status' => Backup::RUNNING, 'started_at' => now()]);
        $backup = $taken === 1 ? Backup::find($backupId) : null;

        if (!$backup) {
            return;
        }

        LongRun::backup($backupId, fn () => Snapshot::capture($backup));

        $tenant = Tenant::find($backup->tenant_id);

        if ($tenant) {
            try {
                self::prune($tenant);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    public static function prune(Tenant $tenant): int
    {
        return Rls::asTenant($tenant->id, function () use ($tenant) {
            $count = self::pruneScope(Backup::TENANT);

            try {
                Attachments::sweep($tenant->id);
            } catch (\Throwable $e) {
                report($e);
            }

            return $count;
        });
    }

    public static function pruneScope(string $scope): int
    {
        $idle = [Backup::READY, Backup::INCOMPATIBLE];
        $doomed = collect();

        foreach ([Backup::AUTO => self::KEEP_AUTO, Backup::MANUAL => self::KEEP_MANUAL] as $kind => $limit) {
            $doomed = $doomed->merge(
                Backup::where('scope', $scope)->where('kind', $kind)->whereIn('status', $idle)
                    ->orderByDesc('created_at')->orderByDesc('id')->skip($limit)->take(100000)->get()
            );
        }

        $doomed = $doomed->merge(
            Backup::where('scope', $scope)->where('kind', Backup::PRE_RESTORE)->whereIn('status', $idle)
                ->where('created_at', '<', now()->subDays(self::KEEP_PRE_RESTORE_DAYS))->get()
        )->merge(
            Backup::where('scope', $scope)->where('status', Backup::FAILED)
                ->where('created_at', '<', now()->subDays(self::KEEP_FAILED_DAYS))->get()
        )->unique('id');

        $stays = Backup::where('scope', $scope)->where('status', Backup::READY)->whereNotIn('id', $doomed->pluck('id'))->exists();

        if (!$stays) {
            $last = $doomed->where('status', Backup::READY)->sortByDesc('created_at')->first();
            $doomed = $last ? $doomed->reject(fn (Backup $b) => $b->id === $last->id) : $doomed;
        }

        foreach ($doomed as $backup) {
            self::erase($backup);
        }

        return $doomed->count();
    }

    public static function erase(Backup $backup): void
    {
        try {
            Attachments::release($backup);
        } catch (\Throwable $e) {
            report($e);
        }

        try {
            Files::disk()->deleteDirectory(Snapshot::directory($backup));
        } catch (\Throwable $e) {
            report($e);
        }

        $backup->delete();
    }

    public static function purgeAll(string $tenantId): int
    {
        $backups = AllTenants::query(Backup::class, fn ($q) => $q->where('scope', Backup::TENANT)->where('tenant_id', $tenantId)->get());

        foreach ($backups as $backup) {
            Rls::bypass(fn () => self::erase($backup));
        }

        try {
            Files::disk()->deleteDirectory("backups/{$tenantId}");
        } catch (\Throwable $e) {
            report($e);
        }

        OffsiteCopy::forget($tenantId);

        return $backups->count();
    }

    public static function context(Tenant $tenant, ?User $user = null, bool $admin = false): array
    {
        return [
            'locked' => self::locked($tenant),
            'busy'   => Backup::where('scope', Backup::TENANT)->where('tenant_id', $tenant->id)->whereIn('status', self::BUSY_STATUSES)->pluck('id')->all(),
            'user'   => $user,
            'admin'  => $admin,
        ];
    }

    public static function present(Backup $backup, ?array $context = null): array
    {
        $context ??= self::context(Tenant::findOrFail($backup->tenant_id));
        $others = array_diff($context['busy'] ?? [], [$backup->id]);
        $locked = (bool) ($context['locked'] ?? false);
        $idle = !in_array($backup->status, self::BUSY_STATUSES, true);
        $user = $context['user'] ?? null;

        $reason = match (true) {
            in_array($backup->status, [Backup::QUEUED, Backup::RUNNING], true) => 'Todavía se está preparando.',
            $backup->status === Backup::RESTORING                              => 'Se está restaurando ahora.',
            $backup->status === Backup::FAILED                                 => 'No se puede restaurar: el respaldo no se pudo guardar.',
            $backup->status === Backup::INCOMPATIBLE                           => 'No se puede restaurar (versión anterior)',
            $locked                                                            => ($context['admin'] ?? false) ? 'Esta empresa está en solo lectura: no se puede restaurar.' : 'Tu empresa está en solo lectura: no se puede restaurar.',
            $others !== []                                                     => 'Hay otro respaldo en curso. Espera a que termine.',
            default                                                            => null,
        };

        $downloadable = in_array($backup->status, [Backup::READY, Backup::INCOMPATIBLE], true) && $backup->excel_path && $user;

        return [
            'id'           => $backup->id,
            'kind'         => $backup->kind,
            'kind_label'   => Backup::KINDS[$backup->kind] ?? $backup->kind,
            'status'       => $backup->status,
            'status_label' => Backup::STATUSES[$backup->status] ?? $backup->status,
            'by'           => self::by($backup),
            'size'         => $backup->status === Backup::READY || $backup->status === Backup::INCOMPATIBLE ? self::size((int) $backup->size_bytes) : '—',
            'created_at'   => $backup->created_at->toIso8601String(),
            'can_restore'  => $reason === null,
            'can_delete'   => $backup->kind === Backup::MANUAL && $idle,
            'reason'       => $reason,
            'download_url' => $downloadable ? url(URL::temporarySignedRoute(($context['admin'] ?? false) ? 'admin.backups.download' : 'backups.download', now()->addMinutes(self::LINK_MINUTES), ['backup' => $backup->id, 'u' => $user->id], false)) : null,
            'error'        => in_array($backup->status, [Backup::FAILED, Backup::READY, Backup::INCOMPATIBLE], true) ? $backup->error : null,
            'result'       => $backup->result,
        ];
    }

    public static function by(Backup $backup): string
    {
        if ($backup->kind === Backup::AUTO) {
            return 'Sistema';
        }

        if (!$backup->author && $backup->created_by && Rls::bypass(fn () => DB::table('users')->where('id', $backup->created_by)->whereNull('tenant_id')->exists())) {
            return 'Equipo de la plataforma';
        }

        $name = $backup->author ? trim(Person::name($backup->author)) : '';

        return $backup->author ? ($name !== '' ? $name : (string) data_get($backup->author, 'email')) : 'usuario eliminado';
    }

    public static function disk(): array
    {
        $bytes = (int) Rls::bypass(fn () => DB::table('backups')->whereIn('status', [Backup::READY, Backup::INCOMPATIBLE])->sum('size_bytes'));
        $limit = max(0, (float) config('backups.disk_warn_gb', 20));
        $over = $limit > 0 && $bytes > $limit * 1073741824;
        $limitLabel = str_replace('.', ',', (string) round($limit, 1)) . ' GB';

        return [
            'size_bytes' => $bytes,
            'size'       => self::size($bytes),
            'limit'      => $limitLabel,
            'over'       => $over,
            'warning'    => $over ? 'Los respaldos ya ocupan ' . self::size($bytes) . " en este servidor, más que el tope de {$limitLabel}. Revisa el espacio libre del disco o borra respaldos manuales que ya no necesites." : null,
        ];
    }

    public static function size(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return str_replace('.', ',', number_format($bytes / 1073741824, 1, '.', '')) . ' GB';
        }

        if ($bytes < 1024) {
            return "{$bytes} B";
        }

        if ($bytes < 1024 * 1024) {
            return str_replace('.', ',', number_format($bytes / 1024, 1, '.', '')) . ' KB';
        }

        return str_replace('.', ',', number_format($bytes / 1048576, 1, '.', '')) . ' MB';
    }
}
