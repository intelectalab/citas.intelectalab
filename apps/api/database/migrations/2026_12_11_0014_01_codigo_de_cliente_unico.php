<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('customers')) {
            return;
        }

        DB::statement(<<<'SQL'
            UPDATE customers c SET code = c.code || '-' || d.n
            FROM (
                SELECT id, ROW_NUMBER() OVER (PARTITION BY tenant_id, code ORDER BY created_at, id) - 1 AS n
                FROM customers
            ) d
            WHERE d.id = c.id AND d.n > 0
        SQL);

        DB::statement('ALTER TABLE customers ADD CONSTRAINT customers_tenant_id_code_key UNIQUE (tenant_id, code)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE customers DROP CONSTRAINT IF EXISTS customers_tenant_id_code_key');
    }
};
