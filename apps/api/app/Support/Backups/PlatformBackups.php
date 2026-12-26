<?php

namespace App\Support\Backups;

use App\Jobs\RunBackup;
use App\Models\Backup;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Support\Audit;
use App\Support\DataExports;
use App\Support\Files;
use App\Support\PlanBilling;
use App\Support\Queues;
use App\Support\Rls;
use App\Support\Subscriptions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class PlatformBackups
{
    public const FORMAT = 1;

    public const CONFIRM = 'PLATAFORMA';

    public const TABLES = [
        'saas_modules'            => 'config',
        'status_modules'          => 'catalog',
        'saas_plans'              => 'config',
        'saas_addons'             => 'config',
        'saas_coupons'            => 'config',
        'platform_settings'       => 'config',
        'platform_message_rates'  => 'ledger',
        'saas_invoice_series'     => 'counter',
        'platform_integrations'   => 'integration',
        'tenants'                 => 'tenants',
        'subscriptions'           => 'state',
        'tenant_addons'           => 'state',
        'saas_coupon_redemptions' => 'state',
        'saas_referrals'          => 'state',
        'saas_cancellations'      => 'state',
        'subscription_invoices'   => 'ledger',
        'plan_payments'           => 'ledger',
        'payment_events'          => 'ledger',
        'saas_events'             => 'ledger',
        'saas_dunning_attempts'   => 'ledger',
    ];

    public const TENANT_COLUMNS = ['id', 'name', 'slug', 'status', 'suspension_reason', 'created_at'];

    public const TENANT_RESTORED = ['status', 'suspension_reason'];

    public const NOT_RESTORED = [
        'platform_integrations' => ['credentials'],
        'subscriptions'         => [
            'requires_card', 'card_status', 'card_brand', 'card_last4', 'card_authorized_at', 'last_charge_failed_at',
            'card_exp_month', 'card_exp_year', 'card_expiry_notice', 'external_provider', 'external_subscription_id',
        ],
    ];

    public const NEVER_DOWN = ['saas_coupons' => ['used'], 'saas_invoice_series' => ['next_number']];

    public const TENANT_LINKS = ['tenant_id', 'referrer_tenant_id', 'referred_tenant_id'];

    public const PAID_STATUSES = ['paid', 'review'];

    public const PAYMENT_STATUSES = [
        'pending' => 'Pendiente', 'review' => 'En revisión', 'paid' => 'Pagado', 'failed' => 'Falló',
        'rejected' => 'Rechazado', 'cancelled' => 'Cancelado', 'expired' => 'Vencido',
    ];

    public const FAILED = 'No se pudo restaurar el respaldo. Los datos de la plataforma quedaron como estaban. Inténtalo de nuevo o escríbenos.';

    public const PRE_FAILED = 'No pudimos guardar un respaldo de cómo está la plataforma ahora, así que no se cambió nada. Inténtalo de nuevo.';

    public const READ_FAILED = 'No se pudo leer el archivo del respaldo. No se cambió nada. Inténtalo de nuevo en unos minutos.';

    public const INTERRUPTED = 'La restauración se interrumpió. Los datos de la plataforma quedaron como estaban. Inténtalo de nuevo.';

    private const CHUNK = 500;

    public static function directory(Backup $backup): string
    {
        return Snapshot::directory($backup);
    }

    public static function request(?User $user, string $kind, bool $enqueue = true, ?string $restoring = null): Backup
    {
        $backup = Rls::within(null, true, function () use ($user, $kind, $restoring) {
            return DB::transaction(function () use ($user, $kind, $restoring) {
                DB::select("select pg_advisory_xact_lock(hashtext('platform_backups'))");

                self::sweepRows();

                $exempt = $kind === Backup::PRE_RESTORE ? $restoring : null;
                abort_if(
                    Backup::where('scope', Backup::PLATFORM)->whereIn('status', TenantBackups::BUSY_STATUSES)
                        ->when($exempt, fn ($q) => $q->where(fn ($q) => $q->where('id', '<>', $exempt)->orWhere('status', '<>', Backup::RESTORING)))
                        ->exists(),
                    409,
                    TenantBackups::BUSY
                );

                return Backup::create([
                    'scope'      => Backup::PLATFORM,
                    'tenant_id'  => null,
                    'kind'       => $kind,
                    'status'     => Backup::QUEUED,
                    'created_by' => $user?->id,
                ]);
            });
        });

        $id = $backup->id;

        if ($enqueue) {
            Queues::run(new RunBackup($id), fn () => self::execute($id));
        }

        return Rls::within(null, true, fn () => $backup->refresh());
    }

    public static function sweep(): int
    {
        return Rls::within(null, true, fn () => self::sweepRows());
    }

    private static function sweepRows(): int
    {
        $limit = now()->subMinutes(TenantBackups::STUCK_MINUTES);
        $restoreLimit = now()->subHours(Restorer::STUCK_HOURS);

        $swept = Backup::where('scope', Backup::PLATFORM)->whereIn('status', [Backup::QUEUED, Backup::RUNNING])
            ->whereRaw('coalesce(started_at, created_at) < ?', [$limit])
            ->update(['status' => Backup::FAILED, 'error' => TenantBackups::INTERRUPTED, 'finished_at' => now()]);

        $swept += Backup::where('scope', Backup::PLATFORM)->where('status', Backup::RESTORING)->where('updated_at', '<', $restoreLimit)
            ->update(['status' => Backup::READY, 'error' => self::INTERRUPTED, 'updated_at' => now()]);

        return $swept;
    }

    public static function prune(): int
    {
        return Rls::within(null, true, fn () => self::pruneRows());
    }

    private static function pruneRows(): int
    {
        $count = TenantBackups::pruneScope(Backup::PLATFORM);

        try {
            Attachments::sweep(null);
        } catch (\Throwable $e) {
            report($e);
        }

        return $count;
    }

    public static function execute(string $backupId): void
    {
        Rls::within(null, true, function () use ($backupId) {
            $taken = Backup::where('id', $backupId)->where('scope', Backup::PLATFORM)->where('status', Backup::QUEUED)->update(['status' => Backup::RUNNING, 'started_at' => now()]);
            $backup = $taken === 1 ? Backup::find($backupId) : null;

            if (!$backup) {
                return;
            }

            LongRun::backup($backupId, fn () => self::capture($backup));

            try {
                self::pruneRows();
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    public static function release(string $backupId, string $error): void
    {
        Backup::where('id', $backupId)->where('status', Backup::RESTORING)->update(['status' => Backup::READY, 'error' => $error, 'updated_at' => now()]);
    }

    public static function context(User $user): array
    {
        return [
            'locked' => false,
            'busy'   => Backup::where('scope', Backup::PLATFORM)->whereIn('status', TenantBackups::BUSY_STATUSES)->pluck('id')->all(),
            'user'   => $user,
            'admin'  => true,
        ];
    }

    private static function capture(Backup $backup): void
    {
        $directory = self::directory($backup);

        try {
            $migrations = DB::table('migrations')->orderBy('id')->pluck('migration')->all();
            $tables = self::tables();
            $disk = Files::disk();

            $payload = [
                'format'     => self::FORMAT,
                'scope'      => Backup::PLATFORM,
                'created_at' => now()->toIso8601String(),
                'migrations' => $migrations,
                'tables'     => $tables,
            ];

            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
            $encrypted = Crypt::encryptString((string) gzencode($json, 6));
            unset($json, $payload);

            $path = "{$directory}/data.json.gz.enc";
            $disk->put($path, $encrypted);
            $size = strlen($encrypted);
            unset($encrypted);

            $excelPath = "{$directory}/datos.xlsx";
            $excel = DataExports::xlsx(self::sheets($tables));
            $disk->put($excelPath, $excel);
            $size += strlen($excel);

            $files = Attachments::capture($backup, $directory);
            $size += $files['written'];

            $backup->forceFill([
                'status'            => Backup::READY,
                'path'              => $path,
                'excel_path'        => $excelPath,
                'files_path'        => $files['path'],
                'size_bytes'        => $size,
                'schema_migrations' => $migrations,
                'finished_at'       => now(),
            ])->save();
        } catch (\Throwable $e) {
            report($e);

            try {
                Files::disk()->deleteDirectory($directory);
            } catch (\Throwable $inner) {
                report($inner);
            }

            $backup->forceFill([
                'status'      => Backup::FAILED,
                'error'       => Snapshot::FAILED_MESSAGE,
                'path'        => null,
                'excel_path'  => null,
                'files_path'  => null,
                'finished_at' => now(),
            ])->save();
        }
    }

    private static function tables(): array
    {
        $tables = [];

        foreach (array_keys(self::TABLES) as $table) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            $columns = $table === 'tenants'
                ? self::TENANT_COLUMNS
                : array_values(array_diff(Schema::getColumnListing($table), $table === 'platform_integrations' ? self::NOT_RESTORED['platform_integrations'] : []));

            $rows = [];

            foreach (DB::table($table)->select($columns)->cursor() as $row) {
                $rows[] = (array) $row;
            }

            $tables[$table] = $rows;
        }

        return $tables;
    }

    public static function read(Backup $backup): array
    {
        if (!$backup->path || !Files::disk()->exists($backup->path)) {
            throw new RuntimeException('El archivo de este respaldo ya no existe.');
        }

        $data = json_decode(Vault::open(Files::disk(), $backup->path), true);

        if (!is_array($data) || ($data['format'] ?? null) !== self::FORMAT || ($data['scope'] ?? null) !== Backup::PLATFORM || !is_array($data['tables'] ?? null)) {
            throw new RuntimeException('Este respaldo no es de la plataforma o no se puede leer.');
        }

        return $data;
    }

    private static function sheets(array $tables): array
    {
        $zone = 'America/Lima';
        $when = fn ($value) => $value ? Carbon::parse($value)->setTimezone($zone)->format('Y-m-d H:i') : null;
        $day = fn ($value) => $value ? Carbon::parse($value)->setTimezone($zone)->format('Y-m-d') : null;
        $num = fn ($value) => $value === null ? null : round((float) $value, 2);

        $companies = array_column($tables['tenants'] ?? [], 'name', 'id');
        $plans = array_column($tables['saas_plans'] ?? [], 'name', 'id');
        $subscriptions = array_column($tables['subscriptions'] ?? [], null, 'id');
        $statusIds = array_values(array_unique(array_filter(array_column($tables['subscription_invoices'] ?? [], 'status_id'))));
        $statuses = $statusIds ? DB::table('statuses')->whereIn('id', $statusIds)->pluck('name', 'id')->all() : [];

        $charges = [];
        $invoiceIds = [];

        foreach ($tables['subscription_invoices'] ?? [] as $invoice) {
            $invoiceIds[$invoice['id']] = true;
            $planId = $subscriptions[$invoice['subscription_id']]['plan_id'] ?? null;
            $date = $invoice['paid_at'] ?? $invoice['invoice_date'] ?? $invoice['created_at'] ?? null;
            $charges[] = [
                $date ? Carbon::parse($date)->getTimestamp() : 0,
                [
                    $companies[$invoice['tenant_id']] ?? '—',
                    $when($date),
                    $plans[$planId] ?? '—',
                    $num($invoice['amount'] ?? null),
                    $invoice['currency'] ?? null,
                    self::voucher($invoice),
                    $statuses[$invoice['status_id']] ?? '—',
                ],
            ];
        }

        foreach ($tables['plan_payments'] ?? [] as $payment) {
            if (($payment['invoice_id'] ?? null) && isset($invoiceIds[$payment['invoice_id']])) {
                continue;
            }

            $date = $payment['paid_at'] ?? $payment['created_at'] ?? null;
            $charges[] = [
                $date ? Carbon::parse($date)->getTimestamp() : 0,
                [
                    $companies[$payment['tenant_id']] ?? '—',
                    $when($date),
                    $plans[$payment['plan_id']] ?? '—',
                    $num($payment['amount'] ?? null),
                    $payment['currency'] ?? null,
                    self::reference($payment),
                    self::PAYMENT_STATUSES[$payment['status']] ?? $payment['status'],
                ],
            ];
        }

        usort($charges, fn ($a, $b) => $a[0] <=> $b[0]);

        $subscriptionRows = array_map(fn ($s) => [
            $companies[$s['tenant_id']] ?? '—',
            $plans[$s['plan_id']] ?? '—',
            $s['status'],
            $s['billing_cycle'] === 'yearly' ? 'Anual' : 'Mensual',
            $day($s['starts_at'] ?? null),
            $day($s['ends_at'] ?? null),
            $day($s['trial_ends_at'] ?? null),
            $num($s['discount_percent'] ?? null),
        ], array_values($subscriptions));

        $planRows = array_map(fn ($p) => [
            $p['name'],
            $p['slug'],
            $num($p['price_monthly'] ?? null),
            $num($p['price_yearly'] ?? null),
            $p['currency'] ?? null,
            $p['status'] === 'active' ? 'Activo' : 'Inactivo',
            !empty($p['is_public_catalog']) ? 'Sí' : 'No',
        ], $tables['saas_plans'] ?? []);

        return [
            self::sheet('Cobros por empresa', ['Empresa', 'Fecha', 'Plan', 'Monto', 'Moneda', 'Comprobante', 'Estado'], array_column($charges, 1), ['Monto']),
            self::sheet('Suscripciones', ['Empresa', 'Plan', 'Estado', 'Ciclo', 'Inicio', 'Vence', 'Prueba hasta', 'Descuento %'], $subscriptionRows),
            self::sheet('Planes', ['Plan', 'Código', 'Precio mensual', 'Precio anual', 'Moneda', 'Estado', 'En la portada'], $planRows, ['Precio mensual', 'Precio anual']),
        ];
    }

    private static function sheet(string $name, array $headers, array $rows, array $money = []): array
    {
        return [
            'sheet'   => $name,
            'columns' => array_map(fn ($header) => ['header' => $header, 'money' => in_array($header, $money, true)], $headers),
            'rows'    => array_values($rows),
        ];
    }

    private static function voucher(array|object $invoice): string
    {
        $invoice = (array) $invoice;
        $number = !empty($invoice['serie']) && !empty($invoice['number']) ? $invoice['serie'] . '-' . str_pad((string) $invoice['number'], 8, '0', STR_PAD_LEFT) : null;

        return implode(' · ', array_filter([$number, $invoice['external_invoice_id'] ?? null]));
    }

    private static function reference(array|object $payment): string
    {
        $payment = (array) $payment;

        return (string) ($payment['operation_number'] ?? $payment['external_id'] ?? $payment['method_label'] ?? $payment['provider'] ?? '');
    }

    public static function restore(Backup $backup, User $actor): array
    {
        return Rls::within(null, true, fn () => self::run($backup, $actor));
    }

    private static function run(Backup $backup, User $actor): array
    {
        abort_unless($actor->isSaasAdmin(), 403, 'Solo el superadmin puede restaurar la plataforma.');

        $result = ['restored' => false, 'kept_payments' => [], 'kept_subscriptions' => 0, 'synced' => 0, 'written' => 0, 'removed' => 0, 'error' => null, 'pending' => []];

        if ($backup->scope !== Backup::PLATFORM || $backup->status !== Backup::RESTORING) {
            return ['error' => self::FAILED] + $result;
        }

        try {
            $data = self::read($backup);
        } catch (\Throwable $e) {
            report($e);
            $error = $e instanceof RuntimeException && (str_starts_with($e->getMessage(), 'El archivo') || $e->getMessage() === Vault::OTHER_KEY) ? $e->getMessage() : self::READ_FAILED;
            self::release($backup->id, $error);
            self::logFailure($backup, $actor, $error);

            return ['error' => $error] + $result;
        }

        if (!Snapshot::compatible($backup, null, ['tables' => array_diff_key($data['tables'], ['tenants' => 1])])) {
            Backup::where('id', $backup->id)->where('status', Backup::RESTORING)->update(['status' => Backup::INCOMPATIBLE, 'error' => Restorer::INCOMPATIBLE, 'updated_at' => now()]);
            self::logFailure($backup, $actor, Restorer::INCOMPATIBLE);

            return ['error' => Restorer::INCOMPATIBLE] + $result;
        }

        try {
            $before = self::request($actor, Backup::PRE_RESTORE, false, $backup->id);
            self::execute($before->id);

            if (Backup::find($before->id)?->status !== Backup::READY) {
                throw new RuntimeException('El respaldo antes de restaurar no quedó listo.');
            }
        } catch (\Throwable $e) {
            report($e);
            self::release($backup->id, self::PRE_FAILED);
            self::logFailure($backup, $actor, self::PRE_FAILED);

            return ['error' => self::PRE_FAILED] + $result;
        }

        try {
            $outcome = DB::transaction(function () use ($data) {
                if (DB::transactionLevel() === 1) {
                    DB::statement('set transaction isolation level repeatable read');
                }

                return self::apply($data['tables']);
            });
        } catch (\Throwable $e) {
            report($e);
            self::release($backup->id, self::FAILED);
            self::logFailure($backup, $actor, self::FAILED);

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
                'result'      => json_encode(['kept_payments' => $outcome['kept_payments'], 'kept_subscriptions' => $outcome['kept_subscriptions']], JSON_UNESCAPED_UNICODE),
            ]);
        } catch (\Throwable $e) {
            report($e);
            $pending[] = 'Marcar el respaldo como restaurado';
        }

        $steps = [
            'Limpiar la memoria de suscripciones y ajustes' => function () {
                Subscriptions::forget();
                PlatformSetting::put([]);
            },
            'Reponer los archivos' => fn () => Attachments::restore($backup),
            'Volver a traer los pagos de la pasarela' => function () use (&$outcome) {
                $outcome['synced'] = PlanBilling::syncAll();
            },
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
            Audit::log(request(), 'backup.platform_restored', [
                'actor'       => $actor,
                'entity_type' => 'backup',
                'entity_id'   => $backup->id,
                'after'       => [
                    'fecha'                  => $backup->created_at->toIso8601String(),
                    'filas_restauradas'      => $outcome['written'],
                    'filas_quitadas'         => $outcome['removed'],
                    'pagos_conservados'      => count($outcome['kept_payments']),
                    'suscripciones_intactas' => $outcome['kept_subscriptions'],
                    'quedo_pendiente'        => $pending,
                ],
            ]);
        } catch (\Throwable $e) {
            report($e);
        }

        return ['restored' => true, 'error' => null, 'pending' => $pending] + $outcome + $result;
    }

    private static function apply(array $snapshot): array
    {
        $names = array_keys(self::TABLES);
        $meta = Restorer::meta($names);
        $keys = Restorer::primaryKeys();
        $links = self::links();
        $kept = self::keptPayments($snapshot);
        $frozen = array_fill_keys($kept['tenants'], true);
        $written = 0;
        $removed = 0;

        foreach (self::TABLES as $table => $mode) {
            if (!isset($meta[$table], $snapshot[$table])) {
                continue;
            }

            $pk = $keys[$table] ?? [];
            $rows = [];

            foreach ($snapshot[$table] as $row) {
                if (self::isFrozen($row, $frozen, $mode)) {
                    continue;
                }

                $rows[] = self::prepare($table, $row, $meta[$table], $mode);
            }

            if ($mode === 'config') {
                $removed += self::removeExtras($table, $pk, $snapshot[$table]);
            }

            if (!$rows || !$pk) {
                continue;
            }

            foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                $json = Restorer::json($chunk, $meta[$table]);

                if ($mode === 'tenants') {
                    $written += self::updateTenants($json);

                    continue;
                }

                if (in_array($mode, ['config', 'catalog', 'counter', 'state'], true)) {
                    $written += self::update($table, array_keys($chunk[0]), $pk, $json, $links[$table] ?? []);
                }

                $written += self::insertMissing($table, array_keys($chunk[0]), $json, $links[$table] ?? []);
            }
        }

        return ['kept_payments' => $kept['list'], 'kept_subscriptions' => $kept['subscriptions'], 'written' => $written, 'removed' => $removed];
    }

    private static function prepare(string $table, array $row, array $meta, string $mode): array
    {
        $skip = $table === 'subscriptions' || $table === 'platform_integrations' ? self::NOT_RESTORED[$table] : [];
        $clean = [];

        foreach ($row as $column => $value) {
            $info = $meta['columns'][$column] ?? null;

            if (!$info || $info['generated'] || in_array($column, $skip, true)) {
                continue;
            }

            $clean[$column] = $value;
        }

        if ($mode === 'integration') {
            $clean['status'] = 'inactive';
        }

        return $clean;
    }

    private static function isFrozen(array $row, array $frozen, string $mode): bool
    {
        if (!$frozen) {
            return false;
        }

        if ($mode === 'tenants') {
            return isset($frozen[$row['id']]);
        }

        if ($mode !== 'state') {
            return false;
        }

        foreach (self::TENANT_LINKS as $column) {
            if (isset($row[$column]) && isset($frozen[$row[$column]])) {
                return true;
            }
        }

        return false;
    }

    private static function update(string $table, array $columns, array $pk, string $json, array $links): int
    {
        $never = self::NEVER_DOWN[$table] ?? [];
        $sets = [];

        foreach ($columns as $column) {
            if (in_array($column, $pk, true)) {
                continue;
            }

            $sets[] = in_array($column, $never, true)
                ? Restorer::quote($column) . ' = greatest(r.' . Restorer::quote($column) . ', ' . Restorer::quote($table) . '.' . Restorer::quote($column) . ')'
                : Restorer::quote($column) . ' = r.' . Restorer::quote($column);
        }

        if (!$sets) {
            return 0;
        }

        $match = implode(' and ', array_map(fn ($c) => Restorer::quote($table) . '.' . Restorer::quote($c) . ' = r.' . Restorer::quote($c), $pk));

        return DB::affectingStatement(
            'update ' . Restorer::quote($table) . ' set ' . implode(', ', $sets)
            . ' from jsonb_populate_recordset(null::' . Restorer::quote($table) . ', ?::jsonb) as r where ' . $match . self::parentsExist($columns, $links),
            [$json]
        );
    }

    private static function insertMissing(string $table, array $columns, string $json, array $links): int
    {
        $list = implode(', ', array_map(fn ($c) => Restorer::quote($c), $columns));

        return DB::affectingStatement(
            'insert into ' . Restorer::quote($table) . ' (' . $list . ') select ' . $list
            . ' from jsonb_populate_recordset(null::' . Restorer::quote($table) . ', ?::jsonb) as r where true' . self::parentsExist($columns, $links)
            . ' on conflict do nothing',
            [$json]
        );
    }

    private static function updateTenants(string $json): int
    {
        $sets = implode(', ', array_map(fn ($c) => Restorer::quote($c) . ' = r.' . Restorer::quote($c), self::TENANT_RESTORED));

        return DB::affectingStatement(
            'update tenants set ' . $sets . ' from jsonb_populate_recordset(null::tenants, ?::jsonb) as r'
            . ' where tenants.id = r.id and tenants.deleted_at is null and tenants.deletion_requested_at is null and tenants.data_purged_at is null',
            [$json]
        );
    }

    private static function parentsExist(array $columns, array $links): string
    {
        $sql = '';

        foreach ($links as $link) {
            if (in_array($link['col'], $columns, true)) {
                $sql .= ' and (r.' . Restorer::quote($link['col']) . ' is null or exists (select 1 from ' . Restorer::quote($link['parent']) . ' p where p.' . Restorer::quote($link['refcol']) . ' = r.' . Restorer::quote($link['col']) . '))';
            }
        }

        return $sql;
    }

    private static function removeExtras(string $table, array $pk, array $snapshot): int
    {
        if (count($pk) !== 1) {
            return 0;
        }

        $keep = array_map(fn ($row) => Restorer::keyOf($row, $pk), $snapshot);
        $sql = 'delete from ' . Restorer::quote($table) . ' where not (' . Restorer::keySql($table, $pk) . ' = any(?::text[]))';

        foreach (self::referencing($table) as $ref) {
            $sql .= ' and not exists (select 1 from ' . Restorer::quote($ref['child']) . ' c where c.' . Restorer::quote($ref['col']) . ' = ' . Restorer::quote($table) . '.' . Restorer::quote($ref['refcol']) . ')';
        }

        return DB::delete($sql, [Restorer::pgArray($keep)]);
    }

    private static function keptPayments(array $snapshot): array
    {
        $invoices = Restorer::pgArray(array_column($snapshot['subscription_invoices'] ?? [], 'id'));
        $payments = Restorer::pgArray(array_column($snapshot['plan_payments'] ?? [], 'id'));
        $list = [];
        $tenants = [];
        $listed = [];

        $newInvoices = DB::select(
            'select i.*, t.name as company, p.name as plan from subscription_invoices i'
            . ' left join tenants t on t.id = i.tenant_id left join subscriptions s on s.id = i.subscription_id left join saas_plans p on p.id = s.plan_id'
            . ' where not (i.id::text = any(?::text[])) order by coalesce(i.paid_at, i.invoice_date, i.created_at)',
            [$invoices]
        );

        $statuses = $newInvoices ? DB::table('statuses')->whereIn('id', array_unique(array_column($newInvoices, 'status_id')))->pluck('name', 'id')->all() : [];

        foreach ($newInvoices as $invoice) {
            $listed[$invoice->id] = true;
            $tenants[$invoice->tenant_id] = $invoice->tenant_id;
            $date = $invoice->paid_at ?? $invoice->invoice_date ?? $invoice->created_at;
            $list[] = [
                'source'    => 'invoice',
                'id'        => $invoice->id,
                'tenant_id' => $invoice->tenant_id,
                'company'   => $invoice->company ?? '—',
                'date'      => $date ? Carbon::parse($date)->toIso8601String() : null,
                'plan'      => $invoice->plan,
                'amount'    => round((float) $invoice->amount, 2),
                'currency'  => $invoice->currency,
                'reference' => self::voucher($invoice),
                'status'    => $statuses[$invoice->status_id] ?? '—',
            ];
        }

        $newPayments = DB::select(
            'select pp.*, t.name as company, p.name as plan from plan_payments pp'
            . ' left join tenants t on t.id = pp.tenant_id left join saas_plans p on p.id = pp.plan_id'
            . ' where not (pp.id::text = any(?::text[])) and pp.status = any(?::text[]) order by coalesce(pp.paid_at, pp.created_at)',
            [$payments, Restorer::pgArray(self::PAID_STATUSES)]
        );

        foreach ($newPayments as $payment) {
            if ($payment->invoice_id && isset($listed[$payment->invoice_id])) {
                continue;
            }

            $tenants[$payment->tenant_id] = $payment->tenant_id;
            $date = $payment->paid_at ?? $payment->created_at;
            $list[] = [
                'source'    => 'plan_payment',
                'id'        => $payment->id,
                'tenant_id' => $payment->tenant_id,
                'company'   => $payment->company ?? '—',
                'date'      => $date ? Carbon::parse($date)->toIso8601String() : null,
                'plan'      => $payment->plan,
                'amount'    => round((float) $payment->amount, 2),
                'currency'  => $payment->currency,
                'reference' => self::reference($payment),
                'status'    => self::PAYMENT_STATUSES[$payment->status] ?? $payment->status,
            ];
        }

        $oldInvoices = [];

        foreach ($snapshot['subscription_invoices'] ?? [] as $row) {
            $oldInvoices[$row['id']] = $row;
        }

        $changedInvoices = $oldInvoices ? DB::select(
            'select i.*, t.name as company, p.name as plan from subscription_invoices i'
            . ' left join tenants t on t.id = i.tenant_id left join subscriptions s on s.id = i.subscription_id left join saas_plans p on p.id = s.plan_id'
            . ' where i.id::text = any(?::text[])',
            [$invoices]
        ) : [];

        $statuses += $changedInvoices ? DB::table('statuses')->whereIn('id', array_unique(array_column($changedInvoices, 'status_id')))->pluck('name', 'id')->all() : [];

        foreach ($changedInvoices as $invoice) {
            $old = $oldInvoices[$invoice->id];

            if ((string) $invoice->status_id === (string) ($old['status_id'] ?? '') && ($invoice->paid_at === null) === (($old['paid_at'] ?? null) === null)) {
                continue;
            }

            $tenants[$invoice->tenant_id] = $invoice->tenant_id;
            $listed[$invoice->id] = true;
            $date = $invoice->paid_at ?? $invoice->invoice_date ?? $invoice->created_at;
            $list[] = [
                'source'    => 'invoice',
                'id'        => $invoice->id,
                'tenant_id' => $invoice->tenant_id,
                'company'   => $invoice->company ?? '—',
                'date'      => $date ? Carbon::parse($date)->toIso8601String() : null,
                'plan'      => $invoice->plan,
                'amount'    => round((float) $invoice->amount, 2),
                'currency'  => $invoice->currency,
                'reference' => self::voucher($invoice),
                'status'    => $statuses[$invoice->status_id] ?? '—',
            ];
        }

        $oldPayments = [];

        foreach ($snapshot['plan_payments'] ?? [] as $row) {
            $oldPayments[$row['id']] = $row['status'];
        }

        $changedPayments = $oldPayments ? DB::select(
            'select pp.*, t.name as company, p.name as plan from plan_payments pp'
            . ' left join tenants t on t.id = pp.tenant_id left join saas_plans p on p.id = pp.plan_id'
            . ' where pp.id::text = any(?::text[]) and pp.status = any(?::text[])',
            [$payments, Restorer::pgArray(self::PAID_STATUSES)]
        ) : [];

        foreach ($changedPayments as $payment) {
            if (($oldPayments[$payment->id] ?? null) === $payment->status || ($payment->invoice_id && isset($listed[$payment->invoice_id]))) {
                continue;
            }

            $tenants[$payment->tenant_id] = $payment->tenant_id;
            $date = $payment->paid_at ?? $payment->created_at;
            $list[] = [
                'source'    => 'plan_payment',
                'id'        => $payment->id,
                'tenant_id' => $payment->tenant_id,
                'company'   => $payment->company ?? '—',
                'date'      => $date ? Carbon::parse($date)->toIso8601String() : null,
                'plan'      => $payment->plan,
                'amount'    => round((float) $payment->amount, 2),
                'currency'  => $payment->currency,
                'reference' => self::reference($payment),
                'status'    => self::PAYMENT_STATUSES[$payment->status] ?? $payment->status,
            ];
        }

        $subscriptions = $tenants ? DB::table('subscriptions')->whereIn('tenant_id', array_values($tenants))->count() : 0;

        return ['list' => $list, 'tenants' => array_values($tenants), 'subscriptions' => $subscriptions];
    }

    private static function links(): array
    {
        $links = [];

        foreach (DB::select(<<<'SQL'
            select c.conrelid::regclass::text as child, a.attname as col, c.confrelid::regclass::text as parent, af.attname as refcol
            from pg_constraint c
            join pg_attribute a on a.attrelid = c.conrelid and a.attnum = c.conkey[1]
            join pg_attribute af on af.attrelid = c.confrelid and af.attnum = c.confkey[1]
            where c.contype = 'f' and c.connamespace = 'public'::regnamespace and cardinality(c.conkey) = 1
        SQL) as $row) {
            $links[$row->child][] = ['col' => $row->col, 'parent' => $row->parent, 'refcol' => $row->refcol];
        }

        return $links;
    }

    private static function referencing(string $table): array
    {
        return array_map(fn ($row) => ['child' => $row->child, 'col' => $row->col, 'refcol' => $row->refcol], DB::select(<<<'SQL'
            select c.conrelid::regclass::text as child, a.attname as col, af.attname as refcol
            from pg_constraint c
            join pg_attribute a on a.attrelid = c.conrelid and a.attnum = c.conkey[1]
            join pg_attribute af on af.attrelid = c.confrelid and af.attnum = c.confkey[1]
            where c.contype = 'f' and c.connamespace = 'public'::regnamespace and cardinality(c.conkey) = 1 and c.confrelid = ?::regclass
        SQL, [$table]));
    }

    private static function logFailure(Backup $backup, User $actor, string $error): void
    {
        try {
            Audit::log(request(), 'backup.platform_restore_failed', [
                'actor'       => $actor,
                'entity_type' => 'backup',
                'entity_id'   => $backup->id,
                'after'       => ['fecha' => $backup->created_at->toIso8601String(), 'motivo' => $error],
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
