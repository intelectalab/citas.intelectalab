<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('platform_email_suppressions')) {
            Schema::create('platform_email_suppressions', function (Blueprint $table) {
                $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $table->string('email', 190)->unique();
                $table->string('reason', 20);
                $table->string('provider', 20);
                $table->string('detail', 300)->nullable();
                $table->integer('hits')->default(1);
                $table->timestampTz('created_at')->useCurrent();
                $table->timestampTz('updated_at')->useCurrent();
            });

            DB::statement("ALTER TABLE platform_email_suppressions ADD CONSTRAINT platform_email_suppressions_reason_check CHECK (reason IN ('bounce', 'complaint'))");
        }

        if (Schema::hasTable('plan_payments') && !Schema::hasColumn('plan_payments', 'meta')) {
            Schema::table('plan_payments', function (Blueprint $table) {
                $table->jsonb('meta')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('plan_payments') && Schema::hasColumn('plan_payments', 'meta')) {
            Schema::table('plan_payments', function (Blueprint $table) {
                $table->dropColumn('meta');
            });
        }

        Schema::dropIfExists('platform_email_suppressions');
    }
};
