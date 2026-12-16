<?php

use App\Support\BusinessTemplates;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('business_types')) {
            return;
        }

        if (!Schema::hasColumn('business_types', 'group')) {
            Schema::table('business_types', function (Blueprint $table) {
                $table->string('group', 60)->nullable();
            });
        }

        if (!DB::table('business_types')->exists()) {
            return;
        }

        BusinessTemplates::addMissingKitRubros(['dog_training']);
        BusinessTemplates::assignGroups();
        BusinessTemplates::fillRubroRules();
    }

    public function down(): void
    {
        if (Schema::hasTable('business_types') && Schema::hasColumn('business_types', 'group')) {
            Schema::table('business_types', function (Blueprint $table) {
                $table->dropColumn('group');
            });
        }
    }
};
