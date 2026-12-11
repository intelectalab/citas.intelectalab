<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('saas_plans')) {
            return;
        }

        foreach (DB::table('saas_plans')->get(['id', 'limits']) as $plan) {
            $limits = is_string($plan->limits) ? (json_decode($plan->limits, true) ?: []) : (array) ($plan->limits ?? []);

            if (array_key_exists('sms_month', $limits)) {
                continue;
            }

            $limits['sms_month'] = 0;
            DB::table('saas_plans')->where('id', $plan->id)->update(['limits' => json_encode($limits)]);
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('saas_plans')) {
            return;
        }

        foreach (DB::table('saas_plans')->get(['id', 'limits']) as $plan) {
            $limits = is_string($plan->limits) ? (json_decode($plan->limits, true) ?: []) : (array) ($plan->limits ?? []);

            if (($limits['sms_month'] ?? null) === 0) {
                unset($limits['sms_month']);
                DB::table('saas_plans')->where('id', $plan->id)->update(['limits' => json_encode($limits)]);
            }
        }
    }
};
