<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('customer_package_items')) {
            return;
        }

        DB::statement('ALTER TABLE customer_package_items DROP CONSTRAINT IF EXISTS customer_package_items_check');
        DB::statement('ALTER TABLE customer_package_items ADD CONSTRAINT customer_package_items_check CHECK (sessions_used >= 0)');
    }

    public function down(): void
    {
        if (!Schema::hasTable('customer_package_items')) {
            return;
        }

        DB::statement('UPDATE customer_package_items SET sessions_used = sessions_total WHERE sessions_used > sessions_total');
        DB::statement('ALTER TABLE customer_package_items DROP CONSTRAINT IF EXISTS customer_package_items_check');
        DB::statement('ALTER TABLE customer_package_items ADD CONSTRAINT customer_package_items_check CHECK (sessions_used <= sessions_total)');
    }
};
