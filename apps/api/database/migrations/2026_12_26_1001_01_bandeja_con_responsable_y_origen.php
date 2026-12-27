<?php

use App\Support\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLES = ['conversation_categories', 'conversation_notes', 'quick_replies', 'conversation_rules'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE conversation_categories (
                id           uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id    uuid        NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                name         varchar(40) NOT NULL,
                color        varchar(7)  NOT NULL CHECK (color ~ '^#[0-9A-Fa-f]{6}$'),
                position     smallint    NOT NULL DEFAULT 0,
                is_complaint boolean     NOT NULL DEFAULT false,
                archived_at  timestamptz,
                created_at   timestamptz,
                updated_at   timestamptz
            );
            CREATE UNIQUE INDEX conversation_categories_name ON conversation_categories (tenant_id, lower(name)) WHERE archived_at IS NULL;

            ALTER TABLE whatsapp_conversations
                ADD COLUMN category_id        uuid REFERENCES conversation_categories(id) ON DELETE SET NULL,
                ADD COLUMN category_suggested boolean NOT NULL DEFAULT false,
                ADD COLUMN assigned_to        uuid REFERENCES users(id) ON DELETE SET NULL,
                ADD COLUMN assigned_at        timestamptz,
                ADD COLUMN source             varchar(12) NOT NULL DEFAULT 'direct' CHECK (source IN ('ad', 'microsite', 'qr', 'campaign', 'web', 'direct')),
                ADD COLUMN source_detail      jsonb,
                ADD COLUMN first_inbound_at   timestamptz,
                ADD COLUMN first_reply_at     timestamptz;
            CREATE INDEX whatsapp_conversations_assigned ON whatsapp_conversations (tenant_id, assigned_to, status);
            CREATE INDEX whatsapp_conversations_category ON whatsapp_conversations (tenant_id, category_id);
            CREATE INDEX whatsapp_conversations_source   ON whatsapp_conversations (tenant_id, source, first_inbound_at);

            CREATE TABLE conversation_notes (
                id              uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id       uuid          NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                conversation_id uuid          NOT NULL REFERENCES whatsapp_conversations(id) ON DELETE CASCADE,
                user_id         uuid          REFERENCES users(id) ON DELETE SET NULL,
                kind            varchar(10)   NOT NULL DEFAULT 'note' CHECK (kind IN ('note', 'event')),
                body            varchar(2000) NOT NULL,
                created_at      timestamptz   NOT NULL DEFAULT now()
            );
            CREATE INDEX conversation_notes_thread ON conversation_notes (conversation_id, created_at);

            CREATE TABLE quick_replies (
                id         uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id  uuid          NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                shortcut   varchar(30)   NOT NULL CHECK (shortcut ~ '^[a-z0-9_-]+$'),
                body       varchar(1000) NOT NULL,
                created_at timestamptz,
                updated_at timestamptz,
                UNIQUE (tenant_id, shortcut)
            );

            CREATE TABLE conversation_rules (
                id          uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id   uuid        NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                position    smallint    NOT NULL DEFAULT 0,
                match_field varchar(10) NOT NULL CHECK (match_field IN ('source', 'category', 'channel')),
                match_value varchar(40) NOT NULL,
                assign_to   uuid        REFERENCES users(id) ON DELETE CASCADE,
                created_at  timestamptz,
                updated_at  timestamptz
            );
            CREATE INDEX conversation_rules_order ON conversation_rules (tenant_id, position);
        SQL);

        foreach (self::TABLES as $table) {
            Rls::protect($table);
        }

        Rls::bypass(fn () => DB::update(<<<'SQL'
            UPDATE whatsapp_conversations c SET first_inbound_at = coalesce(m.first_at, c.last_inbound_at)
            FROM (SELECT conversation_id, min(created_at) AS first_at FROM whatsapp_messages WHERE direction = 'in' GROUP BY conversation_id) m
            WHERE m.conversation_id = c.id
        SQL));
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS conversation_rules;
            DROP TABLE IF EXISTS quick_replies;
            DROP TABLE IF EXISTS conversation_notes;
            ALTER TABLE whatsapp_conversations
                DROP COLUMN IF EXISTS category_id,
                DROP COLUMN IF EXISTS category_suggested,
                DROP COLUMN IF EXISTS assigned_to,
                DROP COLUMN IF EXISTS assigned_at,
                DROP COLUMN IF EXISTS source,
                DROP COLUMN IF EXISTS source_detail,
                DROP COLUMN IF EXISTS first_inbound_at,
                DROP COLUMN IF EXISTS first_reply_at;
            DROP TABLE IF EXISTS conversation_categories;
        SQL);
    }
};
