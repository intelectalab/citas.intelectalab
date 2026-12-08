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
        if (!Schema::hasColumn('tenants', 'restoring_since')) {
            DB::statement('ALTER TABLE tenants ADD COLUMN restoring_since timestamptz NULL');
        }

        if (!Schema::hasTable('backups')) {
            Schema::create('backups', function (Blueprint $table) {
                $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $table->text('scope')->default('tenant');
                $table->uuid('tenant_id')->nullable();
                $table->text('kind');
                $table->text('status')->default('queued');
                $table->text('path')->nullable();
                $table->text('excel_path')->nullable();
                $table->text('files_path')->nullable();
                $table->bigInteger('size_bytes')->default(0);
                $table->jsonb('schema_migrations')->default(DB::raw("'[]'::jsonb"));
                $table->uuid('created_by')->nullable();
                $table->text('error')->nullable();
                $table->jsonb('result')->nullable();
                $table->timestampTz('started_at')->nullable();
                $table->timestampTz('finished_at')->nullable();
                $table->timestampTz('expires_at')->nullable();
                $table->timestampTz('restored_at')->nullable();
                $table->timestampTz('offsite_at')->nullable();
                $table->timestampTz('created_at')->useCurrent();
                $table->timestampTz('updated_at')->useCurrent();
                $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
                $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
                $table->index(['tenant_id', 'created_at']);
                $table->index(['scope', 'kind', 'status']);
            });

            DB::statement("ALTER TABLE backups ADD CONSTRAINT backups_scope_check CHECK (scope IN ('tenant', 'platform'))");
            DB::statement("ALTER TABLE backups ADD CONSTRAINT backups_kind_check CHECK (kind IN ('manual', 'auto', 'pre_restore'))");
            DB::statement("ALTER TABLE backups ADD CONSTRAINT backups_status_check CHECK (status IN ('queued', 'running', 'ready', 'failed', 'restoring', 'incompatible'))");
            DB::statement("ALTER TABLE backups ADD CONSTRAINT backups_scope_tenant_check CHECK ((scope = 'tenant' AND tenant_id IS NOT NULL) OR (scope = 'platform' AND tenant_id IS NULL))");
            Rls::protect('backups');
        }

        if (!Schema::hasColumn('backups', 'result')) {
            DB::statement('ALTER TABLE backups ADD COLUMN result jsonb NULL');
        }

        if (!Schema::hasColumn('backups', 'offsite_at')) {
            DB::statement('ALTER TABLE backups ADD COLUMN offsite_at timestamptz NULL');
        }

        if (!Schema::hasTable('data_erasures')) {
            Schema::create('data_erasures', function (Blueprint $table) {
                $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $table->uuid('tenant_id');
                $table->text('table_name');
                $table->uuid('row_id');
                $table->timestampTz('created_at')->useCurrent();
                $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
                $table->index(['tenant_id', 'table_name']);
            });

            Rls::protect('data_erasures');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('data_erasures');
        Schema::dropIfExists('backups');
        DB::statement('ALTER TABLE tenants DROP COLUMN IF EXISTS restoring_since');
    }
};
