<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('whatsapp_conversations')) {
            if (!Schema::hasColumn('whatsapp_conversations', 'channel')) {
                DB::statement("ALTER TABLE whatsapp_conversations ADD COLUMN channel varchar(10) NOT NULL DEFAULT 'whatsapp'");
                DB::statement("ALTER TABLE whatsapp_conversations ADD CONSTRAINT whatsapp_conversations_channel_check CHECK (channel IN ('whatsapp', 'email'))");
            }

            if (!Schema::hasColumn('whatsapp_conversations', 'email')) {
                DB::statement('ALTER TABLE whatsapp_conversations ADD COLUMN email varchar(190) NULL');
                DB::statement('ALTER TABLE whatsapp_conversations ADD COLUMN subject varchar(255) NULL');
            }

            DB::statement('ALTER TABLE whatsapp_conversations ALTER COLUMN phone DROP NOT NULL');
            DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS whatsapp_conversations_tenant_email_unique ON whatsapp_conversations (tenant_id, lower(email)) WHERE channel = 'email'");
        }

        if (Schema::hasTable('whatsapp_messages') && !Schema::hasColumn('whatsapp_messages', 'subject')) {
            DB::statement('ALTER TABLE whatsapp_messages ADD COLUMN subject varchar(255) NULL');
        }
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS whatsapp_conversations_tenant_email_unique');

        if (Schema::hasColumn('whatsapp_messages', 'subject')) {
            DB::statement('ALTER TABLE whatsapp_messages DROP COLUMN subject');
        }

        if (Schema::hasColumn('whatsapp_conversations', 'channel')) {
            DB::statement("DELETE FROM whatsapp_conversations WHERE channel = 'email'");
            DB::statement('ALTER TABLE whatsapp_conversations DROP CONSTRAINT IF EXISTS whatsapp_conversations_channel_check');
            DB::statement('ALTER TABLE whatsapp_conversations DROP COLUMN channel');
            DB::statement('ALTER TABLE whatsapp_conversations DROP COLUMN email');
            DB::statement('ALTER TABLE whatsapp_conversations DROP COLUMN subject');
            DB::statement('ALTER TABLE whatsapp_conversations ALTER COLUMN phone SET NOT NULL');
        }
    }
};
