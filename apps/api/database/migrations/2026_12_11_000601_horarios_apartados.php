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
        if (Schema::hasTable('slot_holds')) {
            return;
        }

        Schema::create('slot_holds', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('tenant_id');
            $table->uuid('branch_id');
            $table->uuid('service_id');
            $table->uuid('professional_id');
            $table->uuid('customer_id')->nullable();
            $table->string('token', 64)->unique();
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->timestampTz('held_until');
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->index(['tenant_id', 'professional_id', 'held_until']);
        });

        Rls::protect('slot_holds');
    }

    public function down(): void
    {
        Schema::dropIfExists('slot_holds');
    }
};
