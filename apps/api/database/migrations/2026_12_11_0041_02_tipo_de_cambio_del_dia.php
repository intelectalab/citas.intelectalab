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
        if (Schema::hasTable('exchange_rates')) {
            return;
        }

        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('tenant_id');
            $table->string('base_currency', 3);
            $table->string('currency', 3);
            $table->decimal('rate', 16, 6);
            $table->date('rate_date');
            $table->string('source', 30)->default('manual');
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $table->unique(['tenant_id', 'base_currency', 'currency', 'rate_date', 'source']);
            $table->index(['tenant_id', 'currency', 'rate_date']);
        });

        DB::statement('ALTER TABLE exchange_rates ADD CONSTRAINT exchange_rates_rate_check CHECK (rate > 0)');
        Rls::protect('exchange_rates');
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};
