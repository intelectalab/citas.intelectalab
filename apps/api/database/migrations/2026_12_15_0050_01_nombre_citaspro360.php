<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('platform_settings')) {
            return;
        }

        DB::table('platform_settings')
            ->where('key', 'product_name')
            ->whereRaw('value = to_jsonb(?::text)', ['AGENDA360'])
            ->update(['value' => json_encode('CitasPro360')]);
    }

    public function down(): void
    {
        if (!Schema::hasTable('platform_settings')) {
            return;
        }

        DB::table('platform_settings')
            ->where('key', 'product_name')
            ->whereRaw('value = to_jsonb(?::text)', ['CitasPro360'])
            ->update(['value' => json_encode('AGENDA360')]);
    }
};
