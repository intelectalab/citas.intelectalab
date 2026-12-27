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
        if (!Schema::hasTable('whatsapp_signups')) {
            Schema::create('whatsapp_signups', function (Blueprint $table) {
                $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('state_hash', 64)->unique();
                $table->string('status', 20)->default('open');
                $table->string('waba_id', 40)->nullable();
                $table->string('phone_number_id', 40)->nullable();
                $table->text('credentials')->nullable();
                $table->jsonb('settings')->default('{}');
                $table->timestampTz('expires_at');
                $table->timestampTz('used_at')->nullable();
                $table->timestampTz('completed_at')->nullable();
                $table->timestampsTz();
                $table->index(['tenant_id', 'status']);
                $table->index('completed_at');
            });

            DB::statement("ALTER TABLE whatsapp_signups ADD CONSTRAINT whatsapp_signups_status_check CHECK (status IN ('open', 'used', 'needs_pin', 'done', 'failed'))");
            Rls::protect('whatsapp_signups');
        }

        if (!Schema::hasColumn('whatsapp_templates', 'vars')) {
            Schema::table('whatsapp_templates', function (Blueprint $table) {
                $table->jsonb('vars')->nullable();
                $table->string('starter', 40)->nullable();
            });
        }

        DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS tenant_integrations_wa_number_unique ON tenant_integrations ((settings->>'phone_number_id')) WHERE kind = 'whatsapp' AND settings->>'connection' = 'embedded'");
        DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS tenant_integrations_wa_account_unique ON tenant_integrations ((settings->>'business_account_id')) WHERE kind = 'whatsapp' AND settings->>'connection' = 'embedded'");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS tenant_integrations_wa_account_unique');
        DB::statement('DROP INDEX IF EXISTS tenant_integrations_wa_number_unique');

        if (Schema::hasColumn('whatsapp_templates', 'vars')) {
            Schema::table('whatsapp_templates', fn (Blueprint $table) => $table->dropColumn(['vars', 'starter']));
        }

        Schema::dropIfExists('whatsapp_signups');
    }
};
