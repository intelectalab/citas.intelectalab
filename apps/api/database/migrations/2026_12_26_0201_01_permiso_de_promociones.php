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
        Schema::table('customer_consent_events', function (Blueprint $table) {
            $table->string('text_version', 40)->nullable();
            $table->string('text_shown', 600)->nullable();
        });

        Rls::bypass(function () {
            DB::statement(<<<'SQL'
                WITH copied AS (
                    INSERT INTO customer_consents (tenant_id, customer_id, channel, granted, source, granted_at)
                    SELECT w.tenant_id, w.customer_id, 'marketing', true, 'previous_whatsapp', w.granted_at
                    FROM customer_consents w
                    WHERE w.channel = 'whatsapp' AND w.granted AND w.source IN ('staff', 'portal')
                      AND NOT EXISTS (SELECT 1 FROM customer_consents e WHERE e.customer_id = w.customer_id AND e.channel = 'email' AND NOT e.granted AND e.source = 'unsubscribe')
                    ON CONFLICT (customer_id, channel) DO NOTHING
                    RETURNING tenant_id, customer_id
                )
                INSERT INTO customer_consent_events (tenant_id, customer_id, channel, granted, source)
                SELECT tenant_id, customer_id, 'marketing', true, 'previous_whatsapp' FROM copied
            SQL);
        });
    }

    public function down(): void
    {
        Rls::bypass(function () {
            DB::table('customer_consents')->where('channel', 'marketing')->where('source', 'previous_whatsapp')->delete();
            DB::table('customer_consent_events')->where('channel', 'marketing')->where('source', 'previous_whatsapp')->delete();
        });

        Schema::table('customer_consent_events', function (Blueprint $table) {
            $table->dropColumn(['text_version', 'text_shown']);
        });
    }
};
