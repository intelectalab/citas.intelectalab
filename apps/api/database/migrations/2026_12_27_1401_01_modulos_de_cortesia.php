<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('tenant_addons', 'courtesy_module')) {
            return;
        }

        DB::unprepared(<<<'SQL'
ALTER TABLE tenant_addons
    ALTER COLUMN addon_id DROP NOT NULL,
    ADD COLUMN courtesy_module varchar(60),
    ADD COLUMN note varchar(200),
    ADD COLUMN warned_at timestamptz,
    ADD CONSTRAINT tenant_addons_courtesy_check CHECK (
        (courtesy_module IS NULL AND addon_id IS NOT NULL)
        OR (courtesy_module IS NOT NULL AND addon_id IS NULL AND monthly_price = 0 AND ends_at IS NOT NULL)
    );
CREATE UNIQUE INDEX tenant_addons_courtesy_active ON tenant_addons (tenant_id, courtesy_module) WHERE courtesy_module IS NOT NULL AND status = 'active'
SQL);
    }

    public function down(): void
    {
        if (!Schema::hasColumn('tenant_addons', 'courtesy_module')) {
            return;
        }

        DB::unprepared(<<<'SQL'
DELETE FROM tenant_addons WHERE courtesy_module IS NOT NULL;
DROP INDEX IF EXISTS tenant_addons_courtesy_active;
ALTER TABLE tenant_addons
    DROP CONSTRAINT IF EXISTS tenant_addons_courtesy_check,
    DROP COLUMN courtesy_module,
    DROP COLUMN note,
    DROP COLUMN warned_at,
    ALTER COLUMN addon_id SET NOT NULL
SQL);
    }
};
