<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE platform_saved_reports (
                id          uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                user_id     uuid        NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                name        varchar(80) NOT NULL,
                shared      boolean     NOT NULL DEFAULT false,
                definition  jsonb       NOT NULL,
                frequency   varchar(8) CHECK (frequency IN ('daily', 'weekly', 'monthly')),
                recipients  jsonb       NOT NULL DEFAULT '[]'::jsonb,
                next_run_at timestamptz,
                last_run_at timestamptz,
                last_error  varchar(200),
                created_at  timestamptz,
                updated_at  timestamptz,
                CHECK (frequency IS NULL OR next_run_at IS NOT NULL)
            )
        SQL);
        DB::statement('CREATE INDEX platform_saved_reports_owner ON platform_saved_reports (user_id)');
        DB::statement('CREATE INDEX platform_saved_reports_due ON platform_saved_reports (next_run_at) WHERE frequency IS NOT NULL');
        DB::statement('ALTER TABLE platform_saved_reports ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE platform_saved_reports FORCE ROW LEVEL SECURITY');
        DB::statement('CREATE POLICY platform_only ON platform_saved_reports USING (app_rls_bypass()) WITH CHECK (app_rls_bypass())');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS platform_saved_reports');
    }
};
