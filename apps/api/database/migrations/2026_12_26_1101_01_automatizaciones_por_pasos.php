<?php

use App\Support\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE automation_rules
    ADD COLUMN IF NOT EXISTS steps jsonb,
    ADD COLUMN IF NOT EXISTS version integer NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS is_custom boolean NOT NULL DEFAULT false,
    ADD COLUMN IF NOT EXISTS replaces varchar(40),
    ADD COLUMN IF NOT EXISTS deleted_at timestamptz;
DROP INDEX IF EXISTS automation_rules_tenant_trigger_unique;
CREATE UNIQUE INDEX automation_rules_tenant_trigger_unique ON automation_rules (tenant_id, trigger_event) WHERE NOT is_custom;
SQL);

        if (!Schema::hasTable('automation_runs')) {
            DB::unprepared(<<<'SQL'
CREATE TABLE automation_runs (
    id                 uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    tenant_id          uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    automation_rule_id uuid NOT NULL REFERENCES automation_rules(id) ON DELETE CASCADE,
    customer_id        uuid NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
    appointment_id     uuid REFERENCES appointments(id) ON DELETE SET NULL,
    event_key          varchar(120) NOT NULL,
    context            jsonb        NOT NULL DEFAULT '{}',
    steps              jsonb        NOT NULL,
    step               smallint     NOT NULL DEFAULT 0,
    waited             boolean      NOT NULL DEFAULT false,
    status             varchar(10)  NOT NULL DEFAULT 'waiting' CHECK (status IN ('waiting', 'running', 'done', 'stopped', 'failed')),
    stop_reason        varchar(40),
    next_at            timestamptz,
    anchor_at          timestamptz,
    attempts           smallint     NOT NULL DEFAULT 0,
    entered_at         timestamptz  NOT NULL DEFAULT now(),
    finished_at        timestamptz,
    UNIQUE (automation_rule_id, customer_id, event_key)
);
CREATE INDEX automation_runs_due ON automation_runs (next_at) WHERE status = 'waiting';
CREATE INDEX automation_runs_rule ON automation_runs (tenant_id, automation_rule_id, status);
CREATE INDEX automation_runs_appointment ON automation_runs (appointment_id) WHERE appointment_id IS NOT NULL AND status = 'waiting';
CREATE INDEX automation_runs_customer ON automation_runs (customer_id, status)
SQL);
        }

        DB::unprepared(<<<'SQL'
ALTER TABLE automation_logs
    ADD COLUMN IF NOT EXISTS run_id uuid REFERENCES automation_runs(id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS step smallint,
    ADD COLUMN IF NOT EXISTS is_notice boolean NOT NULL DEFAULT false,
    ADD COLUMN IF NOT EXISTS opened_at timestamptz;
CREATE UNIQUE INDEX IF NOT EXISTS automation_logs_step ON automation_logs (run_id, step) WHERE run_id IS NOT NULL;
ALTER TABLE customer_tag_assignments ADD COLUMN IF NOT EXISTS created_at timestamptz;
ALTER TABLE customer_tag_assignments ALTER COLUMN created_at SET DEFAULT now();
SQL);

        if (!Schema::hasTable('team_tasks')) {
            DB::unprepared(<<<'SQL'
CREATE TABLE team_tasks (
    id                 uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    tenant_id          uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    customer_id        uuid REFERENCES customers(id) ON DELETE CASCADE,
    run_id             uuid REFERENCES automation_runs(id) ON DELETE SET NULL,
    automation_rule_id uuid REFERENCES automation_rules(id) ON DELETE SET NULL,
    title              varchar(160) NOT NULL,
    assigned_to        uuid REFERENCES users(id) ON DELETE SET NULL,
    due_at             timestamptz,
    done_at            timestamptz,
    done_by            uuid REFERENCES users(id) ON DELETE SET NULL,
    created_at         timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX team_tasks_open ON team_tasks (tenant_id, assigned_to, due_at) WHERE done_at IS NULL;
CREATE INDEX team_tasks_customer ON team_tasks (customer_id)
SQL);
        }

        Rls::protect('automation_runs');
        Rls::protect('team_tasks');
    }

    public function down(): void
    {
        Schema::dropIfExists('team_tasks');
        DB::unprepared(<<<'SQL'
ALTER TABLE customer_tag_assignments DROP COLUMN IF EXISTS created_at;
DROP INDEX IF EXISTS automation_logs_step;
ALTER TABLE automation_logs DROP COLUMN IF EXISTS run_id, DROP COLUMN IF EXISTS step, DROP COLUMN IF EXISTS is_notice, DROP COLUMN IF EXISTS opened_at;
SQL);
        Schema::dropIfExists('automation_runs');
        Rls::bypass(fn () => DB::table('automation_rules')->where('is_custom', true)->delete());
        DB::unprepared(<<<'SQL'
DROP INDEX IF EXISTS automation_rules_tenant_trigger_unique;
CREATE UNIQUE INDEX automation_rules_tenant_trigger_unique ON automation_rules (tenant_id, trigger_event);
ALTER TABLE automation_rules DROP COLUMN IF EXISTS steps, DROP COLUMN IF EXISTS version, DROP COLUMN IF EXISTS is_custom, DROP COLUMN IF EXISTS replaces, DROP COLUMN IF EXISTS deleted_at;
SQL);
    }
};
