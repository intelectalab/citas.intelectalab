<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('marketing_campaign_recipients')) {
            return;
        }

        DB::statement('ALTER TABLE marketing_campaign_recipients ADD COLUMN IF NOT EXISTS opened_at timestamptz NULL');
    }

    public function down(): void
    {
        if (!Schema::hasTable('marketing_campaign_recipients')) {
            return;
        }

        DB::statement('ALTER TABLE marketing_campaign_recipients DROP COLUMN IF EXISTS opened_at');
    }
};
