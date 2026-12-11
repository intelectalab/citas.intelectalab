<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('coupons')) {
            Schema::table('coupons', function (Blueprint $table) {
                if (!Schema::hasColumn('coupons', 'per_customer_limit')) {
                    $table->integer('per_customer_limit')->nullable();
                }

                if (!Schema::hasColumn('coupons', 'new_customers_only')) {
                    $table->boolean('new_customers_only')->default(false);
                }

                if (!Schema::hasColumn('coupons', 'service_ids')) {
                    $table->jsonb('service_ids')->nullable();
                }

                if (!Schema::hasColumn('coupons', 'branch_ids')) {
                    $table->jsonb('branch_ids')->nullable();
                }
            });

            DB::statement('ALTER TABLE coupons DROP CONSTRAINT IF EXISTS coupons_per_customer_limit_check');
            DB::statement('ALTER TABLE coupons ADD CONSTRAINT coupons_per_customer_limit_check CHECK (per_customer_limit IS NULL OR per_customer_limit > 0)');
        }

        if (Schema::hasTable('coupon_redemptions')) {
            DB::statement('CREATE INDEX IF NOT EXISTS coupon_redemptions_coupon_customer_index ON coupon_redemptions (coupon_id, customer_id)');
        }

        if (Schema::hasTable('sales') && !Schema::hasColumn('sales', 'tip_professional_id')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->uuid('tip_professional_id')->nullable();
                $table->foreign('tip_professional_id')->references('id')->on('professionals')->nullOnDelete();
            });
        }

        if (Schema::hasTable('commission_entries')) {
            DB::statement('ALTER TABLE commission_entries DROP CONSTRAINT IF EXISTS commission_entries_source_check');
            DB::statement("ALTER TABLE commission_entries ADD CONSTRAINT commission_entries_source_check CHECK (source IN ('sale', 'package_use', 'refund', 'tip'))");
            DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS commission_entries_tip_unique ON commission_entries (sale_id) WHERE source = 'tip'");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('commission_entries')) {
            DB::statement('DROP INDEX IF EXISTS commission_entries_tip_unique');
            DB::table('commission_entries')->where('source', 'tip')->delete();
            DB::statement('ALTER TABLE commission_entries DROP CONSTRAINT IF EXISTS commission_entries_source_check');
            DB::statement("ALTER TABLE commission_entries ADD CONSTRAINT commission_entries_source_check CHECK (source IN ('sale', 'package_use', 'refund'))");
        }

        if (Schema::hasColumn('sales', 'tip_professional_id')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->dropForeign(['tip_professional_id']);
                $table->dropColumn('tip_professional_id');
            });
        }

        DB::statement('DROP INDEX IF EXISTS coupon_redemptions_coupon_customer_index');

        if (Schema::hasTable('coupons')) {
            DB::statement('ALTER TABLE coupons DROP CONSTRAINT IF EXISTS coupons_per_customer_limit_check');

            Schema::table('coupons', function (Blueprint $table) {
                foreach (['per_customer_limit', 'new_customers_only', 'service_ids', 'branch_ids'] as $column) {
                    if (Schema::hasColumn('coupons', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
