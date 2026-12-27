<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE tenant_settings ADD COLUMN IF NOT EXISTS monthly_goal jsonb NOT NULL DEFAULT '{}'::jsonb");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE tenant_settings DROP COLUMN IF EXISTS monthly_goal');
    }
};
