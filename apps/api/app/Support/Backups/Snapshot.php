<?php

namespace App\Support\Backups;

use App\Models\Backup;
use App\Models\Tenant;
use App\Support\DataBackup;
use App\Support\DataExports;
use App\Support\Files;
use App\Support\Rls;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class Snapshot
{
    public const FORMAT = 1;

    public const BREAKING = [];

    public const FAILED_MESSAGE = 'No se pudo guardar el respaldo. Inténtalo de nuevo.';

    public static function directory(Backup $backup): string
    {
        return "backups/" . ($backup->tenant_id ?? 'platform') . "/{$backup->id}";
    }

    public static function capture(Backup $backup): void
    {
        $directory = self::directory($backup);

        Rls::asTenant($backup->tenant_id, function () use ($backup, $directory) {
            $backup->forceFill(['status' => Backup::RUNNING, 'started_at' => now(), 'error' => null])->save();

            try {
                $tenant = Tenant::findOrFail($backup->tenant_id);
                $migrations = DB::table('migrations')->orderBy('id')->pluck('migration')->all();
                $disk = Files::disk();

                $writer = Vault::writer();

                try {
                    self::stream($writer, $tenant->id, $migrations);
                    $file = $writer->finish();
                } catch (\Throwable $e) {
                    $writer->discard();

                    throw $e;
                }

                $path = "{$directory}/data.json.gz.enc";
                $size = Vault::store($disk, $path, $file);

                $files = Attachments::capture($backup, $directory);
                $filesPath = $files['path'];
                $size += $files['written'];

                $excelPath = "{$directory}/datos.xlsx";
                $excel = DataExports::xlsx(DataBackup::sheets($tenant));
                $disk->put($excelPath, $excel);
                $size += strlen($excel);

                $backup->forceFill([
                    'status'            => Backup::READY,
                    'path'              => $path,
                    'excel_path'        => $excelPath,
                    'files_path'        => $filesPath,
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
                    'error'       => self::FAILED_MESSAGE,
                    'path'        => null,
                    'excel_path'  => null,
                    'files_path'  => null,
                    'finished_at' => now(),
                ])->save();
            }
        });
    }

    public static function read(Backup $backup): array
    {
        if (!$backup->path || !Files::disk()->exists($backup->path)) {
            throw new RuntimeException('El archivo de este respaldo ya no existe.');
        }

        $data = json_decode(Vault::open(Files::disk(), $backup->path), true);

        if (!is_array($data) || ($data['format'] ?? null) !== self::FORMAT || ($data['tenant_id'] ?? null) !== $backup->tenant_id) {
            throw new RuntimeException('Este respaldo no es de esta empresa o no se puede leer.');
        }

        return $data;
    }

    public static function compatible(Backup $backup, ?array $breaking = null, ?array $data = null): bool
    {
        $saved = (array) $backup->schema_migrations;
        $new = array_diff(DB::table('migrations')->pluck('migration')->all(), $saved);

        if (array_intersect($new, $breaking ?? self::BREAKING)) {
            return false;
        }

        try {
            $tables = ($data ?? self::read($backup))['tables'];
        } catch (\Throwable) {
            return false;
        }

        $required = [];

        foreach (DB::select(<<<'SQL'
            select table_name, column_name
            from information_schema.columns
            where table_schema = 'public' and is_nullable = 'NO' and column_default is null
              and is_identity = 'NO' and is_generated = 'NEVER'
        SQL) as $column) {
            $required[$column->table_name][] = $column->column_name;
        }

        foreach ($tables as $table => $rows) {
            if (!$rows) {
                continue;
            }

            $present = array_keys($rows[0]);

            if (array_diff($required[$table] ?? [], $present)) {
                return false;
            }
        }

        return true;
    }

    public const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    public const PAGE = 1000;

    private static function stream(Vault $writer, string $tenantId, array $migrations): void
    {
        $writer->write('{"format":' . self::FORMAT
            . ',"tenant_id":' . json_encode($tenantId, self::JSON)
            . ',"created_at":' . json_encode(now()->toIso8601String(), self::JSON)
            . ',"migrations":' . json_encode($migrations, self::JSON)
            . ',"tenant":' . json_encode((array) DB::table('tenants')->where('id', $tenantId)->first(TenantTables::TENANT_CONFIG), self::JSON)
            . ',"tables":{');

        $children = TenantTables::children();
        $withId = array_flip(array_map(fn ($row) => $row->table_name, DB::select("select table_name from information_schema.columns where table_schema = 'public' and column_name = 'id'")));
        $firstTable = true;

        foreach (TenantTables::ordered()['tables'] as $table) {
            $query = DB::table($table);

            if (isset($children[$table])) {
                self::limit($query, $table, $children, $tenantId);
            } else {
                $query->where("{$table}.tenant_id", $tenantId);
            }

            $query->select("{$table}.*");
            $rows = isset($withId[$table]) ? $query->lazyById(self::PAGE, "{$table}.id", 'id') : $query->cursor();

            $writer->write(($firstTable ? '' : ',') . json_encode($table, self::JSON) . ':[');
            $firstTable = false;
            $firstRow = true;
            $batch = '';

            foreach ($rows as $row) {
                $batch .= ($firstRow ? '' : ',') . json_encode((array) $row, self::JSON);
                $firstRow = false;

                if (strlen($batch) >= 262144) {
                    $writer->write($batch);
                    $batch = '';
                }
            }

            $writer->write($batch . ']');
        }

        $writer->write('}}');
    }

    private static function limit(Builder $query, string $table, array $children, string $tenantId): void
    {
        $link = $children[$table];
        $parent = $link['parent'];

        $query->whereIn("{$table}.{$link['column']}", function (Builder $sub) use ($parent, $children, $tenantId) {
            $sub->from($parent)->select("{$parent}.id");

            if (isset($children[$parent])) {
                self::limit($sub, $parent, $children, $tenantId);
            } else {
                $sub->where("{$parent}.tenant_id", $tenantId);
            }
        });
    }
}
