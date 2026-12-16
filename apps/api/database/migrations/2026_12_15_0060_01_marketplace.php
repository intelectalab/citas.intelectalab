<?php

use App\Support\Access;
use App\Support\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public const READER = 'marketplace_reader';

    public const TABLES = ['marketplace_listings', 'marketplace_locations', 'marketplace_services', 'marketplace_photos', 'marketplace_reviews', 'marketplace_reports', 'marketplace_redirects'];

    private const ROLES = [
        'manager'   => ['marketplace.view', 'marketplace.reply'],
        'reception' => ['marketplace.view'],
        'marketing' => ['marketplace.view', 'marketplace.edit', 'marketplace.reply'],
    ];

    public function up(): void
    {
        if (!Schema::hasColumn('tenant_settings', 'marketplace')) {
            Schema::table('tenant_settings', fn (Blueprint $table) => $table->jsonb('marketplace')->default('{}'));
        }

        if (!Schema::hasColumn('branches', 'latitude')) {
            Schema::table('branches', function (Blueprint $table) {
                $table->decimal('latitude', 9, 6)->nullable();
                $table->decimal('longitude', 9, 6)->nullable();
            });
        }

        if (!Schema::hasColumn('appointments', 'new_customer')) {
            Schema::table('appointments', fn (Blueprint $table) => $table->boolean('new_customer')->nullable());
        }

        if (!Schema::hasTable('marketplace_listings')) {
            Schema::create('marketplace_listings', function (Blueprint $table) {
                $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $table->uuid('tenant_ref')->unique();
                $table->string('slug', 100)->unique();
                $table->string('name', 160);
                $table->string('business_type', 150)->nullable();
                $table->string('business_type_slug', 50)->nullable();
                $table->string('business_group', 120)->nullable();
                $table->string('business_group_slug', 50)->nullable();
                $table->string('description', 600)->nullable();
                $table->string('phone', 30)->nullable();
                $table->jsonb('socials')->default('{}');
                $table->jsonb('professionals')->default('[]');
                $table->decimal('price_from', 14, 2)->nullable();
                $table->string('currency', 3)->default('PEN');
                $table->decimal('rating_avg', 3, 2)->nullable();
                $table->unsignedInteger('rating_count')->default(0);
                $table->boolean('featured')->default(false);
                $table->unsignedSmallInteger('photos_limit')->default(3);
                $table->text('search_text')->default('');
                $table->string('status', 20)->default('published');
                $table->string('suspended_reason', 500)->nullable();
                $table->timestampTz('suspended_at')->nullable();
                $table->timestampTz('published_at')->nullable();
                $table->timestampTz('refreshed_at')->nullable();
                $table->timestampsTz();
                $table->index(['status', 'business_group_slug']);
                $table->index(['status', 'business_type_slug']);
            });
            DB::statement("ALTER TABLE marketplace_listings ADD CONSTRAINT marketplace_listings_status_check CHECK (status IN ('published', 'suspended'))");
        }

        if (!Schema::hasTable('marketplace_locations')) {
            Schema::create('marketplace_locations', function (Blueprint $table) {
                $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $table->uuid('listing_id');
                $table->uuid('branch_ref');
                $table->string('name', 150);
                $table->string('address', 255)->nullable();
                $table->string('district', 100)->nullable();
                $table->string('district_slug', 100)->nullable();
                $table->string('department', 100)->nullable();
                $table->string('phone', 30)->nullable();
                $table->decimal('latitude', 9, 6)->nullable();
                $table->decimal('longitude', 9, 6)->nullable();
                $table->jsonb('hours')->default('{}');
                $table->unsignedSmallInteger('sort')->default(0);
                $table->foreign('listing_id')->references('id')->on('marketplace_listings')->cascadeOnDelete();
                $table->index(['district_slug']);
                $table->index(['listing_id']);
            });
        }

        if (!Schema::hasTable('marketplace_services')) {
            Schema::create('marketplace_services', function (Blueprint $table) {
                $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $table->uuid('listing_id');
                $table->uuid('service_ref');
                $table->string('name', 200);
                $table->string('category', 150)->nullable();
                $table->string('description', 300)->nullable();
                $table->decimal('price_from', 14, 2)->nullable();
                $table->unsignedInteger('duration_minutes');
                $table->text('search_text')->default('');
                $table->unsignedSmallInteger('sort')->default(0);
                $table->foreign('listing_id')->references('id')->on('marketplace_listings')->cascadeOnDelete();
                $table->index(['listing_id']);
            });
        }

        if (!Schema::hasTable('marketplace_photos')) {
            Schema::create('marketplace_photos', function (Blueprint $table) {
                $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $table->uuid('listing_id');
                $table->string('kind', 20);
                $table->string('ref', 100)->nullable();
                $table->string('path', 255);
                $table->unsignedSmallInteger('sort')->default(0);
                $table->foreign('listing_id')->references('id')->on('marketplace_listings')->cascadeOnDelete();
                $table->index(['listing_id', 'kind']);
            });
            DB::statement("ALTER TABLE marketplace_photos ADD CONSTRAINT marketplace_photos_kind_check CHECK (kind IN ('cover', 'logo', 'gallery', 'professional', 'review'))");
        }

        if (!Schema::hasTable('marketplace_reviews')) {
            Schema::create('marketplace_reviews', function (Blueprint $table) {
                $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $table->uuid('listing_id');
                $table->uuid('survey_ref')->unique();
                $table->string('author', 60);
                $table->unsignedSmallInteger('stars');
                $table->string('comment', 1000)->nullable();
                $table->string('service', 200)->nullable();
                $table->timestampTz('reviewed_at');
                $table->string('reply', 600)->nullable();
                $table->timestampTz('replied_at')->nullable();
                $table->timestampTz('hidden_at')->nullable();
                $table->string('hidden_reason', 300)->nullable();
                $table->foreign('listing_id')->references('id')->on('marketplace_listings')->cascadeOnDelete();
                $table->index(['listing_id', 'reviewed_at']);
            });
            DB::statement('ALTER TABLE marketplace_reviews ADD CONSTRAINT marketplace_reviews_stars_check CHECK (stars BETWEEN 1 AND 5)');
        }

        if (!Schema::hasTable('marketplace_reports')) {
            Schema::create('marketplace_reports', function (Blueprint $table) {
                $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $table->uuid('listing_ref');
                $table->string('listing_name', 160);
                $table->uuid('review_ref')->nullable();
                $table->string('origin', 20);
                $table->string('reason', 40);
                $table->string('detail', 1000)->nullable();
                $table->string('fingerprint', 64)->nullable();
                $table->string('status', 20)->default('open');
                $table->string('resolution', 300)->nullable();
                $table->timestampTz('resolved_at')->nullable();
                $table->uuid('resolved_by')->nullable();
                $table->timestampsTz();
                $table->index(['status', 'created_at']);
            });
            DB::statement("ALTER TABLE marketplace_reports ADD CONSTRAINT marketplace_reports_status_check CHECK (status IN ('open', 'resolved', 'dismissed'))");
        }

        if (!Schema::hasTable('marketplace_redirects')) {
            Schema::create('marketplace_redirects', function (Blueprint $table) {
                $table->string('old_slug', 100)->primary();
                $table->uuid('tenant_ref');
                $table->timestampTz('created_at')->useCurrent();
                $table->index(['tenant_ref']);
            });
        }

        $this->reader();

        if (Schema::hasTable('saas_plans')) {
            $limits = ['individual' => [3, 0], 'esencial' => [3, 0], 'profesional' => [8, 0], 'empresarial' => [15, 1]];

            foreach (DB::table('saas_plans')->get(['id', 'slug', 'limits']) as $plan) {
                $current = is_string($plan->limits) ? (json_decode($plan->limits, true) ?: []) : (array) $plan->limits;

                if (array_key_exists('marketplace_photos', $current)) {
                    continue;
                }

                [$photos, $featured] = $limits[$plan->slug] ?? [3, 0];
                DB::table('saas_plans')->where('id', $plan->id)->update(['limits' => json_encode($current + ['marketplace_photos' => $photos, 'marketplace_featured' => $featured])]);
            }
        }

        if (!Access::ready()) {
            return;
        }

        Rls::bypass(function () {
            $ids = Access::permissionIds();

            foreach (self::ROLES as $slug => $names) {
                $roles = DB::table('roles')->where('slug', $slug)->where('is_system', true)->whereNotNull('permissions_seeded_at')->pluck('id');
                DB::table('role_permissions')->insertOrIgnore($roles->flatMap(fn ($roleId) => array_map(fn ($name) => ['role_id' => $roleId, 'permission_id' => $ids[$name]], $names))->all());
            }
        });
    }

    private function reader(): void
    {
        $role = self::READER;

        DB::unprepared(<<<SQL
DO \$\$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '{$role}') THEN
        BEGIN
            CREATE ROLE {$role} NOLOGIN NOSUPERUSER NOBYPASSRLS NOINHERIT;
        EXCEPTION WHEN insufficient_privilege THEN
            RAISE NOTICE 'Sin permiso para crear el rol {$role}: lo crea deploy/base-docker/initdb/rol-app.psql.';
        END;
    END IF;
END \$\$;
SQL);

        if (!DB::selectOne('select 1 as ok from pg_roles where rolname = ?', [$role])) {
            return;
        }

        foreach (self::TABLES as $table) {
            if ($table !== 'marketplace_reports') {
                DB::statement("GRANT SELECT ON {$table} TO {$role}");
            }
        }
        DB::statement("GRANT USAGE ON SCHEMA public TO {$role}");
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }

        if (Schema::hasColumn('appointments', 'new_customer')) {
            Schema::table('appointments', fn (Blueprint $table) => $table->dropColumn('new_customer'));
        }

        if (Schema::hasColumn('branches', 'latitude')) {
            Schema::table('branches', fn (Blueprint $table) => $table->dropColumn(['latitude', 'longitude']));
        }

        if (Schema::hasColumn('tenant_settings', 'marketplace')) {
            Schema::table('tenant_settings', fn (Blueprint $table) => $table->dropColumn('marketplace'));
        }

        if (Schema::hasTable('saas_plans')) {
            foreach (DB::table('saas_plans')->get(['id', 'limits']) as $plan) {
                $current = is_string($plan->limits) ? (json_decode($plan->limits, true) ?: []) : (array) $plan->limits;
                unset($current['marketplace_photos'], $current['marketplace_featured']);
                DB::table('saas_plans')->where('id', $plan->id)->update(['limits' => json_encode($current)]);
            }
        }

        if (Schema::hasTable('permissions')) {
            Rls::bypass(function () {
                $ids = DB::table('permissions')->whereIn('name', ['marketplace.view', 'marketplace.edit', 'marketplace.reply'])->pluck('id');
                DB::table('role_permissions')->whereIn('permission_id', $ids)->delete();
                DB::table('user_permissions')->whereIn('permission_id', $ids)->delete();
                DB::table('permissions')->whereIn('id', $ids)->delete();
            });
        }
    }
};
