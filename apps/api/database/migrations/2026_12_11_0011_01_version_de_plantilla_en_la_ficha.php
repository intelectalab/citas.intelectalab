<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('care_records') && !Schema::hasColumn('care_records', 'template_version')) {
            Schema::table('care_records', function (Blueprint $table) {
                $table->unsignedInteger('template_version')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('care_records') && Schema::hasColumn('care_records', 'template_version')) {
            Schema::table('care_records', function (Blueprint $table) {
                $table->dropColumn('template_version');
            });
        }
    }
};
