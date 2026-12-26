<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('services', 'rest_start_minutes')) {
            Schema::table('services', function (Blueprint $table) {
                $table->integer('rest_start_minutes')->default(0);
                $table->integer('rest_minutes')->default(0);
            });
        }

        if (!Schema::hasColumn('appointments', 'rest_starts_at')) {
            Schema::table('appointments', function (Blueprint $table) {
                $table->timestampTz('rest_starts_at')->nullable();
                $table->timestampTz('rest_ends_at')->nullable();
            });
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.appointment_busy(starts timestamptz, ends timestamptz, rest_starts timestamptz, rest_ends timestamptz)
            RETURNS tstzmultirange LANGUAGE sql IMMUTABLE PARALLEL SAFE AS $f$
                SELECT CASE
                    WHEN rest_starts IS NULL OR rest_ends IS NULL OR rest_starts <= starts OR rest_ends >= ends OR rest_starts >= rest_ends
                        THEN pg_catalog.tstzmultirange(pg_catalog.tstzrange(starts, ends, '[)'))
                    ELSE pg_catalog.tstzmultirange(pg_catalog.tstzrange(starts, rest_starts, '[)'), pg_catalog.tstzrange(rest_ends, ends, '[)'))
                END
            $f$;

            CREATE OR REPLACE FUNCTION public.appointments_a_rest() RETURNS trigger LANGUAGE plpgsql AS $f$
            DECLARE
                rest_from integer;
                rest_length integer;
            BEGIN
                IF TG_OP = 'INSERT' AND NEW.rest_starts_at IS NOT NULL AND NEW.rest_ends_at IS NOT NULL THEN
                    RETURN NEW;
                END IF;

                IF TG_OP = 'UPDATE'
                    AND NEW.starts_at = OLD.starts_at
                    AND NEW.ends_at = OLD.ends_at
                    AND NEW.service_id IS NOT DISTINCT FROM OLD.service_id THEN
                    RETURN NEW;
                END IF;

                IF TG_OP = 'UPDATE' AND NEW.rest_starts_at IS NOT NULL AND NEW.rest_ends_at IS NOT NULL
                    AND NEW.rest_starts_at IS DISTINCT FROM OLD.rest_starts_at THEN
                    RETURN NEW;
                END IF;

                SELECT rest_start_minutes, rest_minutes INTO rest_from, rest_length
                    FROM public.services WHERE id = NEW.service_id;

                IF coalesce(rest_from, 0) > 0 AND coalesce(rest_length, 0) > 0
                    AND NEW.starts_at + make_interval(mins => rest_from + rest_length) < NEW.ends_at THEN
                    NEW.rest_starts_at := NEW.starts_at + make_interval(mins => rest_from);
                    NEW.rest_ends_at := NEW.starts_at + make_interval(mins => rest_from + rest_length);
                ELSE
                    NEW.rest_starts_at := NULL;
                    NEW.rest_ends_at := NULL;
                END IF;

                RETURN NEW;
            END
            $f$;

            DROP TRIGGER IF EXISTS appointments_a_rest ON public.appointments;
            CREATE TRIGGER appointments_a_rest BEFORE INSERT OR UPDATE ON public.appointments
                FOR EACH ROW EXECUTE FUNCTION public.appointments_a_rest();

            ALTER TABLE public.appointments DROP CONSTRAINT IF EXISTS appointments_no_overlap;
            ALTER TABLE public.appointments ADD CONSTRAINT appointments_no_overlap EXCLUDE USING gist (
                professional_id WITH =,
                public.appointment_busy(starts_at, ends_at, rest_starts_at, rest_ends_at) WITH &&
            ) WHERE (status NOT IN ('cancelled', 'no_show'));
        SQL);

        DB::unprepared($this->guard(<<<'SQL'
                        AND public.appointment_busy(
                                o.starts_at - make_interval(mins => coalesce(s.buffer_before_minutes, 0)),
                                o.ends_at + make_interval(mins => coalesce(s.buffer_after_minutes, 0)),
                                o.rest_starts_at, o.rest_ends_at)
                            && public.appointment_busy(
                                NEW.starts_at - make_interval(mins => own_before),
                                NEW.ends_at + make_interval(mins => own_after),
                                NEW.rest_starts_at, NEW.rest_ends_at)
        SQL));
    }

    public function down(): void
    {
        $inside = DB::table('appointments as a')
            ->join('appointments as b', fn ($join) => $join->on('b.professional_id', '=', 'a.professional_id')->on('b.id', '<>', 'a.id'))
            ->whereNotNull('a.rest_starts_at')
            ->whereNotIn('a.status', ['cancelled', 'no_show'])
            ->whereNotIn('b.status', ['cancelled', 'no_show'])
            ->whereRaw("tstzrange(a.starts_at, a.ends_at, '[)') && tstzrange(b.starts_at, b.ends_at, '[)')")
            ->distinct()
            ->pluck('b.code');

        if ($inside->isNotEmpty()) {
            throw new RuntimeException('No se puede quitar el tiempo de reposo: hay citas agendadas dentro del reposo de otra. Muévelas o cancélalas primero: ' . $inside->take(20)->implode(', ') . '.');
        }

        DB::unprepared($this->guard(''));

        DB::unprepared(<<<'SQL'
            ALTER TABLE public.appointments DROP CONSTRAINT IF EXISTS appointments_no_overlap;
            ALTER TABLE public.appointments ADD CONSTRAINT appointments_no_overlap EXCLUDE USING gist (
                professional_id WITH =,
                tstzrange(starts_at, ends_at, '[)') WITH &&
            ) WHERE (status NOT IN ('cancelled', 'no_show'));

            DROP TRIGGER IF EXISTS appointments_a_rest ON public.appointments;
            DROP FUNCTION IF EXISTS public.appointments_a_rest();
            DROP FUNCTION IF EXISTS public.appointment_busy(timestamptz, timestamptz, timestamptz, timestamptz);
        SQL);

        Schema::table('appointments', fn (Blueprint $table) => $table->dropColumn(['rest_starts_at', 'rest_ends_at']));
        Schema::table('services', fn (Blueprint $table) => $table->dropColumn(['rest_start_minutes', 'rest_minutes']));
    }

    private function guard(string $extra): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION public.appointments_buffer_guard() RETURNS trigger LANGUAGE plpgsql AS \$\$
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
            {$extra}
                    LIMIT 1;

                IF clash IS NOT NULL THEN
                    RAISE EXCEPTION 'appointments_buffer_overlap: %', clash USING ERRCODE = '23P01';
                END IF;

                RETURN NEW;
            END
            \$\$;
        SQL;
    }
};
