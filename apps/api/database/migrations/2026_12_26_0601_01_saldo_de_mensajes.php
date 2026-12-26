<?php

use App\Support\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['message_wallets', 'message_charges', 'message_wallet_moves'];

    public function up(): void
    {
        if (!Schema::hasTable('platform_message_rates')) {
            DB::unprepared(<<<'SQL'
CREATE TABLE platform_message_rates (
    id          uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    channel     varchar(20)   NOT NULL CHECK (channel IN ('whatsapp', 'email')),
    category    varchar(20)   NOT NULL CHECK (category IN ('marketing', 'utility', 'service', 'authentication')),
    country     char(2)       NOT NULL DEFAULT 'PE',
    currency    char(3)       NOT NULL DEFAULT 'PEN',
    cost        numeric(12,6) NOT NULL CHECK (cost >= 0),
    price       numeric(12,4) NOT NULL CHECK (price >= 0),
    valid_from  timestamptz   NOT NULL DEFAULT now(),
    note        varchar(200),
    created_by  uuid REFERENCES users(id) ON DELETE SET NULL,
    created_at  timestamptz   NOT NULL DEFAULT now(),
    UNIQUE (channel, category, country, currency, valid_from)
)
SQL);
        }

        if (!Schema::hasTable('message_wallets')) {
            DB::unprepared(<<<'SQL'
CREATE TABLE message_wallets (
    tenant_id      uuid PRIMARY KEY REFERENCES tenants(id) ON DELETE CASCADE,
    currency       char(3)       NOT NULL DEFAULT 'PEN',
    balance        numeric(14,4) NOT NULL DEFAULT 0,
    reserved       numeric(14,4) NOT NULL DEFAULT 0 CHECK (reserved >= 0),
    low_alert_at   numeric(14,4) NOT NULL DEFAULT 5,
    auto_topup     boolean       NOT NULL DEFAULT false,
    auto_below     numeric(14,4),
    auto_amount    numeric(14,2),
    auto_month_max numeric(14,2),
    paused         boolean       NOT NULL DEFAULT false,
    created_at     timestamptz   NOT NULL DEFAULT now(),
    updated_at     timestamptz   NOT NULL DEFAULT now(),
    CONSTRAINT message_wallets_never_negative CHECK (balance >= reserved),
    CHECK (NOT auto_topup OR (auto_below IS NOT NULL AND auto_amount > 0 AND auto_month_max >= auto_amount))
)
SQL);
        }

        if (!Schema::hasTable('message_charges')) {
            DB::unprepared(<<<'SQL'
CREATE TABLE message_charges (
    id                  uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    tenant_id           uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    message_id          uuid REFERENCES messages(id) ON DELETE SET NULL,
    whatsapp_message_id uuid REFERENCES whatsapp_messages(id) ON DELETE SET NULL,
    campaign_id         uuid REFERENCES marketing_campaigns(id) ON DELETE SET NULL,
    automation_rule_id  uuid REFERENCES automation_rules(id) ON DELETE SET NULL,
    channel             varchar(20)   NOT NULL CHECK (channel IN ('whatsapp', 'email')),
    category            varchar(20)   NOT NULL,
    status              varchar(12)   NOT NULL CHECK (status IN ('reserved', 'charged', 'released', 'included', 'external', 'free')),
    rate_id             uuid REFERENCES platform_message_rates(id),
    unit_price          numeric(12,4) NOT NULL DEFAULT 0,
    unit_cost           numeric(12,6) NOT NULL DEFAULT 0,
    provider_message_id varchar(190),
    reason              varchar(200),
    created_at          timestamptz   NOT NULL DEFAULT now(),
    settled_at          timestamptz
);
CREATE UNIQUE INDEX message_charges_message ON message_charges (message_id) WHERE message_id IS NOT NULL;
CREATE UNIQUE INDEX message_charges_wa ON message_charges (whatsapp_message_id) WHERE whatsapp_message_id IS NOT NULL;
CREATE INDEX message_charges_tenant ON message_charges (tenant_id, created_at DESC);
CREATE INDEX message_charges_open ON message_charges (created_at) WHERE status = 'reserved';
CREATE INDEX message_charges_campaign ON message_charges (campaign_id) WHERE campaign_id IS NOT NULL;
CREATE INDEX message_charges_automation ON message_charges (automation_rule_id) WHERE automation_rule_id IS NOT NULL;
CREATE INDEX message_charges_provider ON message_charges (provider_message_id) WHERE provider_message_id IS NOT NULL
SQL);
        }

        if (!Schema::hasTable('message_wallet_moves')) {
            DB::unprepared(<<<'SQL'
CREATE TABLE message_wallet_moves (
    id              uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    seq             bigint GENERATED ALWAYS AS IDENTITY,
    tenant_id       uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    kind            varchar(12)   NOT NULL CHECK (kind IN ('topup', 'charge', 'refund', 'bonus', 'adjust')),
    amount          numeric(14,4) NOT NULL CHECK (amount <> 0),
    balance_after   numeric(14,4) NOT NULL,
    charge_id       uuid,
    plan_payment_id uuid,
    note            varchar(200),
    created_by      uuid,
    created_at      timestamptz   NOT NULL DEFAULT now(),
    CHECK ((kind IN ('topup', 'bonus', 'refund') AND amount > 0) OR (kind = 'charge' AND amount < 0) OR kind = 'adjust'),
    CHECK (kind <> 'adjust' OR (note IS NOT NULL AND created_by IS NOT NULL))
);
CREATE UNIQUE INDEX wallet_moves_topup ON message_wallet_moves (plan_payment_id, kind) WHERE plan_payment_id IS NOT NULL;
CREATE UNIQUE INDEX wallet_moves_charge ON message_wallet_moves (charge_id, kind) WHERE charge_id IS NOT NULL;
CREATE INDEX wallet_moves_tenant ON message_wallet_moves (tenant_id, seq DESC);
CREATE OR REPLACE FUNCTION message_wallet_moves_no_update() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Los movimientos del saldo no se modifican: registra un ajuste.';
END $$;
CREATE TRIGGER message_wallet_moves_no_update BEFORE UPDATE ON message_wallet_moves
    FOR EACH ROW EXECUTE FUNCTION message_wallet_moves_no_update()
SQL);
        }

        foreach (self::TABLES as $table) {
            Rls::protect($table);
        }

        if (!Schema::hasColumn('marketing_campaigns', 'reserved_amount')) {
            DB::statement('ALTER TABLE marketing_campaigns ADD COLUMN estimate jsonb, ADD COLUMN reserved_amount numeric(14,4) NOT NULL DEFAULT 0 CHECK (reserved_amount >= 0)');
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('marketing_campaigns', 'reserved_amount')) {
            DB::statement('ALTER TABLE marketing_campaigns DROP COLUMN reserved_amount, DROP COLUMN estimate');
        }

        Schema::dropIfExists('message_wallet_moves');
        DB::statement('DROP FUNCTION IF EXISTS message_wallet_moves_no_update()');
        Schema::dropIfExists('message_charges');
        Schema::dropIfExists('message_wallets');
        Schema::dropIfExists('platform_message_rates');
    }
};
