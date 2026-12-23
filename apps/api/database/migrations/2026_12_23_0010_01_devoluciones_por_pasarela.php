<?php

use App\Support\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('gateway_refunds')) {
            Schema::create('gateway_refunds', function (Blueprint $table) {
                $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $table->uuid('tenant_id');
                $table->uuid('sale_id');
                $table->uuid('operation_id');
                $table->smallInteger('position')->default(0);
                $table->uuid('refund_request_id')->nullable();
                $table->uuid('payment_id');
                $table->string('provider', 40);
                $table->decimal('amount', 12, 2);
                $table->string('currency', 3)->nullable();
                $table->string('status', 20)->default('queued');
                $table->string('external_id', 190)->nullable();
                $table->string('message', 255)->nullable();
                $table->jsonb('payload');
                $table->uuid('refund_payment_id')->nullable();
                $table->uuid('created_by')->nullable();
                $table->uuid('checked_by')->nullable();
                $table->timestampTz('claimed_at')->nullable();
                $table->timestampTz('sent_at')->nullable();
                $table->timestampTz('registered_at')->nullable();
                $table->timestampsTz();
                $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
                $table->foreign('sale_id')->references('id')->on('sales')->cascadeOnDelete();
                $table->foreign('payment_id')->references('id')->on('payments')->cascadeOnDelete();
                $table->index(['sale_id', 'status']);
                $table->index('operation_id');
                $table->index('payment_id');
            });

            DB::statement("ALTER TABLE gateway_refunds ADD CONSTRAINT gateway_refunds_status_check CHECK (status IN ('queued', 'sending', 'succeeded', 'uncertain', 'rejected', 'skipped'))");
            Rls::protect('gateway_refunds');
        }

        if (!Schema::hasTable('niubiz_purchase_numbers')) {
            Schema::create('niubiz_purchase_numbers', function (Blueprint $table) {
                $table->smallInteger('id')->primary();
                $table->bigInteger('last_number');
            });

            DB::table('niubiz_purchase_numbers')->insert(['id' => 1, 'last_number' => 200000000000]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('niubiz_purchase_numbers');
        Schema::dropIfExists('gateway_refunds');
    }
};
