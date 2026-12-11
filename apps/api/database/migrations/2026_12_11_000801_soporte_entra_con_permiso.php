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

        $row = DB::table('platform_settings')->where('key', 'support_desk')->first();
        $value = $row && $row->value ? (json_decode((string) $row->value, true) ?: []) : [];

        if (!empty($value['consent_required'])) {
            return;
        }

        $value['consent_required'] = true;

        DB::table('platform_settings')->updateOrInsert(['key' => 'support_desk'], ['value' => json_encode($value), 'updated_at' => now()] + ($row ? [] : ['created_at' => now()]));
    }

    public function down(): void
    {
    }
};
