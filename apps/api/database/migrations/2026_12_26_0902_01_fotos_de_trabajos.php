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
CREATE TABLE work_photos (
    id              uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    tenant_id       uuid         NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    professional_id uuid         NOT NULL REFERENCES professionals(id) ON DELETE CASCADE,
    service_id      uuid         REFERENCES services(id) ON DELETE SET NULL,
    customer_id     uuid         REFERENCES customers(id) ON DELETE SET NULL,
    before_path     varchar(255),
    after_path      varchar(255) NOT NULL,
    caption         varchar(160),
    consent         boolean      NOT NULL DEFAULT false,
    consent_at      timestamptz,
    consent_by      uuid,
    published       boolean      NOT NULL DEFAULT false,
    created_by      uuid,
    created_at      timestamptz,
    updated_at      timestamptz,
    CONSTRAINT work_photos_needs_consent CHECK (NOT published OR (consent AND consent_at IS NOT NULL))
);
CREATE INDEX work_photos_public   ON work_photos (tenant_id, published, professional_id);
CREATE INDEX work_photos_customer ON work_photos (tenant_id, customer_id);
SQL);

        Rls::protect('work_photos');
    }

    public function down(): void
    {
        Schema::dropIfExists('work_photos');
    }
};
