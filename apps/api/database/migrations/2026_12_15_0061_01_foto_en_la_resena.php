<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('surveys', 'photo_path')) {
            Schema::table('surveys', fn (Blueprint $table) => $table->string('photo_path', 255)->nullable());
        }

        if (!Schema::hasColumn('marketplace_reviews', 'photo_hidden_at')) {
            Schema::table('marketplace_reviews', function (Blueprint $table) {
                $table->timestampTz('photo_hidden_at')->nullable();
                $table->string('photo_hidden_reason', 300)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('marketplace_reviews', 'photo_hidden_at')) {
            Schema::table('marketplace_reviews', fn (Blueprint $table) => $table->dropColumn(['photo_hidden_at', 'photo_hidden_reason']));
        }

        if (Schema::hasColumn('surveys', 'photo_path')) {
            Schema::table('surveys', fn (Blueprint $table) => $table->dropColumn('photo_path'));
        }
    }
};
