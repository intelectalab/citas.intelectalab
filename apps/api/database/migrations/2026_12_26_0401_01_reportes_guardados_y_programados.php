<?php

use App\Support\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE saved_reports (
                id         uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id  uuid        NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                user_id    uuid        NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                name       varchar(80) NOT NULL,
                shared     boolean     NOT NULL DEFAULT false,
                definition jsonb       NOT NULL,
                created_at timestamptz,
                updated_at timestamptz
            )
        SQL);
        DB::statement('CREATE INDEX saved_reports_owner ON saved_reports (tenant_id, user_id)');
        Rls::protect('saved_reports');

        DB::statement(<<<'SQL'
            CREATE TABLE report_schedules (
                id              uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id       uuid        NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                saved_report_id uuid        NOT NULL REFERENCES saved_reports(id) ON DELETE CASCADE,
                user_id         uuid        NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                frequency       varchar(8)  NOT NULL CHECK (frequency IN ('daily', 'weekly', 'monthly')),
                format          varchar(4)  NOT NULL CHECK (format IN ('xlsx', 'pdf')),
                recipients      jsonb       NOT NULL,
                next_run_at     timestamptz NOT NULL,
                last_run_at     timestamptz,
                last_error      varchar(200),
                active          boolean     NOT NULL DEFAULT true,
                created_at      timestamptz,
                updated_at      timestamptz
            )
        SQL);
        DB::statement('CREATE INDEX report_schedules_due ON report_schedules (next_run_at) WHERE active');
        DB::statement('CREATE INDEX report_schedules_report ON report_schedules (saved_report_id)');
        Rls::protect('report_schedules');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS report_schedules');
        DB::statement('DROP TABLE IF EXISTS saved_reports');
    }
};
