<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('availability_blocks') && !Schema::hasColumn('availability_blocks', 'series_id')) {
            Schema::table('availability_blocks', function (Blueprint $table) {
                $table->uuid('series_id')->nullable();
                $table->string('repeat_label', 120)->nullable();
                $table->index(['tenant_id', 'series_id']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('availability_blocks') && Schema::hasColumn('availability_blocks', 'series_id')) {
            Schema::table('availability_blocks', function (Blueprint $table) {
                $table->dropIndex(['tenant_id', 'series_id']);
                $table->dropColumn(['series_id', 'repeat_label']);
            });
        }
    }
};
