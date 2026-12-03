<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['package_plans', 'membership_plans'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (Schema::hasTable($name) && !Schema::hasColumn($name, 'tax_mode')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->string('tax_mode', 12)->nullable();
                    $table->decimal('tax_rate', 5, 2)->nullable();
                });

                DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_tax_mode_check CHECK (tax_mode IS NULL OR tax_mode IN ('exonerated', 'unaffected', 'custom'))");
                DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_tax_rate_check CHECK (tax_rate IS NULL OR (tax_rate >= 0 AND tax_rate <= 100))");
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (Schema::hasTable($name) && Schema::hasColumn($name, 'tax_mode')) {
                DB::statement("ALTER TABLE {$name} DROP CONSTRAINT IF EXISTS {$name}_tax_mode_check");
                DB::statement("ALTER TABLE {$name} DROP CONSTRAINT IF EXISTS {$name}_tax_rate_check");
                Schema::table($name, function (Blueprint $table) {
                    $table->dropColumn(['tax_mode', 'tax_rate']);
                });
            }
        }
    }
};
