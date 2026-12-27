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
        Schema::table('surveys', function (Blueprint $table) {
            $table->timestampTz('platform_hidden_at')->nullable();
            $table->string('platform_hidden_reason', 300)->nullable();
            $table->timestampTz('platform_photo_hidden_at')->nullable();
            $table->string('platform_photo_hidden_reason', 300)->nullable();
        });

        Rls::bypass(fn () => DB::statement(<<<'SQL'
            UPDATE surveys s
            SET platform_hidden_at = r.hidden_at, platform_hidden_reason = r.hidden_reason,
                platform_photo_hidden_at = r.photo_hidden_at, platform_photo_hidden_reason = r.photo_hidden_reason
            FROM marketplace_reviews r
            WHERE r.survey_ref = s.id AND (r.hidden_at IS NOT NULL OR r.photo_hidden_at IS NOT NULL)
        SQL));

        DB::statement("CREATE INDEX surveys_public_reviews ON surveys (tenant_id, answered_at DESC) WHERE status = 'answered' AND publish_consent AND platform_hidden_at IS NULL");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS surveys_public_reviews');

        Schema::table('surveys', fn (Blueprint $table) => $table->dropColumn(['platform_hidden_at', 'platform_hidden_reason', 'platform_photo_hidden_at', 'platform_photo_hidden_reason']));
    }
};
