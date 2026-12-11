<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users') && !Schema::hasColumn('users', 'notice_settings')) {
            DB::statement('ALTER TABLE users ADD COLUMN notice_settings jsonb NULL');
        }

        if (Schema::hasTable('users') && !Schema::hasColumn('users', 'extra_branch_ids')) {
            DB::statement("ALTER TABLE users ADD COLUMN extra_branch_ids jsonb NOT NULL DEFAULT '[]'::jsonb");
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'notice_settings')) {
            DB::statement('ALTER TABLE users DROP COLUMN notice_settings');
        }

        if (Schema::hasColumn('users', 'extra_branch_ids')) {
            DB::statement('ALTER TABLE users DROP COLUMN extra_branch_ids');
        }
    }
};
