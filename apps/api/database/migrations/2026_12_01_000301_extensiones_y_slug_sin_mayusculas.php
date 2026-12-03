<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS citext');
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');

        if (Schema::hasTable('tenants')) {
            $duplicated = DB::selectOne('SELECT count(*) AS total FROM (SELECT lower(slug) FROM tenants GROUP BY lower(slug) HAVING count(*) > 1) d');

            if ((int) $duplicated->total === 0) {
                DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS tenants_slug_lower_unique ON tenants (lower(slug))');
            }
        }
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS tenants_slug_lower_unique');
    }
};
