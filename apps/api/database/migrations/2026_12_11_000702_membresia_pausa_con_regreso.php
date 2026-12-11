<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('memberships') && !Schema::hasColumn('memberships', 'resume_on')) {
            Schema::table('memberships', function (Blueprint $table) {
                $table->date('resume_on')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('memberships') && Schema::hasColumn('memberships', 'resume_on')) {
            Schema::table('memberships', function (Blueprint $table) {
                $table->dropColumn('resume_on');
            });
        }
    }
};
