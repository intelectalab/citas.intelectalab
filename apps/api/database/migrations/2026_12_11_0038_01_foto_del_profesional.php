<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('professionals') && !Schema::hasColumn('professionals', 'photo_url')) {
            Schema::table('professionals', function (Blueprint $table) {
                $table->string('photo_url', 255)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('professionals', 'photo_url')) {
            Schema::table('professionals', function (Blueprint $table) {
                $table->dropColumn('photo_url');
            });
        }
    }
};
