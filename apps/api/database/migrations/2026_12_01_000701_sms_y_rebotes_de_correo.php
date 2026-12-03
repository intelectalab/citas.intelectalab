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
        if (Schema::hasTable('tenant_integrations')) {
            DB::statement('ALTER TABLE tenant_integrations DROP CONSTRAINT IF EXISTS tenant_integrations_kind_check');
            DB::statement("ALTER TABLE tenant_integrations ADD CONSTRAINT tenant_integrations_kind_check CHECK (kind IN ('payments', 'invoicing', 'messaging', 'email', 'whatsapp', 'transfer', 'ai', 'sms'))");
        }

        if (Schema::hasTable('messages')) {
            DB::statement('ALTER TABLE messages DROP CONSTRAINT IF EXISTS messages_channel_check');
            DB::statement("ALTER TABLE messages ADD CONSTRAINT messages_channel_check CHECK (channel IN ('email', 'whatsapp', 'call', 'sms'))");
        }

        if (!Schema::hasTable('email_suppressions')) {
            Schema::create('email_suppressions', function (Blueprint $table) {
                $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $table->uuid('tenant_id');
                $table->string('email', 190);
                $table->string('reason', 20);
                $table->string('provider', 20);
                $table->string('detail', 300)->nullable();
                $table->integer('hits')->default(1);
                $table->timestampTz('created_at')->useCurrent();
                $table->timestampTz('updated_at')->useCurrent();
                $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
                $table->unique(['tenant_id', 'email']);
            });

            DB::statement("ALTER TABLE email_suppressions ADD CONSTRAINT email_suppressions_reason_check CHECK (reason IN ('bounce', 'complaint'))");
            Rls::protect('email_suppressions');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('email_suppressions');

        if (Schema::hasTable('messages')) {
            DB::statement("UPDATE messages SET channel = 'email' WHERE channel = 'sms'");
            DB::statement('ALTER TABLE messages DROP CONSTRAINT IF EXISTS messages_channel_check');
            DB::statement("ALTER TABLE messages ADD CONSTRAINT messages_channel_check CHECK (channel IN ('email', 'whatsapp', 'call'))");
        }

        if (Schema::hasTable('tenant_integrations')) {
            DB::statement("DELETE FROM tenant_integrations WHERE kind = 'sms'");
            DB::statement('ALTER TABLE tenant_integrations DROP CONSTRAINT IF EXISTS tenant_integrations_kind_check');
            DB::statement("ALTER TABLE tenant_integrations ADD CONSTRAINT tenant_integrations_kind_check CHECK (kind IN ('payments', 'invoicing', 'messaging', 'email', 'whatsapp', 'transfer', 'ai'))");
        }
    }
};
