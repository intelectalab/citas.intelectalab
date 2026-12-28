<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('gift_cards', 'origin')) {
            return;
        }

        DB::unprepared(<<<'SQL'
ALTER TABLE gift_cards
    ADD COLUMN origin          varchar(20) NOT NULL DEFAULT 'counter',
    ADD COLUMN sender_name     varchar(150),
    ADD COLUMN message         varchar(200),
    ADD COLUMN deliver_at      timestamptz,
    ADD COLUMN delivered_at    timestamptz,
    ADD COLUMN deliveries      smallint NOT NULL DEFAULT 0,
    ADD COLUMN view_token_hash varchar(64),
    ADD COLUMN usable_from     timestamptz,
    ADD COLUMN blocked_at      timestamptz,
    ADD COLUMN block_reason    varchar(255),
    ADD CONSTRAINT gift_cards_origin_check CHECK (origin IN ('counter', 'online'));
CREATE UNIQUE INDEX gift_cards_view_token ON gift_cards (view_token_hash) WHERE view_token_hash IS NOT NULL;
CREATE INDEX gift_cards_to_deliver ON gift_cards (deliver_at) WHERE origin = 'online' AND delivered_at IS NULL AND status = 'active';
ALTER TABLE tenant_settings ADD COLUMN online_gift_cards jsonb
SQL);
    }

    public function down(): void
    {
        if (!Schema::hasColumn('gift_cards', 'origin')) {
            return;
        }

        DB::unprepared(<<<'SQL'
ALTER TABLE tenant_settings DROP COLUMN IF EXISTS online_gift_cards;
DROP INDEX IF EXISTS gift_cards_to_deliver;
DROP INDEX IF EXISTS gift_cards_view_token;
ALTER TABLE gift_cards
    DROP CONSTRAINT IF EXISTS gift_cards_origin_check,
    DROP COLUMN origin,
    DROP COLUMN sender_name,
    DROP COLUMN message,
    DROP COLUMN deliver_at,
    DROP COLUMN delivered_at,
    DROP COLUMN deliveries,
    DROP COLUMN view_token_hash,
    DROP COLUMN usable_from,
    DROP COLUMN blocked_at,
    DROP COLUMN block_reason
SQL);
    }
};
