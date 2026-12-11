<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('rooms') && !Schema::hasColumn('rooms', 'space_type')) {
            Schema::table('rooms', function (Blueprint $table) {
                $table->string('space_type', 30)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('rooms') && Schema::hasColumn('rooms', 'space_type')) {
            Schema::table('rooms', function (Blueprint $table) {
                $table->dropColumn('space_type');
            });
        }
    }
};
