<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE INDEX IF NOT EXISTS payments_report_date ON payments (tenant_id, (coalesce(confirmed_at, created_at)))');
        DB::statement('CREATE INDEX IF NOT EXISTS sales_report_date ON sales (tenant_id, (coalesce(paid_at, created_at)))');
        DB::statement('CREATE INDEX IF NOT EXISTS commission_entries_earned ON commission_entries (tenant_id, earned_at)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS commission_entries_earned');
        DB::statement('DROP INDEX IF EXISTS sales_report_date');
        DB::statement('DROP INDEX IF EXISTS payments_report_date');
    }
};
