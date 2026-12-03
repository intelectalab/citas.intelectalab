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
        if (!Schema::hasTable('data_imports')) {
            Schema::create('data_imports', function (Blueprint $table) {
                $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $table->uuid('tenant_id');
                $table->string('kind', 30);
                $table->string('file_name', 255)->nullable();
                $table->unsignedInteger('created_count')->default(0);
                $table->unsignedInteger('updated_count')->default(0);
                $table->unsignedInteger('skipped_count')->default(0);
                $table->unsignedInteger('rejected_count')->default(0);
                $table->jsonb('rejected')->default('[]');
                $table->uuid('created_by')->nullable();
                $table->timestampTz('created_at')->useCurrent();
                $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
                $table->index(['tenant_id', 'created_at']);
            });
            Rls::protect('data_imports');
        }

        if (!Schema::hasTable('data_import_keys')) {
            Schema::create('data_import_keys', function (Blueprint $table) {
                $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $table->uuid('tenant_id');
                $table->string('kind', 30);
                $table->string('external_key', 120);
                $table->uuid('record_id');
                $table->timestampTz('created_at')->useCurrent();
                $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
                $table->unique(['tenant_id', 'kind', 'external_key']);
            });
            Rls::protect('data_import_keys');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('data_import_keys');
        Schema::dropIfExists('data_imports');
    }
};
