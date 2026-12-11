<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE public.products DROP CONSTRAINT IF EXISTS products_tenant_id_sku_key');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS products_tenant_id_sku_active_key ON public.products USING btree (tenant_id, sku) WHERE deleted_at IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS public.products_tenant_id_sku_active_key');
        DB::statement('ALTER TABLE public.products ADD CONSTRAINT products_tenant_id_sku_key UNIQUE (tenant_id, sku)');
    }
};
