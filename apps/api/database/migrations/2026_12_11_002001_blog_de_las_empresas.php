<?php

use App\Support\Access;
use App\Support\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ROLES = [
        'marketing' => ['blog.view', 'blog.edit'],
        'manager'   => ['blog.view'],
    ];

    public function up(): void
    {
        if (!Schema::hasTable('blog_posts')) {
            Schema::create('blog_posts', function (Blueprint $table) {
                $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $table->uuid('tenant_id');
                $table->string('slug', 80);
                $table->string('title', 160);
                $table->string('excerpt', 300)->nullable();
                $table->text('body');
                $table->string('cover_path')->nullable();
                $table->string('seo_title', 120)->nullable();
                $table->string('seo_description', 300)->nullable();
                $table->string('author', 150)->nullable();
                $table->string('keyword', 80)->nullable();
                $table->string('status', 20)->default('draft');
                $table->timestampTz('published_at')->nullable();
                $table->unsignedInteger('views')->default(0);
                $table->uuid('created_by')->nullable();
                $table->timestampsTz();
                $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
                $table->unique(['tenant_id', 'slug']);
                $table->index(['tenant_id', 'status', 'published_at']);
            });

            Rls::protect('blog_posts');
        }

        if (Schema::hasTable('saas_modules')) {
            DB::table('saas_modules')->insertOrIgnore(['key' => 'blog', 'name' => 'Blog', 'is_core' => false, 'sort_order' => 23]);
        }

        if (Schema::hasTable('saas_plans')) {
            foreach (DB::table('saas_plans')->get(['id', 'modules']) as $plan) {
                $modules = is_string($plan->modules) ? (json_decode($plan->modules, true) ?: []) : (array) $plan->modules;

                if (in_array('blog', collect($modules)->flatten()->all(), true)) {
                    continue;
                }

                $modules['marketing'] = array_values([...($modules['marketing'] ?? []), 'blog']);
                DB::table('saas_plans')->where('id', $plan->id)->update(['modules' => json_encode($modules)]);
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

    public function down(): void
    {
        Schema::dropIfExists('blog_posts');

        if (Schema::hasTable('saas_plans')) {
            foreach (DB::table('saas_plans')->get(['id', 'modules']) as $plan) {
                $modules = is_string($plan->modules) ? (json_decode($plan->modules, true) ?: []) : (array) $plan->modules;

                foreach ($modules as $group => $keys) {
                    $modules[$group] = array_values(array_diff((array) $keys, ['blog']));

                    if ($modules[$group] === []) {
                        unset($modules[$group]);
                    }
                }

                DB::table('saas_plans')->where('id', $plan->id)->update(['modules' => json_encode($modules)]);
            }
        }

        if (Schema::hasTable('saas_modules')) {
            DB::table('saas_modules')->where('key', 'blog')->delete();
        }

        if (Schema::hasTable('permissions')) {
            Rls::bypass(function () {
                $ids = DB::table('permissions')->whereIn('name', ['blog.view', 'blog.edit'])->pluck('id');
                DB::table('role_permissions')->whereIn('permission_id', $ids)->delete();
                DB::table('user_permissions')->whereIn('permission_id', $ids)->delete();
                DB::table('permissions')->whereIn('id', $ids)->delete();
            });
        }
    }
};
