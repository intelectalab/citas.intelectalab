<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('holidays') && !Schema::hasColumn('holidays', 'open_from')) {
            Schema::table('holidays', function (Blueprint $table) {
                $table->time('open_from')->nullable();
                $table->time('open_until')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('holidays') && Schema::hasColumn('holidays', 'open_from')) {
            Schema::table('holidays', function (Blueprint $table) {
                $table->dropColumn(['open_from', 'open_until']);
            });
        }
    }
};
