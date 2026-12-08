<?php

namespace App\Support\Backups;

use App\Models\Backup;
use App\Platform\AllTenants;
use App\Support\Rls;
use Illuminate\Support\Facades\DB;

class LongRun
{
    private static ?string $reserve = null;

    public static function backup(string $backupId, callable $work): mixed
    {
        return self::guard($work, fn () => self::rescueBackup($backupId));
    }

    public static function restore(Backup $backup, callable $work): mixed
    {
        $id = $backup->id;
        $tenantId = $backup->scope === Backup::PLATFORM ? null : $backup->tenant_id;

        return self::guard($work, fn () => self::rescueRestore($id, $tenantId));
    }

    public static function guard(callable $work, callable $rescue): mixed
    {
        self::prepare();

        $state = new \stdClass();
        $state->done = false;
        $state->level = DB::transactionLevel();

        register_shutdown_function(fn () => self::shutdown($state, $rescue));

        try {
            return $work();
        } catch (\Throwable $e) {
            self::attempt($rescue);

            throw $e;
        } finally {
            $state->done = true;
        }
    }

    public static function prepare(): void
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        ignore_user_abort(true);

        $wanted = (string) config('backups.memory_limit', '1G');
        $current = (string) ini_get('memory_limit');

        if (self::bytes($current) !== -1 && (self::bytes($wanted) === -1 || self::bytes($wanted) > self::bytes($current))) {
            @ini_set('memory_limit', $wanted);
        }

        self::$reserve ??= str_repeat("\0", 1048576);
    }

    public static function shutdown(object $state, callable $rescue): void
    {
        if ($state->done) {
            return;
        }

        $state->done = true;
        self::$reserve = null;
        @ini_set('memory_limit', '-1');

        try {
            $connection = DB::connection();

            if ($connection->transactionLevel() > $state->level) {
                $connection->rollBack($state->level);
            }
        } catch (\Throwable) {
            try {
                DB::reconnect();
            } catch (\Throwable) {
            }
        }

        self::attempt($rescue);
    }

    public static function rescueBackup(string $backupId): void
    {
        AllTenants::query(Backup::class, fn ($q) => $q->where('id', $backupId)->whereIn('status', [Backup::QUEUED, Backup::RUNNING])
            ->update(['status' => Backup::FAILED, 'error' => TenantBackups::INTERRUPTED, 'finished_at' => now()]));
    }

    public static function rescueRestore(string $backupId, ?string $tenantId): void
    {
        Rls::bypass(function () use ($backupId, $tenantId) {
            $tenantId === null
                ? PlatformBackups::release($backupId, PlatformBackups::INTERRUPTED)
                : Restorer::release($tenantId, $backupId, Restorer::INTERRUPTED);
        });
    }

    public static function bytes(string $value): int
    {
        $value = trim($value);

        if ($value === '' || $value === '-1') {
            return -1;
        }

        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g'     => $number * 1073741824,
            'm'     => $number * 1048576,
            'k'     => $number * 1024,
            default => $number,
        };
    }

    private static function attempt(callable $rescue): void
    {
        try {
            $rescue();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
