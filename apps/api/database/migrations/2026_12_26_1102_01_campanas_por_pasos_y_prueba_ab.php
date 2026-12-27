<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE marketing_campaigns
    ADD COLUMN IF NOT EXISTS goal varchar(20),
    ADD COLUMN IF NOT EXISTS conditions jsonb NOT NULL DEFAULT '[]',
    ADD COLUMN IF NOT EXISTS exclusions jsonb NOT NULL DEFAULT '{}',
    ADD COLUMN IF NOT EXISTS variant_b jsonb,
    ADD COLUMN IF NOT EXISTS image_path varchar(255),
    ADD COLUMN IF NOT EXISTS button_text varchar(25),
    ADD COLUMN IF NOT EXISTS button_url varchar(500),
    ADD COLUMN IF NOT EXISTS ab_decide_at timestamptz,
    ADD COLUMN IF NOT EXISTS ab_winner char(1) CHECK (ab_winner IN ('a', 'b')),
    ADD COLUMN IF NOT EXISTS resent_from uuid REFERENCES marketing_campaigns(id) ON DELETE SET NULL;
CREATE UNIQUE INDEX IF NOT EXISTS marketing_campaigns_one_resend ON marketing_campaigns (resent_from)
    WHERE resent_from IS NOT NULL AND status NOT IN ('cancelled', 'blocked');
CREATE INDEX IF NOT EXISTS marketing_campaigns_ab_due ON marketing_campaigns (ab_decide_at) WHERE ab_decide_at IS NOT NULL AND ab_winner IS NULL;
ALTER TABLE marketing_campaign_recipients ADD COLUMN IF NOT EXISTS variant char(1) DEFAULT 'a' CHECK (variant IN ('a', 'b'));
ALTER TABLE marketing_campaign_recipients DROP CONSTRAINT IF EXISTS marketing_campaign_recipients_status_check;
ALTER TABLE marketing_campaign_recipients ADD CONSTRAINT marketing_campaign_recipients_status_check CHECK (status IN ('waiting', 'pending', 'sent', 'delivered', 'failed', 'skipped'));
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
UPDATE marketing_campaign_recipients SET status = 'failed' WHERE status = 'waiting';
ALTER TABLE marketing_campaign_recipients DROP CONSTRAINT IF EXISTS marketing_campaign_recipients_status_check;
ALTER TABLE marketing_campaign_recipients ADD CONSTRAINT marketing_campaign_recipients_status_check CHECK (status IN ('pending', 'sent', 'delivered', 'failed', 'skipped'));
ALTER TABLE marketing_campaign_recipients DROP COLUMN IF EXISTS variant;
DROP INDEX IF EXISTS marketing_campaigns_one_resend;
DROP INDEX IF EXISTS marketing_campaigns_ab_due;
ALTER TABLE marketing_campaigns
    DROP COLUMN IF EXISTS goal, DROP COLUMN IF EXISTS conditions, DROP COLUMN IF EXISTS exclusions, DROP COLUMN IF EXISTS variant_b,
    DROP COLUMN IF EXISTS image_path, DROP COLUMN IF EXISTS button_text, DROP COLUMN IF EXISTS button_url,
    DROP COLUMN IF EXISTS ab_decide_at, DROP COLUMN IF EXISTS ab_winner, DROP COLUMN IF EXISTS resent_from;
SQL);
    }
};
