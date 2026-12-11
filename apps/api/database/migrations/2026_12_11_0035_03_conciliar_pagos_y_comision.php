<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('payments') || Schema::hasColumn('payments', 'reconciled_at')) {
            return;
        }

        Schema::table('payments', function (Blueprint $table) {
            $table->decimal('fee_amount', 14, 2)->nullable();
            $table->timestampTz('reconciled_at')->nullable();
            $table->uuid('reconciled_by')->nullable();
            $table->decimal('reconciled_amount', 14, 2)->nullable();
            $table->string('reconcile_note', 300)->nullable();
            $table->foreign('reconciled_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['tenant_id', 'reconciled_at']);
        });

        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_fee_amount_check CHECK (fee_amount IS NULL OR fee_amount >= 0)');
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_reconciled_amount_check CHECK (reconciled_amount IS NULL OR reconciled_amount >= 0)');
    }

    public function down(): void
    {
        if (!Schema::hasTable('payments') || !Schema::hasColumn('payments', 'reconciled_at')) {
            return;
        }

        DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_fee_amount_check');
        DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_reconciled_amount_check');

        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['reconciled_by']);
            $table->dropIndex(['tenant_id', 'reconciled_at']);
            $table->dropColumn(['fee_amount', 'reconciled_at', 'reconciled_by', 'reconciled_amount', 'reconcile_note']);
        });
    }
};
