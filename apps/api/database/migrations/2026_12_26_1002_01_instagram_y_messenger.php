<?php

use App\Support\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE whatsapp_conversations ADD COLUMN external_id varchar(64);
            CREATE UNIQUE INDEX whatsapp_conversations_external_unique ON whatsapp_conversations (tenant_id, channel, external_id) WHERE external_id IS NOT NULL;
            ALTER TABLE whatsapp_conversations DROP CONSTRAINT whatsapp_conversations_channel_check;
            ALTER TABLE whatsapp_conversations ADD CONSTRAINT whatsapp_conversations_channel_check CHECK (channel IN ('whatsapp', 'email', 'instagram', 'messenger'));
            ALTER TABLE tenant_integrations DROP CONSTRAINT tenant_integrations_kind_check;
            ALTER TABLE tenant_integrations ADD CONSTRAINT tenant_integrations_kind_check CHECK (kind IN ('payments', 'invoicing', 'messaging', 'email', 'whatsapp', 'transfer', 'ai', 'sms', 'meta'));
        SQL);
    }

    public function down(): void
    {
        Rls::bypass(function () {
            DB::table('whatsapp_conversations')->whereIn('channel', ['instagram', 'messenger'])->delete();
            DB::table('tenant_integrations')->where('kind', 'meta')->delete();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE tenant_integrations DROP CONSTRAINT tenant_integrations_kind_check;
            ALTER TABLE tenant_integrations ADD CONSTRAINT tenant_integrations_kind_check CHECK (kind IN ('payments', 'invoicing', 'messaging', 'email', 'whatsapp', 'transfer', 'ai', 'sms'));
            ALTER TABLE whatsapp_conversations DROP CONSTRAINT whatsapp_conversations_channel_check;
            ALTER TABLE whatsapp_conversations ADD CONSTRAINT whatsapp_conversations_channel_check CHECK (channel IN ('whatsapp', 'email'));
            DROP INDEX IF EXISTS whatsapp_conversations_external_unique;
            ALTER TABLE whatsapp_conversations DROP COLUMN IF EXISTS external_id;
        SQL);
    }
};
