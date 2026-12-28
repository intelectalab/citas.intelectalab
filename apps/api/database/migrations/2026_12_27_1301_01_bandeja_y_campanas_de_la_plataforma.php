<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLES = [
        'platform_conversations', 'platform_conversation_notes', 'platform_contact_consents', 'platform_campaigns',
        'platform_automations', 'platform_automation_runs', 'platform_messages',
    ];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE platform_conversations (
    id                 uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    channel            varchar(10)  NOT NULL CHECK (channel IN ('whatsapp', 'instagram', 'messenger', 'web')),
    external_id        varchar(64)  NOT NULL,
    contact_name       varchar(190),
    phone              varchar(30),
    email              varchar(190),
    lead_id            uuid REFERENCES web_leads(id) ON DELETE SET NULL,
    tenant_ref         uuid REFERENCES tenants(id) ON DELETE SET NULL,
    status             varchar(12)  NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'needs_human', 'closed')),
    handoff_reason     varchar(255),
    category           varchar(30),
    category_suggested boolean      NOT NULL DEFAULT false,
    assigned_to        uuid REFERENCES users(id) ON DELETE SET NULL,
    assigned_at        timestamptz,
    source             varchar(12)  NOT NULL DEFAULT 'direct' CHECK (source IN ('ad', 'microsite', 'qr', 'campaign', 'web', 'direct')),
    source_detail      jsonb,
    ai_enabled         boolean      NOT NULL DEFAULT true,
    unread             integer      NOT NULL DEFAULT 0,
    first_inbound_at   timestamptz,
    first_reply_at     timestamptz,
    last_inbound_at    timestamptz,
    last_message_at    timestamptz,
    created_at         timestamptz  NOT NULL DEFAULT now(),
    updated_at         timestamptz  NOT NULL DEFAULT now(),
    UNIQUE (channel, external_id)
);
CREATE INDEX platform_conversations_recent ON platform_conversations (last_message_at DESC);
CREATE INDEX platform_conversations_assigned ON platform_conversations (assigned_to, status);
CREATE INDEX platform_conversations_lead ON platform_conversations (lead_id) WHERE lead_id IS NOT NULL;

CREATE TABLE platform_conversation_notes (
    id              uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    conversation_id uuid          NOT NULL REFERENCES platform_conversations(id) ON DELETE CASCADE,
    user_id         uuid          REFERENCES users(id) ON DELETE SET NULL,
    kind            varchar(10)   NOT NULL DEFAULT 'note' CHECK (kind IN ('note', 'event')),
    body            varchar(2000) NOT NULL,
    created_at      timestamptz   NOT NULL DEFAULT now()
);
CREATE INDEX platform_conversation_notes_thread ON platform_conversation_notes (conversation_id, created_at);

CREATE TABLE platform_contact_consents (
    channel    varchar(10)  NOT NULL CHECK (channel IN ('whatsapp', 'email')),
    address    varchar(190) NOT NULL,
    granted    boolean      NOT NULL,
    source     varchar(60)  NOT NULL,
    evidence   jsonb        NOT NULL DEFAULT '{}',
    updated_at timestamptz  NOT NULL DEFAULT now(),
    PRIMARY KEY (channel, address)
);

CREATE TABLE platform_campaigns (
    id           uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    name         varchar(150) NOT NULL,
    goal         varchar(20),
    channel      varchar(10)  NOT NULL CHECK (channel IN ('whatsapp', 'email')),
    segment      jsonb        NOT NULL DEFAULT '{}',
    conditions   jsonb        NOT NULL DEFAULT '[]',
    exclusions   jsonb        NOT NULL DEFAULT '{"recent_days": 7}',
    subject      varchar(200),
    body         text,
    whatsapp     jsonb,
    variant_b    jsonb,
    ab_decide_at timestamptz,
    ab_winner    char(1) CHECK (ab_winner IN ('a', 'b')),
    resent_from  uuid REFERENCES platform_campaigns(id) ON DELETE SET NULL,
    status       varchar(12)  NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'scheduled', 'sending', 'sent', 'cancelled', 'blocked')),
    estimate     jsonb,
    stats        jsonb        NOT NULL DEFAULT '{}',
    scheduled_at timestamptz,
    sent_at      timestamptz,
    created_by   uuid REFERENCES users(id) ON DELETE SET NULL,
    created_at   timestamptz  NOT NULL DEFAULT now(),
    updated_at   timestamptz  NOT NULL DEFAULT now()
);
CREATE INDEX platform_campaigns_due ON platform_campaigns (scheduled_at) WHERE status = 'scheduled';
CREATE UNIQUE INDEX platform_campaigns_one_resend ON platform_campaigns (resent_from) WHERE resent_from IS NOT NULL AND status NOT IN ('cancelled', 'blocked');

CREATE TABLE platform_automations (
    id            uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    trigger_event varchar(40)  NOT NULL,
    name          varchar(150) NOT NULL,
    channel       varchar(10)  NOT NULL CHECK (channel IN ('whatsapp', 'email')),
    category      varchar(20)  NOT NULL DEFAULT 'marketing' CHECK (category IN ('marketing', 'utility')),
    delay_minutes integer      NOT NULL DEFAULT 0 CHECK (delay_minutes >= 0),
    repeat_days   integer      NOT NULL DEFAULT 0 CHECK (repeat_days >= 0),
    subject       varchar(200),
    body          text         NOT NULL,
    whatsapp      jsonb,
    steps         jsonb        NOT NULL DEFAULT '[]',
    version       integer      NOT NULL DEFAULT 1,
    quiet_hours   boolean      NOT NULL DEFAULT true,
    is_active     boolean      NOT NULL DEFAULT false,
    enabled_at    timestamptz,
    updated_by    uuid REFERENCES users(id) ON DELETE SET NULL,
    created_at    timestamptz  NOT NULL DEFAULT now(),
    updated_at    timestamptz  NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX platform_automations_one_active ON platform_automations (trigger_event) WHERE is_active;

CREATE TABLE platform_automation_runs (
    id            uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    automation_id uuid         NOT NULL REFERENCES platform_automations(id) ON DELETE CASCADE,
    subject_type  varchar(10)  NOT NULL CHECK (subject_type IN ('tenant', 'lead')),
    subject_id    uuid         NOT NULL,
    event_key     varchar(120) NOT NULL,
    context       jsonb        NOT NULL DEFAULT '{}',
    steps         jsonb        NOT NULL,
    step          smallint     NOT NULL DEFAULT 0,
    waited        boolean      NOT NULL DEFAULT false,
    status        varchar(10)  NOT NULL DEFAULT 'waiting' CHECK (status IN ('waiting', 'running', 'done', 'stopped', 'failed')),
    stop_reason   varchar(40),
    next_at       timestamptz,
    attempts      smallint     NOT NULL DEFAULT 0,
    entered_at    timestamptz  NOT NULL DEFAULT now(),
    finished_at   timestamptz,
    UNIQUE (automation_id, subject_id, event_key)
);
CREATE INDEX platform_automation_runs_due ON platform_automation_runs (next_at) WHERE status = 'waiting';
CREATE INDEX platform_automation_runs_subject ON platform_automation_runs (subject_type, subject_id, status);

CREATE TABLE platform_messages (
    id                  uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    conversation_id     uuid REFERENCES platform_conversations(id) ON DELETE CASCADE,
    campaign_id         uuid REFERENCES platform_campaigns(id) ON DELETE SET NULL,
    automation_id       uuid REFERENCES platform_automations(id) ON DELETE SET NULL,
    run_id              uuid REFERENCES platform_automation_runs(id) ON DELETE SET NULL,
    step                smallint,
    lead_id             uuid REFERENCES web_leads(id) ON DELETE SET NULL,
    tenant_ref          uuid REFERENCES tenants(id) ON DELETE SET NULL,
    direction           varchar(3)    NOT NULL CHECK (direction IN ('in', 'out')),
    channel             varchar(10)   NOT NULL,
    category            varchar(20),
    variant             char(1) CHECK (variant IN ('a', 'b')),
    to_address          varchar(255),
    subject             varchar(255),
    body                text          NOT NULL,
    template            varchar(120),
    template_data       jsonb,
    status              varchar(12)   NOT NULL CHECK (status IN ('received', 'queued', 'sent', 'simulated', 'delivered', 'read', 'failed', 'not_sent')),
    unit_cost           numeric(12,6) NOT NULL DEFAULT 0,
    provider_message_id varchar(190),
    dedupe_key          varchar(190) UNIQUE,
    sent_by             uuid REFERENCES users(id) ON DELETE SET NULL,
    by_assistant        boolean       NOT NULL DEFAULT false,
    error               varchar(500),
    attempts            integer       NOT NULL DEFAULT 0,
    scheduled_at        timestamptz,
    sent_at             timestamptz,
    delivered_at        timestamptz,
    read_at             timestamptz,
    created_at          timestamptz   NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX platform_messages_provider ON platform_messages (provider_message_id) WHERE provider_message_id IS NOT NULL;
CREATE UNIQUE INDEX platform_messages_step ON platform_messages (run_id, step, to_address) WHERE run_id IS NOT NULL;
CREATE INDEX platform_messages_conversation ON platform_messages (conversation_id, created_at);
CREATE INDEX platform_messages_campaign ON platform_messages (campaign_id, status) WHERE campaign_id IS NOT NULL;
CREATE INDEX platform_messages_automation ON platform_messages (automation_id, created_at) WHERE automation_id IS NOT NULL;
CREATE INDEX platform_messages_address ON platform_messages (channel, to_address, created_at);
CREATE INDEX platform_messages_due ON platform_messages (scheduled_at) WHERE status = 'queued';
SQL);

        foreach (self::TABLES as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY platform_only ON {$table} USING (app_rls_bypass()) WITH CHECK (app_rls_bypass())");
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            DB::statement("DROP TABLE IF EXISTS {$table}");
        }

        DB::table('platform_settings')->whereIn('key', ['inbox', 'growth.console'])->delete();
        DB::table('platform_integrations')->where('kind', 'platform_meta')->delete();
    }
};
