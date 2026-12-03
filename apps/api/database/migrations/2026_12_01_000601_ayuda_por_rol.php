<?php

use Database\Seeders\HelpGuidesSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('help_articles')) {
            return;
        }

        if (!Schema::hasColumn('help_articles', 'roles')) {
            Schema::table('help_articles', function (Blueprint $table) {
                $table->jsonb('roles')->nullable();
            });
        }

        (new HelpGuidesSeeder())->run();
    }

    public function down(): void
    {
        if (Schema::hasColumn('help_articles', 'roles')) {
            \Illuminate\Support\Facades\DB::table('help_articles')->whereIn('slug', array_column(HelpGuidesSeeder::guides(), 'slug'))->delete();

            Schema::table('help_articles', function (Blueprint $table) {
                $table->dropColumn('roles');
            });
        }
    }
};
