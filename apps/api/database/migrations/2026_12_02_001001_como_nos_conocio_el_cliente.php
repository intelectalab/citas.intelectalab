<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('customers') || Schema::hasColumn('customers', 'heard_from')) {
            return;
        }

        Schema::table('customers', function (Blueprint $table) {
            $table->string('heard_from', 60)->nullable();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('customers') || !Schema::hasColumn('customers', 'heard_from')) {
            return;
        }

        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('heard_from');
        });
    }
};
