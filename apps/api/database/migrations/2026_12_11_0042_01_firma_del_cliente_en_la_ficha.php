<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('care_records', 'customer_signature_path')) {
            Schema::table('care_records', function (Blueprint $table) {
                $table->string('customer_signature_path', 255)->nullable();
                $table->timestampTz('customer_signed_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('care_records', 'customer_signature_path')) {
            Schema::table('care_records', function (Blueprint $table) {
                $table->dropColumn(['customer_signature_path', 'customer_signed_at']);
            });
        }
    }
};
