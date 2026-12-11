<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('roles') && !Schema::hasColumn('roles', 'catalog_known')) {
            Schema::table('roles', fn (Blueprint $table) => $table->jsonb('catalog_known')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('roles', 'catalog_known')) {
            Schema::table('roles', fn (Blueprint $table) => $table->dropColumn('catalog_known'));
        }
    }
};
