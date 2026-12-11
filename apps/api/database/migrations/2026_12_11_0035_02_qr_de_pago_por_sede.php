<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('payment_qr_codes') || Schema::hasColumn('payment_qr_codes', 'branch_id')) {
            return;
        }

        Schema::table('payment_qr_codes', function (Blueprint $table) {
            $table->uuid('branch_id')->nullable();
            $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE payment_qr_codes DROP CONSTRAINT IF EXISTS payment_qr_codes_tenant_id_method_key');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS payment_qr_codes_company_unique ON payment_qr_codes (tenant_id, method) WHERE branch_id IS NULL');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS payment_qr_codes_branch_unique ON payment_qr_codes (tenant_id, branch_id, method) WHERE branch_id IS NOT NULL');
    }

    public function down(): void
    {
        if (!Schema::hasTable('payment_qr_codes') || !Schema::hasColumn('payment_qr_codes', 'branch_id')) {
            return;
        }

        DB::table('payment_qr_codes')->whereNotNull('branch_id')->delete();
        DB::statement('DROP INDEX IF EXISTS payment_qr_codes_company_unique');
        DB::statement('DROP INDEX IF EXISTS payment_qr_codes_branch_unique');

        Schema::table('payment_qr_codes', function (Blueprint $table) {
            $table->dropForeign(['branch_id']);
            $table->dropColumn('branch_id');
        });

        DB::statement('ALTER TABLE payment_qr_codes ADD CONSTRAINT payment_qr_codes_tenant_id_method_key UNIQUE (tenant_id, method)');
    }
};
