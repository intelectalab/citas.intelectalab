<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('waitlist_entries') && !Schema::hasColumn('waitlist_entries', 'windows')) {
            DB::statement('ALTER TABLE waitlist_entries ADD COLUMN windows jsonb NULL');
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('waitlist_entries', 'windows')) {
            DB::statement('ALTER TABLE waitlist_entries DROP COLUMN windows');
        }
    }
};
