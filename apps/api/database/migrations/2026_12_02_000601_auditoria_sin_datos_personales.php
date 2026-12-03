<?php

use App\Support\AuditPrivacy;
use App\Support\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Rls::bypass(function () {
            $this->clean('audit_events', 'audit_events_sin_cambios');
            $this->clean('platform_audit_logs', 'platform_audit_logs_sin_cambios');
        });
    }

    public function down(): void
    {
    }

    private function clean(string $table, string $trigger): void
    {
        if (!Schema::hasTable($table)) {
            return;
        }

        $byActor = Schema::hasColumn($table, 'actor_type');
        $query = fn () => DB::table($table)
            ->select(['id', 'before_data', 'after_data'])
            ->where(function ($where) use ($byActor) {
                $where->whereIn('entity_type', AuditPrivacy::ENTITIES);
                if ($byActor) {
                    $where->orWhere('actor_type', 'customer');
                }
            })
            ->where(fn ($where) => $where->whereNotNull('before_data')->orWhereNotNull('after_data'))
            ->orderBy('id');

        $changes = [];

        foreach ($query()->cursor() as $row) {
            $before = $row->before_data === null ? null : json_decode($row->before_data, true);
            $after = $row->after_data === null ? null : json_decode($row->after_data, true);
            [$from, $to] = AuditPrivacy::clean(is_array($before) ? $before : null, is_array($after) ? $after : null);

            if ($from !== $before || $to !== $after) {
                $changes[$row->id] = [
                    'before_data' => $from === null ? null : json_encode($from, JSON_UNESCAPED_UNICODE),
                    'after_data'  => $to === null ? null : json_encode($to, JSON_UNESCAPED_UNICODE),
                ];
            }
        }

        if ($changes === []) {
            return;
        }

        $guarded = DB::table('pg_trigger')->where('tgname', $trigger)->exists();

        if ($guarded) {
            DB::statement("ALTER TABLE {$table} DISABLE TRIGGER {$trigger}");
        }

        try {
            foreach ($changes as $id => $values) {
                DB::table($table)->where('id', $id)->update($values);
            }
        } finally {
            if ($guarded) {
                DB::statement("ALTER TABLE {$table} ENABLE TRIGGER {$trigger}");
            }
        }
    }
};
