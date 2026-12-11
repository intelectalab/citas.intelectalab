<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql' || !Schema::hasTable('appointments')) {
            return;
        }

        if (!Schema::hasColumn('appointments', 'buffer_guard')) {
            DB::statement('ALTER TABLE appointments ADD COLUMN buffer_guard boolean NOT NULL DEFAULT false');
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION appointments_buffer_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                own_before integer;
                own_after integer;
                clash text;
            BEGIN
                IF NOT NEW.buffer_guard OR NEW.professional_id IS NULL OR NEW.status IN ('cancelled', 'no_show') THEN
                    RETURN NEW;
                END IF;

                IF TG_OP = 'UPDATE'
                    AND NEW.starts_at = OLD.starts_at
                    AND NEW.ends_at = OLD.ends_at
                    AND NEW.professional_id IS NOT DISTINCT FROM OLD.professional_id
                    AND NEW.service_id IS NOT DISTINCT FROM OLD.service_id
                    AND OLD.status NOT IN ('cancelled', 'no_show') THEN
                    RETURN NEW;
                END IF;

                PERFORM pg_advisory_xact_lock(hashtext('appointments:' || NEW.tenant_id::text));

                SELECT coalesce(buffer_before_minutes, 0), coalesce(buffer_after_minutes, 0)
                    INTO own_before, own_after
                    FROM services WHERE id = NEW.service_id;

                own_before := coalesce(own_before, 0);
                own_after := coalesce(own_after, 0);

                SELECT o.code INTO clash
                    FROM appointments o
                    LEFT JOIN services s ON s.id = o.service_id
                    WHERE o.tenant_id = NEW.tenant_id
                        AND o.professional_id = NEW.professional_id
                        AND o.id <> NEW.id
                        AND o.status NOT IN ('cancelled', 'no_show')
                        AND o.starts_at < NEW.ends_at + make_interval(mins => own_after + coalesce(s.buffer_before_minutes, 0))
                        AND (CASE
                                WHEN o.status = 'completed' AND o.completed_at > o.starts_at AND o.completed_at < o.ends_at
                                    THEN least(date_trunc('minute', o.completed_at) + interval '1 minute', o.ends_at)
                                ELSE o.ends_at
                            END) + make_interval(mins => own_before + coalesce(s.buffer_after_minutes, 0)) > NEW.starts_at
                    LIMIT 1;

                IF clash IS NOT NULL THEN
                    RAISE EXCEPTION 'appointments_buffer_overlap: %', clash USING ERRCODE = '23P01';
                END IF;

                RETURN NEW;
            END
            $$;
        SQL);

        DB::statement('DROP TRIGGER IF EXISTS appointments_buffer_guard ON appointments');
        DB::statement('CREATE TRIGGER appointments_buffer_guard BEFORE INSERT OR UPDATE ON appointments FOR EACH ROW EXECUTE FUNCTION appointments_buffer_guard()');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP TRIGGER IF EXISTS appointments_buffer_guard ON appointments');
        DB::statement('DROP FUNCTION IF EXISTS appointments_buffer_guard()');

        if (Schema::hasColumn('appointments', 'buffer_guard')) {
            DB::statement('ALTER TABLE appointments DROP COLUMN buffer_guard');
        }
    }
};
