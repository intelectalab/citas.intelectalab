<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP TABLE IF EXISTS public.medical_records');
    }

    public function down(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.medical_records (
                id uuid DEFAULT gen_random_uuid() NOT NULL PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES public.tenants(id) ON DELETE CASCADE,
                customer_id uuid NOT NULL REFERENCES public.customers(id) ON DELETE CASCADE,
                appointment_id uuid REFERENCES public.appointments(id) ON DELETE SET NULL,
                professional_id uuid NOT NULL REFERENCES public.professionals(id) ON DELETE RESTRICT,
                subjective text,
                objective text,
                assessment text,
                plan text,
                created_at timestamp with time zone DEFAULT now() NOT NULL,
                updated_at timestamp with time zone DEFAULT now() NOT NULL
            )
        SQL);
        DB::statement('CREATE INDEX IF NOT EXISTS idx_medical_records_customer ON public.medical_records USING btree (tenant_id, customer_id)');
    }
};
