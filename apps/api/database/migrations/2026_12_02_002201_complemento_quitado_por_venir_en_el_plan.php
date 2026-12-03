<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tenant_addons') && !Schema::hasColumn('tenant_addons', 'removed_reason')) {
            Schema::table('tenant_addons', function (Blueprint $table) {
                $table->string('removed_reason', 20)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('tenant_addons') && Schema::hasColumn('tenant_addons', 'removed_reason')) {
            Schema::table('tenant_addons', function (Blueprint $table) {
                $table->dropColumn('removed_reason');
            });
        }
    }
};
