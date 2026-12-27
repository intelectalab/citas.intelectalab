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
CREATE TABLE push_subscriptions (
    id            uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    tenant_id     uuid         NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    user_id       uuid         NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    endpoint      text         NOT NULL,
    endpoint_hash varchar(64)  NOT NULL UNIQUE,
    p256dh        varchar(120) NOT NULL,
    auth          varchar(40)  NOT NULL,
    device        varchar(120),
    created_at    timestamptz,
    updated_at    timestamptz
);
CREATE INDEX push_subscriptions_user ON push_subscriptions (tenant_id, user_id);
SQL);

        Rls::protect('push_subscriptions');
    }

    public function down(): void
    {
        Schema::dropIfExists('push_subscriptions');
        DB::table('platform_integrations')->where('kind', 'push')->delete();
    }
};
