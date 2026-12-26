<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLES = ['web_lead_tasks', 'web_lead_proposals'];

    public function up(): void
    {
        DB::statement('ALTER TABLE web_leads DROP CONSTRAINT IF EXISTS web_leads_stage_check');
        DB::statement("ALTER TABLE web_leads
            ADD CONSTRAINT web_leads_stage_check CHECK (stage IN ('new', 'contacted', 'demo', 'trial', 'paid', 'lost')),
            ADD COLUMN owner_id uuid REFERENCES users(id) ON DELETE SET NULL,
            ADD COLUMN plan_id uuid REFERENCES saas_plans(id) ON DELETE SET NULL,
            ADD COLUMN monthly_value numeric(12,2) CHECK (monthly_value >= 0),
            ADD COLUMN demo_at timestamptz,
            ADD COLUMN demo_preferred_on date,
            ADD COLUMN demo_preferred_slot varchar(10) CHECK (demo_preferred_slot IN ('morning', 'noon', 'afternoon')),
            ADD COLUMN stage_since timestamptz NOT NULL DEFAULT now()");
        DB::statement('UPDATE web_leads SET stage_since = updated_at');
        DB::statement('CREATE INDEX web_leads_owner_id_index ON web_leads (owner_id)');

        DB::statement("ALTER TABLE web_lead_events ADD COLUMN meta jsonb NOT NULL DEFAULT '{}', ALTER COLUMN created_at TYPE timestamptz(6)");

        DB::statement('CREATE TABLE web_lead_tasks (
            id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
            lead_id uuid NOT NULL REFERENCES web_leads(id) ON DELETE CASCADE,
            title varchar(80) NOT NULL,
            due_at timestamptz NOT NULL,
            owner_id uuid REFERENCES users(id) ON DELETE SET NULL,
            done_at timestamptz,
            done_by uuid REFERENCES users(id) ON DELETE SET NULL,
            created_by uuid REFERENCES users(id) ON DELETE SET NULL,
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now()
        )');
        DB::statement('CREATE INDEX web_lead_tasks_open ON web_lead_tasks (due_at) WHERE done_at IS NULL');
        DB::statement('CREATE INDEX web_lead_tasks_lead ON web_lead_tasks (lead_id)');

        DB::statement("CREATE TABLE web_lead_proposals (
            id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
            lead_id uuid NOT NULL REFERENCES web_leads(id) ON DELETE CASCADE,
            plan_id uuid NOT NULL REFERENCES saas_plans(id),
            cycle varchar(10) NOT NULL CHECK (cycle IN ('monthly', 'yearly')),
            coupon_id uuid REFERENCES saas_coupons(id) ON DELETE SET NULL,
            amount numeric(12,2) NOT NULL CHECK (amount >= 0),
            currency char(3) NOT NULL,
            token_hash varchar(64) NOT NULL UNIQUE,
            channel varchar(10) NOT NULL CHECK (channel IN ('whatsapp', 'email', 'link')),
            expires_at timestamptz NOT NULL,
            seen_at timestamptz,
            used_at timestamptz,
            created_by uuid REFERENCES users(id) ON DELETE SET NULL,
            created_at timestamptz NOT NULL DEFAULT now()
        )");
        DB::statement('CREATE INDEX web_lead_proposals_lead ON web_lead_proposals (lead_id, created_at DESC)');

        foreach (self::TABLES as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY platform_only ON {$table} USING (app_rls_bypass()) WITH CHECK (app_rls_bypass())");
        }

        DB::table('platform_settings')->insertOrIgnore([
            'key'        => 'crm.settings',
            'value'      => json_encode(['plan_min' => 299]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('platform_settings')->whereIn('key', ['crm.settings', 'crm.demo_recipients'])->delete();

        DB::statement('DROP TABLE IF EXISTS web_lead_proposals');
        DB::statement('DROP TABLE IF EXISTS web_lead_tasks');

        DB::table('web_lead_events')->whereIn('kind', ['whatsapp', 'email', 'call', 'task', 'proposal'])->delete();
        DB::statement('ALTER TABLE web_lead_events DROP COLUMN IF EXISTS meta, ALTER COLUMN created_at TYPE timestamptz(0)');

        DB::table('web_leads')->where('stage', 'demo')->update(['stage' => 'contacted']);
        DB::statement('ALTER TABLE web_leads DROP CONSTRAINT IF EXISTS web_leads_stage_check');
        DB::statement('DROP INDEX IF EXISTS web_leads_owner_id_index');
        DB::statement("ALTER TABLE web_leads
            DROP COLUMN IF EXISTS owner_id,
            DROP COLUMN IF EXISTS plan_id,
            DROP COLUMN IF EXISTS monthly_value,
            DROP COLUMN IF EXISTS demo_at,
            DROP COLUMN IF EXISTS demo_preferred_on,
            DROP COLUMN IF EXISTS demo_preferred_slot,
            DROP COLUMN IF EXISTS stage_since,
            ADD CONSTRAINT web_leads_stage_check CHECK (stage IN ('new', 'contacted', 'trial', 'paid', 'lost'))");
    }
};
