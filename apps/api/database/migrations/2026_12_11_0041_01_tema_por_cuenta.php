<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['users', 'customers'] as $table) {
            if (Schema::hasTable($table) && !Schema::hasColumn($table, 'theme')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->string('theme', 10)->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['users', 'customers'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'theme')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->dropColumn('theme');
                });
            }
        }
    }
};
