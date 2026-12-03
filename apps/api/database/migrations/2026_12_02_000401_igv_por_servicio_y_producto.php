<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const MODES = "('exonerated', 'unaffected', 'custom')";

    private const KINDS = "('taxed', 'exonerated', 'unaffected')";

    public function up(): void
    {
        foreach (['services', 'products'] as $name) {
            if (Schema::hasTable($name) && !Schema::hasColumn($name, 'tax_mode')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->string('tax_mode', 12)->nullable();
                    $table->decimal('tax_rate', 5, 2)->nullable();
                });

                DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_tax_mode_check CHECK (tax_mode IS NULL OR tax_mode IN " . self::MODES . ')');
                DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_tax_rate_check CHECK (tax_rate IS NULL OR (tax_rate >= 0 AND tax_rate <= 100))");
            }
        }

        if (Schema::hasTable('sale_items') && !Schema::hasColumn('sale_items', 'tax_kind')) {
            Schema::table('sale_items', function (Blueprint $table) {
                $table->string('tax_kind', 12)->nullable();
                $table->decimal('tax_rate', 5, 2)->nullable();
            });

            DB::statement('ALTER TABLE sale_items ADD CONSTRAINT sale_items_tax_kind_check CHECK (tax_kind IS NULL OR tax_kind IN ' . self::KINDS . ')');
        }

        if (Schema::hasTable('sales') && !Schema::hasColumn('sales', 'tax_detail')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->jsonb('tax_detail')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sales') && Schema::hasColumn('sales', 'tax_detail')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->dropColumn('tax_detail');
            });
        }

        if (Schema::hasTable('sale_items') && Schema::hasColumn('sale_items', 'tax_kind')) {
            DB::statement('ALTER TABLE sale_items DROP CONSTRAINT IF EXISTS sale_items_tax_kind_check');
            Schema::table('sale_items', function (Blueprint $table) {
                $table->dropColumn(['tax_kind', 'tax_rate']);
            });
        }

        foreach (['services', 'products'] as $name) {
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
