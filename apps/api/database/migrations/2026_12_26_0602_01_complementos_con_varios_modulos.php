<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('saas_addons', 'module_keys')) {
            DB::statement("ALTER TABLE saas_addons ADD COLUMN module_keys jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(module_keys) = 'array')");
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('saas_addons', 'module_keys')) {
            DB::statement('ALTER TABLE saas_addons DROP COLUMN module_keys');
        }
    }
};
