<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('recalls', 'closed_at')) {
            Schema::table('recalls', function (Blueprint $table) {
                $table->timestampTz('closed_at')->nullable();
                $table->index(['tenant_id', 'closed_at']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('recalls', 'closed_at')) {
            Schema::table('recalls', function (Blueprint $table) {
                $table->dropIndex(['tenant_id', 'closed_at']);
                $table->dropColumn('closed_at');
            });
        }
    }
};
