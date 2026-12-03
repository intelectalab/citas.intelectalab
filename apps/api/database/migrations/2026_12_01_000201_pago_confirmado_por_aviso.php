<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('payment_links')) {
            return;
        }

        if (!Schema::hasColumn('payment_links', 'confirming_at')) {
            Schema::table('payment_links', function (Blueprint $table) {
                $table->timestampTz('confirming_at')->nullable();
                $table->string('gateway_reference', 120)->nullable();
            });
        }

        DB::statement('ALTER TABLE payment_links DROP CONSTRAINT IF EXISTS payment_links_status_check');
        DB::statement("ALTER TABLE payment_links ADD CONSTRAINT payment_links_status_check CHECK (status IN ('pending', 'confirming', 'review', 'paid', 'expired', 'cancelled', 'failed'))");
    }

    public function down(): void
    {
        if (!Schema::hasTable('payment_links')) {
            return;
        }

        DB::table('payment_links')->where('status', 'confirming')->update(['status' => 'pending']);
        DB::statement('ALTER TABLE payment_links DROP CONSTRAINT IF EXISTS payment_links_status_check');
        DB::statement("ALTER TABLE payment_links ADD CONSTRAINT payment_links_status_check CHECK (status IN ('pending', 'review', 'paid', 'expired', 'cancelled', 'failed'))");

        if (Schema::hasColumn('payment_links', 'confirming_at')) {
            Schema::table('payment_links', function (Blueprint $table) {
                $table->dropColumn(['confirming_at', 'gateway_reference']);
            });
        }
    }
};
