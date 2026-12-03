<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('automation_rules')) {
            return;
        }

        DB::statement('ALTER TABLE automation_rules DROP CONSTRAINT IF EXISTS automation_rules_channel_check');
        DB::statement("ALTER TABLE automation_rules ADD CONSTRAINT automation_rules_channel_check CHECK (channel IN ('whatsapp', 'email', 'sms', 'both'))");
    }

    public function down(): void
    {
        if (!Schema::hasTable('automation_rules')) {
            return;
        }

        DB::statement("UPDATE automation_rules SET channel = 'email' WHERE channel = 'both'");
        DB::statement('ALTER TABLE automation_rules DROP CONSTRAINT IF EXISTS automation_rules_channel_check');
        DB::statement("ALTER TABLE automation_rules ADD CONSTRAINT automation_rules_channel_check CHECK (channel IN ('whatsapp', 'email', 'sms'))");
    }
};
