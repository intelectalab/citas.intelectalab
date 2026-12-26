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
        if (!Schema::hasTable('off_peak_prices')) {
            Schema::create('off_peak_prices', function (Blueprint $table) {
                $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $table->uuid('tenant_id');
                $table->uuid('branch_id')->nullable();
                $table->string('name', 80);
                $table->jsonb('weekdays');
                $table->string('starts_local', 5);
                $table->string('ends_local', 5);
                $table->smallInteger('percent');
                $table->jsonb('service_ids')->nullable();
                $table->date('ends_on')->nullable();
                $table->boolean('active')->default(true);
                $table->timestampsTz();
                $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
                $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
                $table->index(['tenant_id', 'active'], 'off_peak_prices_active');
            });

            DB::statement('ALTER TABLE off_peak_prices ADD CONSTRAINT off_peak_prices_percent_check CHECK (percent BETWEEN 1 AND 90)');
            DB::statement('ALTER TABLE off_peak_prices ADD CONSTRAINT off_peak_prices_hours_check CHECK (starts_local < ends_local)');
            Rls::protect('off_peak_prices');
        }

        if (!Schema::hasColumn('appointments', 'list_price')) {
            Schema::table('appointments', function (Blueprint $table) {
                $table->decimal('list_price', 14, 2)->nullable();
                $table->smallInteger('off_peak_percent')->nullable();
            });
        }

        if (!Schema::hasColumn('payment_links', 'booking_price')) {
            Schema::table('payment_links', function (Blueprint $table) {
                $table->decimal('booking_price', 14, 2)->nullable();
                $table->decimal('booking_list_price', 14, 2)->nullable();
                $table->smallInteger('booking_off_peak_percent')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('payment_links', fn (Blueprint $table) => $table->dropColumn(['booking_price', 'booking_list_price', 'booking_off_peak_percent']));
        Schema::table('appointments', fn (Blueprint $table) => $table->dropColumn(['list_price', 'off_peak_percent']));
        Schema::dropIfExists('off_peak_prices');
    }
};
