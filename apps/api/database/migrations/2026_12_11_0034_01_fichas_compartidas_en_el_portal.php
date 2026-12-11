<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('care_records') && !Schema::hasColumn('care_records', 'shared_with_customer')) {
            DB::statement('ALTER TABLE care_records ADD COLUMN shared_with_customer boolean NOT NULL DEFAULT false');
            DB::statement('ALTER TABLE care_records ADD COLUMN shared_at timestamptz NULL');
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('care_records', 'shared_with_customer')) {
            DB::statement('ALTER TABLE care_records DROP COLUMN shared_with_customer');
            DB::statement('ALTER TABLE care_records DROP COLUMN shared_at');
        }
    }
};
