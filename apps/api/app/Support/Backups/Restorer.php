<?php

namespace App\Support\Backups;

use App\Models\Backup;
use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Audit;
use App\Support\CustomerRecords;
use App\Support\Files;
use App\Support\Notifier;
use App\Support\PlatformMail;
use App\Support\Rls;
use App\Support\TenantDeletion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class Restorer
{
    public const INCOMPATIBLE = 'Este respaldo es de una versión anterior del sistema y no se puede restaurar. Puedes seguir descargándolo.';

    public const PRE_FAILED = 'No pudimos guardar un respaldo de cómo está tu empresa ahora, así que no se cambió nada. Inténtalo de nuevo.';

    public const FAILED = 'No se pudo restaurar el respaldo. Tu empresa quedó como estaba. Inténtalo de nuevo o escríbenos.';

    public const READ_FAILED = 'No se pudo leer el archivo del respaldo. No se cambió nada. Inténtalo de nuevo en unos minutos.';

    public const INTERRUPTED = 'La restauración se interrumpió. Tu empresa quedó como estaba. Inténtalo de nuevo.';

    public const STUCK_HOURS = 2;

    public const CASH_NOTE = 'La caja (aperturas, cierres y movimientos de efectivo) se quedó como está hoy: no vuelve atrás.';

    public const BUSY = 'Estamos restaurando un respaldo. Vuelve a intentarlo en unos minutos.';

    public const PORTAL_COLUMNS = ['password_hash', 'portal_enabled', 'must_change_password', 'password_changed_at', 'last_login_at', 'failed_logins', 'locked_until'];

    public const COUNTERS = ['invoice_series' => 'next_number', 'tenant_sequences' => 'next_value'];

    public const FROZEN_TABLES = ['complaints'];

    private const CHUNK = 500;

    private static ?array $primaryKeys = null;

    private static ?bool $flagReady = null;

    public static function restore(Backup $backup, User $actor): array
    {
        return Rls::asTenant($backup->tenant_id, fn () => self::run($backup, $actor));
    }

    public static function restoreFor(string $backupId, string $userId): ?array
    {
        [$backup, $user] = Rls::bypass(fn () => [Backup::find($backupId), User::find($userId)]);

        if (!$backup || !$user || $backup->status !== Backup::RESTORING) {
            return null;
        }

        return LongRun::restore($backup, fn () => $backup->scope === Backup::PLATFORM ? Rls::within(null, true, fn () => PlatformBackups::restore($backup, $user)) : self::restore($backup, $user));
    }

    public static function pausedTenants(): array
    {
        self::$flagReady ??= Schema::hasColumn('tenants', 'restoring_since');

        if (!self::$flagReady) {
            return [];
        }

        return DB::table('tenants')->where('restoring_since', '>', now()->subHours(self::STUCK_HOURS))->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    public static function restoring(string $tenantId): bool
    {
        self::$flagReady ??= Schema::hasColumn('tenants', 'restoring_since');

        return self::$flagReady && DB::table('tenants')->where('id', $tenantId)->where('restoring_since', '>', now()->subHours(self::STUCK_HOURS))->exists();
    }

    public static function assertOpen(?string $tenantId): void
    {
        if ($tenantId && self::restoring($tenantId)) {
            abort(response()->json(['message' => self::BUSY, 'code' => 'TENANT_RESTORING'], 503, ['Retry-After' => '120']));
        }
    }

    public static function release(string $tenantId, ?string $backupId, string $error): void
    {
        DB::table('tenants')->where('id', $tenantId)->update(['restoring_since' => null]);

        if ($backupId) {
            Backup::where('id', $backupId)->where('status', Backup::RESTORING)->update(['status' => Backup::READY, 'error' => $error, 'updated_at' => now()]);
        }
    }

    public static function allowed(Backup $backup, User $actor): bool
    {
        return $actor->isSaasAdmin() || ($actor->tenant_id !== null && $actor->tenant_id === $backup->tenant_id && $actor->allows('backups.manage'));
    }

    private static function run(Backup $backup, User $actor): array
    {
        abort_unless(self::allowed($backup, $actor), 403, 'No tienes permiso para restaurar este respaldo.');

        $result = ['restored' => false, 'kept_sales' => 0, 'kept_codes' => [], 'error' => null];
        $tenant = Tenant::find($backup->tenant_id);

        if (!$tenant || $backup->scope !== Backup::TENANT || $backup->status !== Backup::RESTORING) {
            return ['error' => self::FAILED] + $result;
        }

        try {
            $data = Snapshot::read($backup);
        } catch (\Throwable $e) {
            report($e);
            $error = $e instanceof RuntimeException && str_starts_with($e->getMessage(), 'El archivo') ? $e->getMessage() : self::READ_FAILED;
            self::release($tenant->id, $backup->id, $error);
            self::logFailure($tenant, $backup, $actor, $error);

            return ['error' => $error] + $result;
        }

        if (!Snapshot::compatible($backup, null, $data)) {
            Backup::where('id', $backup->id)->where('status', Backup::RESTORING)->update(['status' => Backup::INCOMPATIBLE, 'error' => self::INCOMPATIBLE, 'updated_at' => now()]);
            self::logFailure($tenant, $backup, $actor, self::INCOMPATIBLE);

            return ['error' => self::INCOMPATIBLE] + $result;
        }

        DB::table('tenants')->where('id', $tenant->id)->update(['restoring_since' => now()]);

        try {
            $before = TenantBackups::request($tenant, $actor, Backup::PRE_RESTORE, false, $backup->id);
            TenantBackups::execute($before->id);

            if ($before->refresh()->status !== Backup::READY) {
                throw new RuntimeException('El respaldo antes de restaurar no quedó listo.');
            }
        } catch (\Throwable $e) {
            report($e);
            self::release($tenant->id, $backup->id, self::PRE_FAILED);
            self::logFailure($tenant, $backup, $actor, self::PRE_FAILED);

            return ['error' => self::PRE_FAILED] + $result;
        }

        try {
            $users = self::existingUsers($data['tables'], $tenant->id);
            $outcome = DB::transaction(function () use ($tenant, $backup, $data, $actor, $users) {
                if (DB::transactionLevel() === 1) {
                    DB::statement('set transaction isolation level repeatable read');
                }

                return self::apply($tenant, $backup, $data, $actor, $users);
            });
        } catch (\Throwable $e) {
            report($e);
            self::release($tenant->id, $backup->id, self::FAILED);
            self::logFailure($tenant, $backup, $actor, self::FAILED);

            return ['error' => self::FAILED] + $result;
        }

        unset($data);

        $pending = [];

        try {
            Backup::where('id', $backup->id)->update([
                'status'      => Backup::READY,
                'error'       => null,
                'restored_at' => now(),
                'updated_at'  => now(),
                'result'      => json_encode(['kept_sales' => $outcome['kept_sales'], 'kept_codes' => $outcome['kept_codes'], 'cash_note' => self::CASH_NOTE], JSON_UNESCAPED_UNICODE),
            ]);
        } catch (\Throwable $e) {
            report($e);
            $pending[] = 'Marcar el respaldo como restaurado';
        }

        $steps = [
            'Reponer los adjuntos de las fichas' => fn () => self::restoreFiles($backup, $tenant->id),
            'Cerrar las sesiones abiertas'       => fn () => TenantDeletion::closeSessions($tenant->id, $actor->id),
        ];

        foreach ($steps as $label => $step) {
            try {
                $step();
            } catch (\Throwable $e) {
                report($e);
                $pending[] = $label;
            }
        }

        try {
            DB::table('tenants')->where('id', $tenant->id)->update(['restoring_since' => null]);
        } catch (\Throwable $e) {
            report($e);
            $pending[] = 'Quitar la solo lectura';
        }

        try {
            self::mail($tenant, $backup, $actor, $outcome['kept_codes']);
        } catch (\Throwable $e) {
            report($e);
            $pending[] = 'Avisar por correo al administrador';
        }

        try {
            Audit::log(request(), 'backup.restored', [
                'actor'       => $actor,
                'tenant'      => $tenant->id,
                'entity_type' => 'backup',
                'entity_id'   => $backup->id,
                'after'       => [
                    'fecha'               => $backup->created_at->toIso8601String(),
                    'ventas_conservadas'  => $outcome['kept_sales'],
                    'codigos_conservados' => $outcome['kept_codes'],
                    'filas_restauradas'   => $outcome['written'],
                    'filas_quitadas'      => $outcome['removed'],
                    'caja'                => self::CASH_NOTE,
                    'quedo_pendiente'     => $pending,
                ],
            ]);
        } catch (\Throwable $e) {
            report($e);
        }

        return ['restored' => true, 'kept_sales' => $outcome['kept_sales'], 'kept_codes' => $outcome['kept_codes'], 'error' => null, 'pending' => $pending];
    }

    private static function apply(Tenant $tenant, Backup $backup, array $data, User $actor, array $users): array
    {
        self::$primaryKeys = null;
        DB::table('tenants')->where('id', $tenant->id)->lockForUpdate()->value('id');

        $order = TenantTables::ordered();
        $tables = $order['tables'];
        $children = TenantTables::children();
        $meta = self::meta($tables);
        $keys = self::primaryKeys();
        $edges = KeepSet::edges();
        $snapshot = $data['tables'];

        $deferred = [];
        foreach ($order['deferred'] as $item) {
            $deferred[$item['table']][$item['column']] = true;
        }

        $index = [];
        foreach ($tables as $table) {
            foreach ($snapshot[$table] ?? [] as $position => $row) {
                $index[$table][self::keyOf($row, $keys[$table])] = $position;
            }
        }

        $frozen = array_map(fn (array $list) => array_fill_keys($list, true), KeepSet::since($tenant, Carbon::parse($backup->created_at)));

        foreach (self::FROZEN_TABLES as $table) {
            if (isset($meta[$table])) {
                foreach (self::currentKeys($table, $keys[$table], $children, $tenant->id) as $key) {
                    $frozen[$table][$key] = true;
                }
            }
        }

        $needed = KeepSet::needed($frozen, $index, $edges, $keys);

        foreach (array_keys(self::COUNTERS) as $table) {
            if (isset($meta[$table])) {
                foreach (self::currentKeys($table, $keys[$table], $children, $tenant->id) as $key) {
                    $needed[$table][$key] = true;
                }
            }
        }

        $codes = KeepSet::changed($frozen, $snapshot, $index, $keys);

        $userColumns = [];
        foreach (self::userColumns() as $item) {
            $userColumns[$item['table']][$item['column']] = $item['required'];
        }

        $stand = self::standIn($tenant, $actor);
        $written = 0;
        $skipped = [];

        foreach ($tables as $table) {
            $rows = [];

            foreach ($snapshot[$table] ?? [] as $row) {
                $key = self::keyOf($row, $keys[$table]);

                if (isset($frozen[$table][$key]) || KeepSet::owned($table, $row, $frozen, $edges)) {
                    $skipped[$table][$key] = true;
                    continue;
                }

                $rows[] = self::prepare($table, $row, $meta[$table], $tenant->id, $deferred[$table] ?? [], $userColumns[$table] ?? [], $users, $stand);
            }

            if (!$rows) {
                continue;
            }

            $protected = self::protectedKeys($table, $index, $frozen, $needed, $skipped);
            $columns = array_keys($rows[0]);

            foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                $json = self::json($chunk, $meta[$table]);
                self::clearCollisions($table, $json, $protected, $keys[$table], $children, $tenant->id);
                self::upsert($table, $columns, $json, $keys[$table], $children, $tenant->id, count($chunk));
                $written += count($chunk);
            }
        }

        $removed = 0;

        foreach (array_reverse($tables) as $table) {
            if (isset(self::COUNTERS[$table]) || in_array($table, self::FROZEN_TABLES, true)) {
                continue;
            }

            $protected = self::protectedKeys($table, $index, $frozen, $needed, $skipped);
            [$filter, $bindings] = self::filter($table, $children, $tenant->id);

            $removed += DB::delete(
                'delete from ' . self::quote($table) . ' where ' . $filter . ' and not (' . self::keySql($table, $keys[$table]) . ' = any(?::text[]))',
                [...$bindings, self::pgArray(array_keys($protected))]
            );
        }

        foreach ($deferred as $table => $columns) {
            foreach (array_keys($columns) as $column) {
                if (!isset($meta[$table]['columns'][$column])) {
                    continue;
                }

                $rows = [];

                foreach ($snapshot[$table] ?? [] as $row) {
                    $key = self::keyOf($row, $keys[$table]);

                    if (($row[$column] ?? null) === null || isset($skipped[$table][$key])) {
                        continue;
                    }

                    $rows[] = array_intersect_key($row, array_flip([...$keys[$table], $column]));
                }

                foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                    $match = implode(' and ', array_map(fn ($pk) => self::quote($table) . '.' . self::quote($pk) . ' = r.' . self::quote($pk), $keys[$table]));
                    [$filter, $extra] = self::filter($table, $children, $tenant->id);
                    DB::update(
                        'update ' . self::quote($table) . ' set ' . self::quote($column) . ' = r.' . self::quote($column)
                        . ' from jsonb_populate_recordset(null::' . self::quote($table) . ', ?::jsonb) as r where ' . $match . ' and ' . $filter,
                        [self::json($chunk, $meta[$table]), ...$extra]
                    );
                }
            }
        }

        self::restoreTenantConfig($tenant->id, (array) ($data['tenant'] ?? []));
        self::reapplyErasures($tenant->id, $meta);

        return ['kept_sales' => count($codes), 'kept_codes' => $codes, 'written' => $written, 'removed' => $removed];
    }

    private static function standIn(Tenant $tenant, User $actor): string
    {
        if ($actor->tenant_id === $tenant->id) {
            return $actor->id;
        }

        $owner = Rls::bypass(fn () => User::where('tenant_id', $tenant->id)->orderByDesc('is_owner')->orderBy('created_at')->value('id'));

        return $owner ? (string) $owner : $actor->id;
    }

    private static function prepare(string $table, array $row, array $meta, string $tenantId, array $deferred, array $userColumns, array $users, string $actorId): array
    {
        $clean = [];

        foreach ($row as $column => $value) {
            $info = $meta['columns'][$column] ?? null;

            if (!$info || $info['generated']) {
                continue;
            }

            if ($column === 'tenant_id') {
                $value = $tenantId;
            } elseif (isset($deferred[$column])) {
                $value = null;
            } elseif (array_key_exists($column, $userColumns) && $value !== null && !isset($users[(string) $value])) {
                $value = $userColumns[$column] ? $actorId : null;
            }

            if (is_bool($value) && $info['type'] !== 'boolean') {
                $value = $value ? 'true' : 'false';
            }

            $clean[$column] = $value;
        }

        return $clean;
    }

    private static function upsert(string $table, array $columns, string $json, array $pk, array $children, string $tenantId, int $expected): void
    {
        $list = implode(', ', array_map(fn ($c) => self::quote($c), $columns));
        $sets = [];

        foreach ($columns as $column) {
            if ($column === 'tenant_id' || in_array($column, $pk, true) || ($table === 'customers' && in_array($column, self::PORTAL_COLUMNS, true))) {
                continue;
            }

            $sets[] = (self::COUNTERS[$table] ?? null) === $column
                ? self::quote($column) . ' = greatest(excluded.' . self::quote($column) . ', ' . self::quote($table) . '.' . self::quote($column) . ')'
                : self::quote($column) . ' = excluded.' . self::quote($column);
        }

        if (!$sets) {
            $sets[] = self::quote($pk[0]) . ' = ' . self::quote($table) . '.' . self::quote($pk[0]);
        }

        [$filter, $extra] = self::filter($table, $children, $tenantId);
        $sql = 'insert into ' . self::quote($table) . ' (' . $list . ') select ' . $list
            . ' from jsonb_populate_recordset(null::' . self::quote($table) . ', ?::jsonb) as r'
            . ' on conflict (' . implode(', ', array_map(fn ($c) => self::quote($c), $pk)) . ') '
            . 'do update set ' . implode(', ', $sets) . ' where ' . $filter;

        $affected = DB::affectingStatement($sql, [$json, ...$extra]);

        if ($affected === $expected && isset($children[$table])) {
            $affected = (int) DB::selectOne(
                'select count(*) as total from ' . self::quote($table) . ' where ' . self::keySql($table, $pk) . ' in (select ' . self::keySql('r', $pk) . ' from jsonb_populate_recordset(null::' . self::quote($table) . ', ?::jsonb) as r) and ' . $filter,
                [$json, ...$extra]
            )->total;
        }

        if ($affected !== $expected) {
            throw new RuntimeException("El respaldo trae filas de {$table} que no son de esta empresa: se cancela la restauración.");
        }
    }

    private static function clearCollisions(string $table, string $json, array $protected, array $pk, array $children, string $tenantId): void
    {
        $uniques = self::uniques()[$table] ?? [];

        if (!$uniques) {
            return;
        }

        [$filter, $bindings] = self::filter($table, $children, $tenantId);
        $keep = self::pgArray(array_keys($protected));

        foreach ($uniques as $unique) {
            $exprs = implode(', ', $unique['exprs']);
            $where = $unique['predicate'] ? ' where ' . $unique['predicate'] : '';
            $own = $unique['predicate'] ? ' and (' . $unique['predicate'] . ')' : '';

            DB::delete(
                'delete from ' . self::quote($table) . ' where ' . $filter . ' and not (' . self::keySql($table, $pk) . ' = any(?::text[]))' . $own
                . ' and (' . $exprs . ') in (select ' . $exprs . ' from jsonb_populate_recordset(null::' . self::quote($table) . ', ?::jsonb) as r' . $where . ')',
                [...$bindings, $keep, $json]
            );
        }
    }

    private static function protectedKeys(string $table, array $index, array $frozen, array $needed, array $skipped): array
    {
        $keys = array_diff_key($index[$table] ?? [], $skipped[$table] ?? []);

        return $keys + ($frozen[$table] ?? []) + ($needed[$table] ?? []);
    }

    private static function restoreTenantConfig(string $tenantId, array $saved): void
    {
        $values = [];

        foreach (TenantTables::TENANT_CONFIG as $column) {
            if (array_key_exists($column, $saved) && Schema::hasColumn('tenants', $column)) {
                $values[$column] = $saved[$column];
            }
        }

        if ($values) {
            DB::table('tenants')->where('id', $tenantId)->update($values);
        }
    }

    private static function reapplyErasures(string $tenantId, array $meta): void
    {
        $rows = DB::table('data_erasures')->where('tenant_id', $tenantId)->orderBy('created_at')->get(['table_name', 'row_id']);

        foreach ($rows as $row) {
            if ($row->table_name === 'customers') {
                $customer = Customer::withTrashed()->where('tenant_id', $tenantId)->find($row->row_id);

                if ($customer && !$customer->anonymized_at) {
                    CustomerRecords::anonymize($customer, false);
                }

                continue;
            }

            if (isset($meta[$row->table_name]['columns']['id'], $meta[$row->table_name]['columns']['tenant_id'])) {
                DB::table($row->table_name)->where('tenant_id', $tenantId)->where('id', $row->row_id)->delete();
            }
        }
    }

    private static function restoreFiles(Backup $backup, string $tenantId): void
    {
        $disk = Files::disk();
        $target = "care-records/{$tenantId}";
        $saved = $backup->files_path ? $disk->allFiles($backup->files_path) : [];
        $wanted = [];

        foreach ($saved as $file) {
            $relative = substr($file, strlen($backup->files_path) + 1);
            $wanted["{$target}/{$relative}"] = true;
            $disk->put("{$target}/{$relative}", (string) $disk->get($file));
        }

        $referenced = array_flip(DB::table('care_record_files')->where('tenant_id', $tenantId)->whereNotNull('path')->pluck('path')->all());

        foreach ($disk->allFiles($target) as $file) {
            if (!isset($wanted[$file]) && !isset($referenced[$file])) {
                $disk->delete($file);
            }
        }
    }

    private static function mail(Tenant $tenant, Backup $backup, User $actor, array $codes): void
    {
        $date = Carbon::parse($backup->created_at)->setTimezone($tenant->zone())->format('d/m/Y \a \l\a\s H:i');
        $count = count($codes);
        $text = "Restauramos el respaldo del {$date} de {$tenant->name}. Antes guardamos un respaldo de cómo estaba la empresa, por si necesitas volver.";
        $kept = $count === 0
            ? 'No hubo ventas con comprobante enviado a SUNAT ni pagos reales después del respaldo.'
            : ($count === 1 ? 'Se conservó 1 venta con comprobante o pago real: ' : "Se conservaron {$count} ventas con comprobante o pago real: ") . implode(', ', $codes) . '.';
        $body = '<p>' . e($text) . '</p><p>' . e($kept) . '</p><p>' . e(self::CASH_NOTE) . '</p><p>Por seguridad cerramos las sesiones abiertas de tu equipo y de tus clientes.</p>';

        $emails = User::where('tenant_id', $tenant->id)->where('status', 'active')
            ->where(fn ($q) => $q->where('is_owner', true)->orWhereIn('id', Notifier::adminIds($tenant->id)))
            ->pluck('email')->push($actor->email)->filter()->unique();

        foreach ($emails as $email) {
            PlatformMail::trySend((string) $email, 'Restauramos un respaldo de tu empresa', $body, $tenant);
        }
    }

    private static function logFailure(Tenant $tenant, Backup $backup, User $actor, string $error): void
    {
        try {
            Audit::log(request(), 'backup.restore_failed', [
                'actor'       => $actor,
                'tenant'      => $tenant->id,
                'entity_type' => 'backup',
                'entity_id'   => $backup->id,
                'after'       => ['fecha' => $backup->created_at->toIso8601String(), 'motivo' => $error],
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private static function existingUsers(array $tables, string $tenantId): array
    {
        $wanted = [];

        foreach (self::userColumns() as $item) {
            foreach ($tables[$item['table']] ?? [] as $row) {
                if (isset($row[$item['column']])) {
                    $wanted[(string) $row[$item['column']]] = true;
                }
            }
        }

        $found = [];

        foreach (array_chunk(array_keys($wanted), 1000) as $chunk) {
            foreach (Rls::bypass(fn () => DB::select('select id::text as id from users where id::text = any(?::text[]) and (tenant_id = ? or tenant_id is null)', [self::pgArray($chunk), $tenantId])) as $row) {
                $found[$row->id] = true;
            }
        }

        return $found;
    }

    private static function userColumns(): array
    {
        $tables = array_flip(TenantTables::ordered()['tables']);
        $columns = [];

        foreach (DB::select(<<<'SQL'
            select c.conrelid::regclass::text as child, a.attname as col, a.attnotnull as required
            from pg_constraint c
            join pg_attribute a on a.attrelid = c.conrelid and a.attnum = any(c.conkey)
            where c.contype = 'f' and c.connamespace = 'public'::regnamespace and c.confrelid = 'users'::regclass and cardinality(c.conkey) = 1
            order by 1, 2
        SQL) as $row) {
            if (isset($tables[$row->child])) {
                $columns[] = ['table' => $row->child, 'column' => $row->col, 'required' => (bool) $row->required];
            }
        }

        return $columns;
    }

    private static function currentKeys(string $table, array $pk, array $children, string $tenantId): array
    {
        [$filter, $bindings] = self::filter($table, $children, $tenantId);

        return array_map(fn ($row) => (string) $row->k, DB::select('select ' . self::keySql($table, $pk) . ' as k from ' . self::quote($table) . ' where ' . $filter, $bindings));
    }

    public static function meta(array $tables): array
    {
        $meta = [];

        foreach (DB::select(<<<'SQL'
            select table_name, column_name, data_type, is_generated
            from information_schema.columns
            where table_schema = 'public' and table_name = any(?::text[])
        SQL, [self::pgArray($tables)]) as $row) {
            $meta[$row->table_name]['columns'][$row->column_name] = ['type' => $row->data_type, 'generated' => $row->is_generated !== 'NEVER'];
        }

        return $meta;
    }

    public static function primaryKeys(): array
    {
        if (self::$primaryKeys !== null) {
            return self::$primaryKeys;
        }

        $keys = [];

        foreach (DB::select(<<<'SQL'
            select c.conrelid::regclass::text as t, a.attname as col
            from pg_constraint c
            join pg_attribute a on a.attrelid = c.conrelid and a.attnum = any(c.conkey)
            where c.contype = 'p' and c.connamespace = 'public'::regnamespace
            order by 1, array_position(c.conkey, a.attnum)
        SQL) as $row) {
            $keys[$row->t][] = $row->col;
        }

        return self::$primaryKeys = $keys;
    }

    private static function uniques(): array
    {
        $found = [];

        foreach (DB::select(<<<'SQL'
            select i.indrelid::regclass::text as t, i.indexrelid::text as idx, k, pg_get_indexdef(i.indexrelid, k, true) as expr,
                   pg_get_expr(i.indpred, i.indrelid) as predicate
            from pg_index i
            join pg_class c on c.oid = i.indrelid
            cross join lateral generate_series(1, i.indnkeyatts) as k
            where i.indisunique and not i.indisprimary and c.relnamespace = 'public'::regnamespace
            order by 1, 2, 3
        SQL) as $row) {
            $found[$row->t][$row->idx]['exprs'][] = $row->expr;
            $found[$row->t][$row->idx]['predicate'] = $row->predicate;
        }

        return array_map('array_values', $found);
    }

    public static function filter(string $table, array $children, string $tenantId): array
    {
        if (!isset($children[$table])) {
            return [self::quote($table) . '.tenant_id = ?', [$tenantId]];
        }

        $link = $children[$table];
        [$inner, $bindings] = self::filter($link['parent'], $children, $tenantId);

        return [
            self::quote($table) . '.' . self::quote($link['column']) . ' in (select ' . self::quote($link['parent']) . '.id from ' . self::quote($link['parent']) . ' where ' . $inner . ')',
            $bindings,
        ];
    }

    public static function json(array $rows, array $meta): string
    {
        $items = [];

        foreach ($rows as $row) {
            $pairs = [];

            foreach ($row as $column => $value) {
                $type = $meta['columns'][$column]['type'] ?? null;
                $pairs[] = json_encode((string) $column, JSON_UNESCAPED_UNICODE) . ':' . self::jsonValue($value, $type);
            }

            $items[] = '{' . implode(',', $pairs) . '}';
        }

        return '[' . implode(',', $items) . ']';
    }

    private static function jsonValue(mixed $value, ?string $type): string
    {
        if (($type === 'jsonb' || $type === 'json') && is_string($value)) {
            json_decode($value);

            if (json_last_error() === JSON_ERROR_NONE) {
                return $value;
            }
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    public static function quote(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    public static function keySql(string $table, array $pk): string
    {
        $parts = array_map(fn ($c) => self::quote($table) . '.' . self::quote($c) . '::text', $pk);

        return count($parts) === 1 ? $parts[0] : 'concat_ws(chr(31), ' . implode(', ', $parts) . ')';
    }

    public static function keyOf(array $row, array $pk): string
    {
        $parts = [];

        foreach ($pk as $column) {
            $value = $row[$column] ?? '';
            $parts[] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }

        return implode("\x1f", $parts);
    }

    public static function pgArray(array $values): string
    {
        return '{' . implode(',', array_map(fn ($v) => '"' . addcslashes((string) $v, '"\\') . '"', $values)) . '}';
    }
}
