<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE tenants ADD COLUMN IF NOT EXISTS is_demo boolean NOT NULL DEFAULT false');
        DB::statement('ALTER TABLE tenants ADD COLUMN IF NOT EXISTS demo_expires_at timestamptz');
        DB::statement('ALTER TABLE tenants DROP CONSTRAINT IF EXISTS tenants_demo_check');
        DB::statement("ALTER TABLE tenants ADD CONSTRAINT tenants_demo_check CHECK (is_demo = (status = 'demo') AND (is_demo OR demo_expires_at IS NULL))");
        DB::statement('CREATE INDEX IF NOT EXISTS tenants_demo_idx ON tenants (demo_expires_at) WHERE is_demo');
    }

    public function down(): void
    {
        if (DB::table('tenants')->where('is_demo', true)->exists()) {
            throw new RuntimeException('Quedan negocios de ejemplo. Bórralos primero con: php artisan demo:negocios --borrar');
        }

        DB::statement('DROP INDEX IF EXISTS tenants_demo_idx');
        DB::statement('ALTER TABLE tenants DROP CONSTRAINT IF EXISTS tenants_demo_check');
        DB::statement('ALTER TABLE tenants DROP COLUMN IF EXISTS demo_expires_at');
        DB::statement('ALTER TABLE tenants DROP COLUMN IF EXISTS is_demo');
    }
};
