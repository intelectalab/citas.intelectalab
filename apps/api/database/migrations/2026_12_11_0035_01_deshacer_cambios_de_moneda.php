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
        if (!Schema::hasTable('currency_changes')) {
            return;
        }

        if (!Schema::hasColumn('currency_changes', 'reverted_at')) {
            Schema::table('currency_changes', function (Blueprint $table) {
                $table->timestampTz('reverted_at')->nullable();
                $table->uuid('reverted_by')->nullable();
                $table->foreign('reverted_by')->references('id')->on('users')->nullOnDelete();
            });
        }

        DB::statement('ALTER TABLE currency_changes DROP CONSTRAINT IF EXISTS currency_changes_kind_check');
        DB::statement("ALTER TABLE currency_changes ADD CONSTRAINT currency_changes_kind_check CHECK (kind IN ('setting', 'relabel', 'convert', 'catalog'))");

        if (!Schema::hasTable('currency_change_rows')) {
            Schema::create('currency_change_rows', function (Blueprint $table) {
                $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $table->uuid('tenant_id');
                $table->uuid('currency_change_id');
                $table->string('table_name', 60);
                $table->uuid('row_id');
                $table->jsonb('before');
                $table->jsonb('after')->nullable();
                $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
                $table->foreign('currency_change_id')->references('id')->on('currency_changes')->cascadeOnDelete();
                $table->index(['currency_change_id', 'table_name']);
            });
            Rls::protect('currency_change_rows');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('currency_change_rows');

        if (Schema::hasTable('currency_changes') && Schema::hasColumn('currency_changes', 'reverted_at')) {
            DB::table('currency_changes')->where('kind', 'catalog')->delete();
            DB::statement('ALTER TABLE currency_changes DROP CONSTRAINT IF EXISTS currency_changes_kind_check');
            DB::statement("ALTER TABLE currency_changes ADD CONSTRAINT currency_changes_kind_check CHECK (kind IN ('setting', 'relabel', 'convert'))");
            Schema::table('currency_changes', function (Blueprint $table) {
                $table->dropForeign(['reverted_by']);
                $table->dropColumn(['reverted_at', 'reverted_by']);
            });
        }
    }
};
