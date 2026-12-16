--
-- PostgreSQL database dump
--

\restrict ikcep1hh6fJdNFKpz0Nc6aD67fNVdCDogHiTr6pWbetN7Q6JqSiyO36d9Z8Q31p

-- Dumped from database version 17.11
-- Dumped by pg_dump version 17.11

SET statement_timeout = 0;
SET lock_timeout = 0;
SET idle_in_transaction_session_timeout = 0;
SET client_encoding = 'UTF8';
SET standard_conforming_strings = on;
SELECT pg_catalog.set_config('search_path', '', false);
SET check_function_bodies = false;
SET xmloption = content;
SET client_min_messages = warning;
SET row_security = off;

--
-- Name: btree_gist; Type: EXTENSION; Schema: -; Owner: -
--

CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public;


--
-- Name: EXTENSION btree_gist; Type: COMMENT; Schema: -; Owner: -
--

COMMENT ON EXTENSION btree_gist IS 'support for indexing common datatypes in GiST';


--
-- Name: citext; Type: EXTENSION; Schema: -; Owner: -
--

CREATE EXTENSION IF NOT EXISTS citext WITH SCHEMA public;


--
-- Name: EXTENSION citext; Type: COMMENT; Schema: -; Owner: -
--

COMMENT ON EXTENSION citext IS 'data type for case-insensitive character strings';


--
-- Name: pgcrypto; Type: EXTENSION; Schema: -; Owner: -
--

CREATE EXTENSION IF NOT EXISTS pgcrypto WITH SCHEMA public;


--
-- Name: EXTENSION pgcrypto; Type: COMMENT; Schema: -; Owner: -
--

COMMENT ON EXTENSION pgcrypto IS 'cryptographic functions';


--
-- Name: app_rls_bypass(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.app_rls_bypass() RETURNS boolean
    LANGUAGE sql STABLE
    AS $$ SELECT coalesce(current_setting('app.bypass', true), '') = 'on' $$;


--
-- Name: app_rls_protect(text, boolean); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.app_rls_protect(target text, shared boolean DEFAULT false) RETURNS void
    LANGUAGE plpgsql
    AS $$
BEGIN
    EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', target);
    EXECUTE format('ALTER TABLE %I FORCE ROW LEVEL SECURITY', target);
    EXECUTE format('DROP POLICY IF EXISTS tenant_isolation ON %I', target);

    IF shared THEN
        EXECUTE format('CREATE POLICY tenant_isolation ON %I USING (app_rls_bypass() OR tenant_id IS NULL OR tenant_id = app_tenant_id()) WITH CHECK (app_rls_bypass() OR tenant_id = app_tenant_id())', target);
    ELSE
        EXECUTE format('CREATE POLICY tenant_isolation ON %I USING (app_rls_bypass() OR tenant_id = app_tenant_id()) WITH CHECK (app_rls_bypass() OR tenant_id = app_tenant_id())', target);
    END IF;
END
$$;


--
-- Name: app_rls_protect_all(text[]); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.app_rls_protect_all(shared text[] DEFAULT '{}'::text[]) RETURNS integer
    LANGUAGE plpgsql
    AS $$
DECLARE
    item record;
    total integer := 0;
BEGIN
    FOR item IN
        SELECT c.table_name
        FROM information_schema.columns c
        JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name
        WHERE c.table_schema = current_schema() AND c.column_name = 'tenant_id' AND t.table_type = 'BASE TABLE'
    LOOP
        PERFORM app_rls_protect(item.table_name, item.table_name = ANY(shared));
        total := total + 1;
    END LOOP;

    RETURN total;
END
$$;


--
-- Name: app_tenant_id(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.app_tenant_id() RETURNS uuid
    LANGUAGE sql STABLE
    AS $$ SELECT NULLIF(current_setting('app.tenant_id', true), '')::uuid $$;


--
-- Name: appointments_buffer_guard(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.appointments_buffer_guard() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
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


--
-- Name: audit_events_inalterable(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.audit_events_inalterable() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    RAISE EXCEPTION 'Los registros de auditoría no se pueden modificar ni borrar.'
        USING ERRCODE = 'insufficient_privilege';
END;
$$;


--
-- Name: complaints_keep_original(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.complaints_keep_original() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    IF NEW.tenant_id IS DISTINCT FROM OLD.tenant_id OR NEW.code IS DISTINCT FROM OLD.code OR NEW.kind IS DISTINCT FROM OLD.kind
        OR NEW.consumer IS DISTINCT FROM OLD.consumer OR NEW.guardian IS DISTINCT FROM OLD.guardian
        OR NEW.good_type IS DISTINCT FROM OLD.good_type OR NEW.good_description IS DISTINCT FROM OLD.good_description
        OR NEW.amount IS DISTINCT FROM OLD.amount OR NEW.detail IS DISTINCT FROM OLD.detail OR NEW.request IS DISTINCT FROM OLD.request
        OR NEW.company IS DISTINCT FROM OLD.company OR NEW.due_on IS DISTINCT FROM OLD.due_on OR NEW.created_at IS DISTINCT FROM OLD.created_at
        OR (OLD.status = 'answered' AND NEW.response IS DISTINCT FROM OLD.response) THEN
        RAISE EXCEPTION 'Un reclamo enviado no se puede cambiar.';
    END IF;
    RETURN NEW;
END;
$$;


--
-- Name: platform_audit_logs_inalterable(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.platform_audit_logs_inalterable() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    RAISE EXCEPTION 'La bitácora de la plataforma no se puede modificar ni borrar.'
        USING ERRCODE = 'insufficient_privilege';
END;
$$;


SET default_tablespace = '';

SET default_table_access_method = heap;

--
-- Name: account_tokens; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.account_tokens (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    kind character varying(20) NOT NULL,
    account_type character varying(10) NOT NULL,
    account_id uuid NOT NULL,
    token_hash character varying(64) NOT NULL,
    attempts smallint DEFAULT '0'::smallint NOT NULL,
    expires_at timestamp(0) with time zone NOT NULL,
    used_at timestamp(0) with time zone,
    sent_at timestamp(0) with time zone,
    ip character varying(45),
    user_agent character varying(255),
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT account_tokens_account_type_check CHECK (((account_type)::text = ANY (ARRAY[('user'::character varying)::text, ('customer'::character varying)::text]))),
    CONSTRAINT account_tokens_kind_check CHECK (((kind)::text = ANY ((ARRAY['reset'::character varying, 'invite'::character varying, 'login_code'::character varying, 'trusted_device'::character varying, 'email_change'::character varying, 'login_lock'::character varying])::text[])))
);


--
-- Name: api_keys; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.api_keys (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    name character varying(120) NOT NULL,
    prefix character varying(20) NOT NULL,
    key_hash character(64) NOT NULL,
    scopes jsonb DEFAULT '{}'::jsonb NOT NULL,
    created_by uuid,
    last_used_at timestamp(0) with time zone,
    last_used_ip character varying(45),
    revoked_at timestamp(0) with time zone,
    revoked_by uuid,
    created_at timestamp(0) with time zone,
    updated_at timestamp(0) with time zone
);

ALTER TABLE ONLY public.api_keys FORCE ROW LEVEL SECURITY;


--
-- Name: appointment_series; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.appointment_series (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    customer_id uuid NOT NULL,
    service_id uuid NOT NULL,
    professional_id uuid NOT NULL,
    branch_id uuid NOT NULL,
    frequency character varying(20) NOT NULL,
    every integer DEFAULT 1 NOT NULL,
    first_date date NOT NULL,
    time_local character varying(5) NOT NULL,
    until_date date,
    occurrences integer,
    created_count integer DEFAULT 0 NOT NULL,
    skipped jsonb DEFAULT '[]'::jsonb NOT NULL,
    created_by uuid,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT appointment_series_end_check CHECK (((until_date IS NOT NULL) OR (occurrences IS NOT NULL))),
    CONSTRAINT appointment_series_every_check CHECK (((every >= 1) AND (every <= 90))),
    CONSTRAINT appointment_series_frequency_check CHECK (((frequency)::text = ANY (ARRAY[('weekly'::character varying)::text, ('days'::character varying)::text, ('monthly'::character varying)::text])))
);

ALTER TABLE ONLY public.appointment_series FORCE ROW LEVEL SECURITY;


--
-- Name: appointment_status_history; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.appointment_status_history (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    appointment_id uuid NOT NULL,
    from_status character varying(20),
    to_status character varying(20) NOT NULL,
    reason character varying(255),
    actor_user_id uuid,
    actor_customer_id uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL
);

ALTER TABLE ONLY public.appointment_status_history FORCE ROW LEVEL SECURITY;


--
-- Name: appointments; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.appointments (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    code character varying(20) NOT NULL,
    branch_id uuid NOT NULL,
    room_id uuid,
    customer_id uuid NOT NULL,
    customer_dependent_id uuid,
    service_id uuid NOT NULL,
    professional_id uuid NOT NULL,
    starts_at timestamp with time zone NOT NULL,
    ends_at timestamp with time zone NOT NULL,
    status character varying(20) DEFAULT 'pending'::character varying NOT NULL,
    source character varying(30) DEFAULT 'staff'::character varying NOT NULL,
    price numeric(14,2) DEFAULT 0 NOT NULL,
    notes text,
    reschedule_count integer DEFAULT 0 NOT NULL,
    override_reason character varying(255),
    cancel_reason character varying(255),
    cancelled_by character varying(20),
    confirmed_at timestamp with time zone,
    checked_in_at timestamp with time zone,
    started_at timestamp with time zone,
    completed_at timestamp with time zone,
    cancelled_at timestamp with time zone,
    created_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    currency character(3) DEFAULT 'PEN'::bpchar NOT NULL,
    customer_package_id uuid,
    video_url character varying(500),
    series_id uuid,
    series_number integer,
    channel character varying(30),
    buffer_guard boolean DEFAULT false NOT NULL,
    new_customer boolean,
    CONSTRAINT appointments_check CHECK ((ends_at > starts_at)),
    CONSTRAINT appointments_price_check CHECK ((price >= (0)::numeric)),
    CONSTRAINT appointments_status_check CHECK (((status)::text = ANY (ARRAY[('pending'::character varying)::text, ('confirmed'::character varying)::text, ('checked_in'::character varying)::text, ('in_progress'::character varying)::text, ('completed'::character varying)::text, ('cancelled'::character varying)::text, ('no_show'::character varying)::text])))
);

ALTER TABLE ONLY public.appointments FORCE ROW LEVEL SECURITY;


--
-- Name: assistant_logs; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.assistant_logs (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    conversation_id uuid NOT NULL,
    inbound_id uuid,
    reply_id uuid,
    provider character varying(40) NOT NULL,
    action character varying(20) NOT NULL,
    question text,
    reply text,
    reason character varying(255),
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT assistant_logs_action_check CHECK (((action)::text = ANY (ARRAY[('reply'::character varying)::text, ('handoff'::character varying)::text, ('blocked'::character varying)::text, ('booking'::character varying)::text, ('acted'::character varying)::text, ('none'::character varying)::text, ('error'::character varying)::text])))
);

ALTER TABLE ONLY public.assistant_logs FORCE ROW LEVEL SECURITY;


--
-- Name: audit_events; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.audit_events (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid,
    actor_user_id uuid,
    action character varying(100) NOT NULL,
    entity_type character varying(100),
    entity_id uuid,
    ip_address inet,
    user_agent text,
    before_data jsonb,
    after_data jsonb,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    actor_type character varying(20),
    actor_customer_id uuid,
    actor_name character varying(150),
    impersonator_user_id uuid,
    branch_id uuid,
    entity_label character varying(200)
);

ALTER TABLE ONLY public.audit_events FORCE ROW LEVEL SECURITY;


--
-- Name: automation_logs; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.automation_logs (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    automation_rule_id uuid NOT NULL,
    customer_id uuid,
    appointment_id uuid,
    result character varying(30) NOT NULL,
    reason character varying(255),
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    message_id uuid,
    CONSTRAINT automation_logs_result_check CHECK (((result)::text = ANY (ARRAY[('sent'::character varying)::text, ('skipped'::character varying)::text, ('failed'::character varying)::text])))
);

ALTER TABLE ONLY public.automation_logs FORCE ROW LEVEL SECURITY;


--
-- Name: automation_rules; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.automation_rules (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    name character varying(150) NOT NULL,
    trigger_event character varying(60) NOT NULL,
    conditions jsonb DEFAULT '{}'::jsonb NOT NULL,
    channel character varying(30) NOT NULL,
    marketing_template_id uuid,
    delay_minutes integer DEFAULT 0 NOT NULL,
    is_active boolean DEFAULT true NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    subject character varying(200),
    body text,
    coupon_id uuid,
    send_time time without time zone,
    repeat_days integer DEFAULT 0 NOT NULL,
    enabled_at timestamp with time zone,
    updated_by uuid,
    CONSTRAINT automation_rules_channel_check CHECK (((channel)::text = ANY (ARRAY[('whatsapp'::character varying)::text, ('email'::character varying)::text, ('sms'::character varying)::text, ('both'::character varying)::text]))),
    CONSTRAINT automation_rules_delay_minutes_check CHECK ((delay_minutes >= 0))
);

ALTER TABLE ONLY public.automation_rules FORCE ROW LEVEL SECURITY;


--
-- Name: availability_blocks; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.availability_blocks (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    branch_id uuid,
    professional_id uuid,
    starts_at timestamp with time zone NOT NULL,
    ends_at timestamp with time zone NOT NULL,
    reason character varying(255),
    kind character varying(20) DEFAULT 'other'::character varying NOT NULL,
    created_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    series_id uuid,
    repeat_label character varying(120),
    CONSTRAINT availability_blocks_check CHECK ((ends_at > starts_at)),
    CONSTRAINT availability_blocks_kind_check CHECK (((kind)::text = ANY (ARRAY[('vacation'::character varying)::text, ('leave'::character varying)::text, ('closure'::character varying)::text, ('other'::character varying)::text])))
);

ALTER TABLE ONLY public.availability_blocks FORCE ROW LEVEL SECURITY;


--
-- Name: backups; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.backups (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    scope text DEFAULT 'tenant'::text NOT NULL,
    tenant_id uuid,
    kind text NOT NULL,
    status text DEFAULT 'queued'::text NOT NULL,
    path text,
    excel_path text,
    files_path text,
    size_bytes bigint DEFAULT '0'::bigint NOT NULL,
    schema_migrations jsonb DEFAULT '[]'::jsonb NOT NULL,
    created_by uuid,
    error text,
    result jsonb,
    started_at timestamp(0) with time zone,
    finished_at timestamp(0) with time zone,
    expires_at timestamp(0) with time zone,
    restored_at timestamp(0) with time zone,
    offsite_at timestamp(0) with time zone,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT backups_kind_check CHECK ((kind = ANY (ARRAY['manual'::text, 'auto'::text, 'pre_restore'::text]))),
    CONSTRAINT backups_scope_check CHECK ((scope = ANY (ARRAY['tenant'::text, 'platform'::text]))),
    CONSTRAINT backups_scope_tenant_check CHECK ((((scope = 'tenant'::text) AND (tenant_id IS NOT NULL)) OR ((scope = 'platform'::text) AND (tenant_id IS NULL)))),
    CONSTRAINT backups_status_check CHECK ((status = ANY (ARRAY['queued'::text, 'running'::text, 'ready'::text, 'failed'::text, 'restoring'::text, 'incompatible'::text])))
);

ALTER TABLE ONLY public.backups FORCE ROW LEVEL SECURITY;


--
-- Name: blog_posts; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.blog_posts (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    slug character varying(80) NOT NULL,
    title character varying(160) NOT NULL,
    excerpt character varying(300),
    body text NOT NULL,
    cover_path character varying(255),
    seo_title character varying(120),
    seo_description character varying(300),
    author character varying(150),
    keyword character varying(80),
    status character varying(20) DEFAULT 'draft'::character varying NOT NULL,
    published_at timestamp(0) with time zone,
    views integer DEFAULT 0 NOT NULL,
    created_by uuid,
    created_at timestamp(0) with time zone,
    updated_at timestamp(0) with time zone
);

ALTER TABLE ONLY public.blog_posts FORCE ROW LEVEL SECURITY;


--
-- Name: branch_hours; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.branch_hours (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    branch_id uuid NOT NULL,
    weekday smallint NOT NULL,
    opens_local time without time zone NOT NULL,
    closes_local time without time zone NOT NULL,
    CONSTRAINT branch_hours_check CHECK ((closes_local > opens_local)),
    CONSTRAINT branch_hours_weekday_check CHECK (((weekday >= 0) AND (weekday <= 6)))
);

ALTER TABLE ONLY public.branch_hours FORCE ROW LEVEL SECURITY;


--
-- Name: branches; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.branches (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    company_id uuid NOT NULL,
    name character varying(150) NOT NULL,
    address character varying(255),
    district character varying(100),
    department character varying(100),
    phone character varying(30),
    timezone character varying(64) DEFAULT 'America/Lima'::character varying NOT NULL,
    status character varying(30) DEFAULT 'active'::character varying NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    invoice_series jsonb DEFAULT '{}'::jsonb NOT NULL,
    is_main boolean DEFAULT false NOT NULL,
    latitude numeric(9,6),
    longitude numeric(9,6)
);

ALTER TABLE ONLY public.branches FORCE ROW LEVEL SECURITY;


--
-- Name: business_type_versions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.business_type_versions (
    id uuid NOT NULL,
    business_type_id uuid NOT NULL,
    number integer NOT NULL,
    reason character varying(30) NOT NULL,
    snapshot jsonb NOT NULL,
    actor_user_id uuid,
    actor_name character varying(150),
    restored_from integer,
    created_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);


--
-- Name: business_types; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.business_types (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    slug character varying(50) NOT NULL,
    name character varying(150) NOT NULL,
    short_name character varying(80) NOT NULL,
    description character varying(500),
    icon character varying(50),
    color character varying(7) DEFAULT '#3C7DC4'::character varying,
    vocabulary jsonb DEFAULT '{}'::jsonb NOT NULL,
    modules_off jsonb DEFAULT '[]'::jsonb NOT NULL,
    default_rules jsonb DEFAULT '{}'::jsonb NOT NULL,
    dependents jsonb DEFAULT '{}'::jsonb NOT NULL,
    template jsonb DEFAULT '{}'::jsonb NOT NULL,
    sort_order integer DEFAULT 0 NOT NULL,
    status character varying(30) DEFAULT 'active'::character varying NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    factory jsonb,
    "group" character varying(60)
);


--
-- Name: cache; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cache (
    key character varying(255) NOT NULL,
    value text NOT NULL,
    expiration integer NOT NULL
);


--
-- Name: cache_locks; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cache_locks (
    key character varying(255) NOT NULL,
    owner character varying(255) NOT NULL,
    expiration integer NOT NULL
);


--
-- Name: calendar_feeds; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.calendar_feeds (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    professional_id uuid,
    branch_id uuid,
    token character varying(64) NOT NULL,
    detail character varying(20) DEFAULT 'service'::character varying NOT NULL,
    last_accessed_at timestamp(0) with time zone,
    created_by uuid,
    created_at timestamp(0) with time zone,
    updated_at timestamp(0) with time zone,
    CONSTRAINT calendar_feeds_detail_check CHECK (((detail)::text = ANY (ARRAY[('service'::character varying)::text, ('first_name'::character varying)::text, ('full'::character varying)::text]))),
    CONSTRAINT calendar_feeds_owner_check CHECK (((professional_id IS NULL) <> (branch_id IS NULL)))
);

ALTER TABLE ONLY public.calendar_feeds FORCE ROW LEVEL SECURITY;


--
-- Name: care_record_addenda; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.care_record_addenda (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    care_record_id uuid NOT NULL,
    author_user_id uuid,
    note text NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL
);

ALTER TABLE ONLY public.care_record_addenda FORCE ROW LEVEL SECURITY;


--
-- Name: care_record_files; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.care_record_files (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    care_record_id uuid NOT NULL,
    file_name character varying(190) NOT NULL,
    mime character varying(100) NOT NULL,
    size bigint NOT NULL,
    path character varying(300) NOT NULL,
    uploaded_by uuid,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    deleted_at timestamp(0) with time zone
);

ALTER TABLE ONLY public.care_record_files FORCE ROW LEVEL SECURITY;


--
-- Name: care_record_reads; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.care_record_reads (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    care_record_id uuid NOT NULL,
    user_id uuid,
    action character varying(20) NOT NULL,
    by_emergency boolean DEFAULT false NOT NULL,
    ip_address character varying(45),
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

ALTER TABLE ONLY public.care_record_reads FORCE ROW LEVEL SECURITY;


--
-- Name: care_records; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.care_records (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    branch_id uuid,
    record_template_id uuid,
    template_snapshot jsonb DEFAULT '[]'::jsonb NOT NULL,
    customer_id uuid NOT NULL,
    customer_dependent_id uuid,
    appointment_id uuid,
    professional_id uuid,
    data text,
    consent_accepted boolean DEFAULT false NOT NULL,
    consent_accepted_at timestamp with time zone,
    signature_url character varying(255),
    is_private boolean DEFAULT false NOT NULL,
    status character varying(30) DEFAULT 'draft'::character varying NOT NULL,
    template_name character varying(150),
    consent_text text,
    require_consent boolean DEFAULT false NOT NULL,
    signed_at timestamp with time zone,
    signed_by uuid,
    locked_at timestamp with time zone,
    created_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    template_version integer,
    shared_with_customer boolean DEFAULT false NOT NULL,
    shared_at timestamp with time zone,
    customer_signature_path character varying(255),
    customer_signed_at timestamp(0) with time zone,
    CONSTRAINT care_records_status_check CHECK (((status)::text = ANY (ARRAY[('draft'::character varying)::text, ('signed'::character varying)::text, ('locked'::character varying)::text])))
);

ALTER TABLE ONLY public.care_records FORCE ROW LEVEL SECURITY;


--
-- Name: cash_movements; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cash_movements (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    cash_session_id uuid NOT NULL,
    type character varying(30) NOT NULL,
    amount numeric(14,2) NOT NULL,
    reference_type character varying(50),
    reference_id uuid,
    description character varying(255),
    created_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT cash_movements_amount_check CHECK ((amount > (0)::numeric)),
    CONSTRAINT cash_movements_type_check CHECK (((type)::text = ANY (ARRAY[('sale'::character varying)::text, ('income'::character varying)::text, ('expense'::character varying)::text, ('withdrawal'::character varying)::text, ('refund'::character varying)::text])))
);

ALTER TABLE ONLY public.cash_movements FORCE ROW LEVEL SECURITY;


--
-- Name: cash_registers; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cash_registers (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    branch_id uuid NOT NULL,
    name character varying(100) NOT NULL,
    status character varying(20) DEFAULT 'active'::character varying NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL
);

ALTER TABLE ONLY public.cash_registers FORCE ROW LEVEL SECURITY;


--
-- Name: cash_sessions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cash_sessions (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    branch_id uuid NOT NULL,
    cash_register_id uuid NOT NULL,
    status character varying(20) DEFAULT 'open'::character varying NOT NULL,
    opened_by uuid NOT NULL,
    closed_by uuid,
    opening_amount numeric(14,2) DEFAULT 0 NOT NULL,
    expected_amount numeric(14,2),
    closing_amount numeric(14,2),
    difference numeric(14,2),
    closing_notes character varying(500),
    opened_at timestamp with time zone DEFAULT now() NOT NULL,
    closed_at timestamp with time zone,
    currency character(3) DEFAULT 'PEN'::bpchar NOT NULL,
    review_status character varying(20),
    reviewed_by uuid,
    reviewed_at timestamp(0) with time zone,
    review_notes character varying(500),
    closing_count jsonb,
    CONSTRAINT cash_sessions_closing_amount_check CHECK ((closing_amount >= (0)::numeric)),
    CONSTRAINT cash_sessions_opening_amount_check CHECK ((opening_amount >= (0)::numeric)),
    CONSTRAINT cash_sessions_review_status_check CHECK (((review_status IS NULL) OR ((review_status)::text = ANY (ARRAY[('pending'::character varying)::text, ('approved'::character varying)::text, ('observed'::character varying)::text])))),
    CONSTRAINT cash_sessions_status_check CHECK (((status)::text = ANY (ARRAY[('open'::character varying)::text, ('closed'::character varying)::text])))
);

ALTER TABLE ONLY public.cash_sessions FORCE ROW LEVEL SECURITY;


--
-- Name: class_enrollments; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.class_enrollments (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    class_session_id uuid NOT NULL,
    customer_id uuid NOT NULL,
    status character varying(20) DEFAULT 'enrolled'::character varying NOT NULL,
    source character varying(20) DEFAULT 'staff'::character varying NOT NULL,
    sale_id uuid,
    customer_package_id uuid,
    package_usage_id uuid,
    paid_with character varying(20),
    notes character varying(255),
    attended_at timestamp with time zone,
    cancelled_at timestamp with time zone,
    promoted_at timestamp with time zone,
    created_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT class_enrollments_paid_check CHECK (((paid_with IS NULL) OR ((paid_with)::text = ANY (ARRAY[('sale'::character varying)::text, ('package'::character varying)::text, ('membership'::character varying)::text])))),
    CONSTRAINT class_enrollments_source_check CHECK (((source)::text = ANY (ARRAY[('staff'::character varying)::text, ('portal'::character varying)::text, ('online'::character varying)::text]))),
    CONSTRAINT class_enrollments_status_check CHECK (((status)::text = ANY (ARRAY[('enrolled'::character varying)::text, ('waitlist'::character varying)::text, ('attended'::character varying)::text, ('no_show'::character varying)::text, ('cancelled'::character varying)::text])))
);

ALTER TABLE ONLY public.class_enrollments FORCE ROW LEVEL SECURITY;


--
-- Name: class_sessions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.class_sessions (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    branch_id uuid NOT NULL,
    service_id uuid NOT NULL,
    professional_id uuid NOT NULL,
    room_id uuid,
    series_id uuid,
    title character varying(150) NOT NULL,
    starts_at timestamp with time zone NOT NULL,
    ends_at timestamp with time zone NOT NULL,
    capacity integer NOT NULL,
    online_booking boolean DEFAULT true NOT NULL,
    status character varying(20) DEFAULT 'scheduled'::character varying NOT NULL,
    notes text,
    cancel_reason character varying(255),
    cancelled_at timestamp with time zone,
    cancelled_by uuid,
    created_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT class_sessions_capacity_check CHECK ((capacity >= 1)),
    CONSTRAINT class_sessions_status_check CHECK (((status)::text = ANY (ARRAY[('scheduled'::character varying)::text, ('cancelled'::character varying)::text]))),
    CONSTRAINT class_sessions_time_check CHECK ((ends_at > starts_at))
);

ALTER TABLE ONLY public.class_sessions FORCE ROW LEVEL SECURITY;


--
-- Name: commission_entries; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.commission_entries (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    branch_id uuid,
    professional_id uuid NOT NULL,
    source character varying(20) NOT NULL,
    sale_id uuid,
    sale_item_id uuid,
    package_usage_id uuid,
    refund_id uuid,
    reverses_id uuid,
    kind character varying(20) DEFAULT 'service'::character varying NOT NULL,
    description character varying(255) NOT NULL,
    quantity numeric(14,4) DEFAULT '1'::numeric NOT NULL,
    base numeric(14,2) DEFAULT '0'::numeric NOT NULL,
    percent numeric(5,2) DEFAULT '0'::numeric NOT NULL,
    fixed numeric(12,2) DEFAULT '0'::numeric NOT NULL,
    rule_id uuid,
    rule_name character varying(150),
    amount numeric(14,2) NOT NULL,
    currency character varying(3) DEFAULT 'PEN'::character varying NOT NULL,
    period character(7) NOT NULL,
    status character varying(20) DEFAULT 'calculated'::character varying NOT NULL,
    earned_at timestamp(0) with time zone NOT NULL,
    approved_at timestamp(0) with time zone,
    approved_by uuid,
    paid_at timestamp(0) with time zone,
    paid_by uuid,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT commission_entries_source_check CHECK (((source)::text = ANY ((ARRAY['sale'::character varying, 'package_use'::character varying, 'refund'::character varying, 'tip'::character varying])::text[]))),
    CONSTRAINT commission_entries_status_check CHECK (((status)::text = ANY (ARRAY[('calculated'::character varying)::text, ('approved'::character varying)::text, ('paid'::character varying)::text])))
);

ALTER TABLE ONLY public.commission_entries FORCE ROW LEVEL SECURITY;


--
-- Name: commission_rules; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.commission_rules (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    name character varying(120) NOT NULL,
    kind character varying(20) DEFAULT 'service'::character varying NOT NULL,
    professional_id uuid,
    service_id uuid,
    category_id uuid,
    product_id uuid,
    percent numeric(5,2) DEFAULT '0'::numeric NOT NULL,
    fixed numeric(12,2) DEFAULT '0'::numeric NOT NULL,
    active boolean DEFAULT true NOT NULL,
    created_by uuid,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT commission_rules_amount_check CHECK (((percent >= (0)::numeric) AND (percent <= (100)::numeric) AND (fixed >= (0)::numeric))),
    CONSTRAINT commission_rules_kind_check CHECK (((kind)::text = ANY (ARRAY[('service'::character varying)::text, ('product'::character varying)::text]))),
    CONSTRAINT commission_rules_shape_check CHECK (((((kind)::text = 'service'::text) AND (service_id IS NOT NULL) AND (product_id IS NULL) AND (category_id IS NULL)) OR (((kind)::text = 'service'::text) AND (category_id IS NOT NULL) AND (service_id IS NULL) AND (professional_id IS NULL) AND (product_id IS NULL)) OR (((kind)::text = 'product'::text) AND (professional_id IS NULL) AND (service_id IS NULL) AND (category_id IS NULL))))
);

ALTER TABLE ONLY public.commission_rules FORCE ROW LEVEL SECURITY;


--
-- Name: companies; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.companies (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    legal_name character varying(200),
    trade_name character varying(200) NOT NULL,
    tax_id character varying(30),
    phone character varying(30),
    address character varying(255),
    department character varying(100) DEFAULT 'Lima'::character varying,
    district character varying(100),
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL
);

ALTER TABLE ONLY public.companies FORCE ROW LEVEL SECURITY;


--
-- Name: complaints; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.complaints (
    id uuid NOT NULL,
    tenant_id uuid,
    code character varying(30) NOT NULL,
    year integer NOT NULL,
    number integer NOT NULL,
    kind character varying(10) NOT NULL,
    consumer jsonb NOT NULL,
    guardian jsonb,
    good_type character varying(10) NOT NULL,
    good_description character varying(500) NOT NULL,
    amount numeric(14,2),
    currency character varying(3) DEFAULT 'PEN'::character varying NOT NULL,
    detail text NOT NULL,
    request text NOT NULL,
    company jsonb NOT NULL,
    due_on date NOT NULL,
    status character varying(10) DEFAULT 'open'::character varying NOT NULL,
    response text,
    responded_by uuid,
    responded_at timestamp(0) with time zone,
    created_at timestamp(0) with time zone,
    updated_at timestamp(0) with time zone,
    CONSTRAINT complaints_good_check CHECK (((good_type)::text = ANY (ARRAY[('producto'::character varying)::text, ('servicio'::character varying)::text]))),
    CONSTRAINT complaints_kind_check CHECK (((kind)::text = ANY (ARRAY[('reclamo'::character varying)::text, ('queja'::character varying)::text]))),
    CONSTRAINT complaints_status_check CHECK (((status)::text = ANY (ARRAY[('open'::character varying)::text, ('answered'::character varying)::text])))
);

ALTER TABLE ONLY public.complaints FORCE ROW LEVEL SECURITY;


--
-- Name: coupon_redemptions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.coupon_redemptions (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    coupon_id uuid NOT NULL,
    sale_id uuid,
    customer_id uuid,
    discount_amount numeric(14,2) DEFAULT 0 NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT coupon_redemptions_discount_amount_check CHECK ((discount_amount >= (0)::numeric))
);

ALTER TABLE ONLY public.coupon_redemptions FORCE ROW LEVEL SECURITY;


--
-- Name: coupons; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.coupons (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    code character varying(40) NOT NULL,
    description character varying(255),
    discount_type character varying(20) NOT NULL,
    discount_value numeric(14,2) NOT NULL,
    min_purchase numeric(14,2) DEFAULT 0 NOT NULL,
    max_uses integer,
    used_count integer DEFAULT 0 NOT NULL,
    starts_at timestamp with time zone,
    ends_at timestamp with time zone,
    status character varying(30) DEFAULT 'active'::character varying NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    per_customer_limit integer,
    new_customers_only boolean DEFAULT false NOT NULL,
    service_ids jsonb,
    branch_ids jsonb,
    CONSTRAINT coupons_discount_type_check CHECK (((discount_type)::text = ANY (ARRAY[('percent'::character varying)::text, ('amount'::character varying)::text]))),
    CONSTRAINT coupons_discount_value_check CHECK ((discount_value > (0)::numeric)),
    CONSTRAINT coupons_max_uses_check CHECK ((max_uses > 0)),
    CONSTRAINT coupons_min_purchase_check CHECK ((min_purchase >= (0)::numeric)),
    CONSTRAINT coupons_per_customer_limit_check CHECK (((per_customer_limit IS NULL) OR (per_customer_limit > 0))),
    CONSTRAINT coupons_used_count_check CHECK ((used_count >= 0))
);

ALTER TABLE ONLY public.coupons FORCE ROW LEVEL SECURITY;


--
-- Name: currencies; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.currencies (
    code character(3) NOT NULL,
    name character varying(60) NOT NULL,
    symbol character varying(8) NOT NULL,
    decimals smallint DEFAULT 2 NOT NULL,
    is_active boolean DEFAULT true NOT NULL,
    sort_order smallint DEFAULT 0 NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT currencies_decimals_check CHECK (((decimals >= 0) AND (decimals <= 4)))
);


--
-- Name: currency_change_rows; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.currency_change_rows (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    currency_change_id uuid NOT NULL,
    table_name character varying(60) NOT NULL,
    row_id uuid NOT NULL,
    before jsonb NOT NULL,
    after jsonb
);

ALTER TABLE ONLY public.currency_change_rows FORCE ROW LEVEL SECURITY;


--
-- Name: currency_changes; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.currency_changes (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    kind character varying(20) NOT NULL,
    from_currency character(3) NOT NULL,
    to_currency character(3) NOT NULL,
    exchange_rate numeric(18,8),
    starts_on date,
    ends_on date,
    counts jsonb DEFAULT '{}'::jsonb NOT NULL,
    excluded integer DEFAULT 0 NOT NULL,
    created_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    reverted_at timestamp(0) with time zone,
    reverted_by uuid,
    CONSTRAINT currency_changes_kind_check CHECK (((kind)::text = ANY ((ARRAY['setting'::character varying, 'relabel'::character varying, 'convert'::character varying, 'catalog'::character varying])::text[])))
);

ALTER TABLE ONLY public.currency_changes FORCE ROW LEVEL SECURITY;


--
-- Name: customer_consent_events; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.customer_consent_events (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    customer_id uuid NOT NULL,
    channel character varying(30) NOT NULL,
    granted boolean NOT NULL,
    source character varying(50),
    ip_address character varying(45),
    user_id uuid,
    actor_customer_id uuid,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

ALTER TABLE ONLY public.customer_consent_events FORCE ROW LEVEL SECURITY;


--
-- Name: customer_consents; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.customer_consents (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    customer_id uuid NOT NULL,
    channel character varying(30) NOT NULL,
    granted boolean DEFAULT false NOT NULL,
    source character varying(50),
    granted_at timestamp with time zone,
    revoked_at timestamp with time zone,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT customer_consents_channel_check CHECK (((channel)::text = ANY (ARRAY[('whatsapp'::character varying)::text, ('email'::character varying)::text, ('sms'::character varying)::text, ('marketing'::character varying)::text, ('data_processing'::character varying)::text])))
);

ALTER TABLE ONLY public.customer_consents FORCE ROW LEVEL SECURITY;


--
-- Name: customer_dependents; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.customer_dependents (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    customer_id uuid NOT NULL,
    name character varying(150) NOT NULL,
    kind character varying(50),
    species character varying(80),
    breed character varying(80),
    birth_date date,
    biological_sex character varying(20),
    notes text,
    status character varying(30) DEFAULT 'active'::character varying NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    deleted_at timestamp with time zone,
    alert character varying(160),
    weight_kg numeric(6,2),
    color character varying(60),
    sterilized boolean,
    microchip character varying(40),
    relationship character varying(60),
    document_number character varying(30)
);

ALTER TABLE ONLY public.customer_dependents FORCE ROW LEVEL SECURITY;


--
-- Name: customer_messages; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.customer_messages (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    customer_id uuid,
    channel character varying(30) NOT NULL,
    direction character varying(20) DEFAULT 'outbound'::character varying NOT NULL,
    kind character varying(30) DEFAULT 'manual'::character varying NOT NULL,
    subject character varying(200),
    body text NOT NULL,
    status character varying(30) DEFAULT 'queued'::character varying NOT NULL,
    marketing_campaign_id uuid,
    automation_rule_id uuid,
    appointment_id uuid,
    external_reference character varying(190),
    error character varying(255),
    sent_at timestamp with time zone,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT customer_messages_channel_check CHECK (((channel)::text = ANY (ARRAY[('whatsapp'::character varying)::text, ('email'::character varying)::text, ('sms'::character varying)::text]))),
    CONSTRAINT customer_messages_direction_check CHECK (((direction)::text = ANY (ARRAY[('outbound'::character varying)::text, ('inbound'::character varying)::text]))),
    CONSTRAINT customer_messages_kind_check CHECK (((kind)::text = ANY (ARRAY[('manual'::character varying)::text, ('campaign'::character varying)::text, ('automation'::character varying)::text, ('reminder'::character varying)::text, ('transactional'::character varying)::text]))),
    CONSTRAINT customer_messages_status_check CHECK (((status)::text = ANY (ARRAY[('queued'::character varying)::text, ('sent'::character varying)::text, ('delivered'::character varying)::text, ('failed'::character varying)::text])))
);

ALTER TABLE ONLY public.customer_messages FORCE ROW LEVEL SECURITY;


--
-- Name: customer_notes; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.customer_notes (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    customer_id uuid NOT NULL,
    body text NOT NULL,
    is_private boolean DEFAULT false NOT NULL,
    author_id uuid,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    deleted_at timestamp(0) with time zone
);

ALTER TABLE ONLY public.customer_notes FORCE ROW LEVEL SECURITY;


--
-- Name: customer_package_events; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.customer_package_events (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    customer_package_id uuid NOT NULL,
    kind character varying(20) NOT NULL,
    detail character varying(500),
    days integer,
    amount numeric(14,2),
    created_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT customer_package_events_kind_check CHECK (((kind)::text = ANY (ARRAY[('sold'::character varying)::text, ('scheduled'::character varying)::text, ('unscheduled'::character varying)::text, ('extended'::character varying)::text, ('cancelled'::character varying)::text, ('refunded'::character varying)::text])))
);

ALTER TABLE ONLY public.customer_package_events FORCE ROW LEVEL SECURITY;


--
-- Name: customer_package_items; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.customer_package_items (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    customer_package_id uuid NOT NULL,
    service_id uuid NOT NULL,
    sessions_total integer NOT NULL,
    sessions_used integer DEFAULT 0 NOT NULL,
    unit_price numeric(14,2) DEFAULT 0 NOT NULL,
    "position" smallint DEFAULT 0 NOT NULL,
    CONSTRAINT customer_package_items_check CHECK ((sessions_used >= 0)),
    CONSTRAINT customer_package_items_sessions_total_check CHECK ((sessions_total > 0)),
    CONSTRAINT customer_package_items_sessions_used_check CHECK ((sessions_used >= 0)),
    CONSTRAINT customer_package_items_unit_price_check CHECK ((unit_price >= (0)::numeric))
);

ALTER TABLE ONLY public.customer_package_items FORCE ROW LEVEL SECURITY;


--
-- Name: customer_packages; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.customer_packages (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    code character varying(20) NOT NULL,
    package_plan_id uuid,
    customer_id uuid NOT NULL,
    branch_id uuid,
    sale_id uuid,
    name character varying(150) NOT NULL,
    price numeric(14,2) DEFAULT 0 NOT NULL,
    currency character(3) DEFAULT 'PEN'::bpchar NOT NULL,
    conditions jsonb DEFAULT '{}'::jsonb NOT NULL,
    professional_id uuid,
    status character varying(30) DEFAULT 'active'::character varying NOT NULL,
    purchased_at timestamp with time zone DEFAULT now() NOT NULL,
    expires_at timestamp with time zone NOT NULL,
    cancelled_at timestamp with time zone,
    cancel_reason character varying(255),
    refunded_amount numeric(14,2) DEFAULT 0 NOT NULL,
    created_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    quote_id uuid,
    CONSTRAINT customer_packages_price_check CHECK ((price >= (0)::numeric)),
    CONSTRAINT customer_packages_refunded_amount_check CHECK ((refunded_amount >= (0)::numeric)),
    CONSTRAINT customer_packages_status_check CHECK (((status)::text = ANY (ARRAY[('active'::character varying)::text, ('consumed'::character varying)::text, ('expired'::character varying)::text, ('cancelled'::character varying)::text])))
);

ALTER TABLE ONLY public.customer_packages FORCE ROW LEVEL SECURITY;


--
-- Name: customer_referrals; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.customer_referrals (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    referrer_customer_id uuid NOT NULL,
    referred_customer_id uuid NOT NULL,
    bonus_points integer DEFAULT 0 NOT NULL,
    status character varying(20) DEFAULT 'pending'::character varying NOT NULL,
    created_by uuid,
    rewarded_at timestamp(0) with time zone,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT customer_referrals_distinct_check CHECK ((referrer_customer_id <> referred_customer_id)),
    CONSTRAINT customer_referrals_status_check CHECK (((status)::text = ANY (ARRAY[('pending'::character varying)::text, ('rewarded'::character varying)::text, ('void'::character varying)::text])))
);

ALTER TABLE ONLY public.customer_referrals FORCE ROW LEVEL SECURITY;


--
-- Name: customer_stage_changes; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.customer_stage_changes (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    customer_id uuid NOT NULL,
    from_stage_id uuid,
    to_stage_id uuid,
    from_name character varying(150),
    to_name character varying(150),
    source character varying(20) DEFAULT 'board'::character varying NOT NULL,
    changed_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL
);

ALTER TABLE ONLY public.customer_stage_changes FORCE ROW LEVEL SECURITY;


--
-- Name: customer_tag_assignments; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.customer_tag_assignments (
    tenant_id uuid NOT NULL,
    customer_id uuid NOT NULL,
    customer_tag_id uuid NOT NULL
);

ALTER TABLE ONLY public.customer_tag_assignments FORCE ROW LEVEL SECURITY;


--
-- Name: customer_tags; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.customer_tags (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    name character varying(80) NOT NULL,
    color character varying(7) DEFAULT '#022340'::character varying,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL
);

ALTER TABLE ONLY public.customer_tags FORCE ROW LEVEL SECURITY;


--
-- Name: customers; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.customers (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    code character varying(50) NOT NULL,
    first_name character varying(150) NOT NULL,
    last_name character varying(150) NOT NULL,
    birth_date date,
    biological_sex character varying(20),
    blood_type character varying(10),
    type_document_id uuid,
    document_number character varying(30),
    email character varying(250),
    phone character varying(50),
    emergency_contact_name character varying(200),
    emergency_contact_phone character varying(50),
    status_id uuid,
    manager_user_id uuid,
    password_hash character varying(255),
    must_change_password boolean DEFAULT false NOT NULL,
    portal_enabled boolean DEFAULT true NOT NULL,
    booking_strikes_reset_at timestamp with time zone,
    password_changed_at timestamp with time zone,
    last_login_at timestamp with time zone,
    pipeline_stage_id uuid,
    address character varying(255),
    district character varying(100),
    department character varying(100),
    postal_code character varying(20),
    medical_notes text,
    last_activity_at timestamp with time zone,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    deleted_at timestamp with time zone,
    stage_manual_at timestamp with time zone,
    failed_logins smallint DEFAULT '0'::smallint NOT NULL,
    locked_until timestamp(0) with time zone,
    anonymized_at timestamp(0) with time zone,
    merged_into_id uuid,
    home_branch_id uuid,
    preferred_professional_id uuid,
    alert character varying(160),
    heard_from character varying(60),
    email_verified_at timestamp(0) with time zone,
    verify_email_on_login boolean DEFAULT false NOT NULL,
    pending_email character varying(190),
    portal_invited_at timestamp(0) with time zone,
    theme character varying(10)
);

ALTER TABLE ONLY public.customers FORCE ROW LEVEL SECURITY;


--
-- Name: data_erasures; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.data_erasures (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    table_name text NOT NULL,
    row_id uuid NOT NULL,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

ALTER TABLE ONLY public.data_erasures FORCE ROW LEVEL SECURITY;


--
-- Name: data_exports; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.data_exports (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    requested_by uuid,
    status character varying(20) DEFAULT 'queued'::character varying NOT NULL,
    file_path character varying(255),
    file_size bigint,
    rows integer DEFAULT 0 NOT NULL,
    error character varying(255),
    started_at timestamp(0) with time zone,
    finished_at timestamp(0) with time zone,
    expires_at timestamp(0) with time zone,
    downloaded_at timestamp(0) with time zone,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    kind character varying(20) DEFAULT 'all'::character varying NOT NULL,
    title character varying(150),
    params jsonb,
    CONSTRAINT data_exports_status_check CHECK (((status)::text = ANY (ARRAY[('queued'::character varying)::text, ('running'::character varying)::text, ('ready'::character varying)::text, ('failed'::character varying)::text])))
);

ALTER TABLE ONLY public.data_exports FORCE ROW LEVEL SECURITY;


--
-- Name: data_import_keys; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.data_import_keys (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    kind character varying(30) NOT NULL,
    external_key character varying(120) NOT NULL,
    record_id uuid NOT NULL,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

ALTER TABLE ONLY public.data_import_keys FORCE ROW LEVEL SECURITY;


--
-- Name: data_imports; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.data_imports (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    kind character varying(30) NOT NULL,
    file_name character varying(255),
    created_count integer DEFAULT 0 NOT NULL,
    updated_count integer DEFAULT 0 NOT NULL,
    skipped_count integer DEFAULT 0 NOT NULL,
    rejected_count integer DEFAULT 0 NOT NULL,
    rejected jsonb DEFAULT '[]'::jsonb NOT NULL,
    created_by uuid,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

ALTER TABLE ONLY public.data_imports FORCE ROW LEVEL SECURITY;


--
-- Name: email_suppressions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.email_suppressions (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    email character varying(190) NOT NULL,
    reason character varying(20) NOT NULL,
    provider character varying(20) NOT NULL,
    detail character varying(300),
    hits integer DEFAULT 1 NOT NULL,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT email_suppressions_reason_check CHECK (((reason)::text = ANY (ARRAY[('bounce'::character varying)::text, ('complaint'::character varying)::text])))
);

ALTER TABLE ONLY public.email_suppressions FORCE ROW LEVEL SECURITY;


--
-- Name: error_logs; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.error_logs (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    fingerprint character varying(64) NOT NULL,
    source character varying(10) NOT NULL,
    level character varying(10) DEFAULT 'error'::character varying NOT NULL,
    kind character varying(190),
    message text NOT NULL,
    file character varying(255),
    line integer,
    url character varying(500),
    method character varying(10),
    tenant_id uuid,
    user_id uuid,
    occurrences integer DEFAULT 1 NOT NULL,
    sample jsonb DEFAULT '{}'::jsonb NOT NULL,
    first_seen_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    last_seen_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    notified_at timestamp(0) with time zone,
    resolved_at timestamp(0) with time zone,
    resolved_by uuid,
    CONSTRAINT error_logs_source_check CHECK (((source)::text = ANY (ARRAY[('server'::character varying)::text, ('web'::character varying)::text])))
);

ALTER TABLE ONLY public.error_logs FORCE ROW LEVEL SECURITY;


--
-- Name: exchange_rates; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.exchange_rates (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    base_currency character varying(3) NOT NULL,
    currency character varying(3) NOT NULL,
    rate numeric(16,6) NOT NULL,
    rate_date date NOT NULL,
    source character varying(30) DEFAULT 'manual'::character varying NOT NULL,
    created_by uuid,
    created_at timestamp(0) with time zone,
    updated_at timestamp(0) with time zone,
    CONSTRAINT exchange_rates_rate_check CHECK ((rate > (0)::numeric))
);

ALTER TABLE ONLY public.exchange_rates FORCE ROW LEVEL SECURITY;


--
-- Name: failed_jobs; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.failed_jobs (
    id bigint NOT NULL,
    uuid character varying(255) NOT NULL,
    connection text NOT NULL,
    queue text NOT NULL,
    payload text NOT NULL,
    exception text NOT NULL,
    failed_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);


--
-- Name: failed_jobs_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.failed_jobs_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: failed_jobs_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.failed_jobs_id_seq OWNED BY public.failed_jobs.id;


--
-- Name: gift_card_transactions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.gift_card_transactions (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    gift_card_id uuid NOT NULL,
    type character varying(30) NOT NULL,
    amount numeric(14,2) DEFAULT 0 NOT NULL,
    sale_id uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    reason character varying(255),
    CONSTRAINT gift_card_transactions_type_check CHECK (((type)::text = ANY (ARRAY[('issue'::character varying)::text, ('redeem'::character varying)::text, ('refund'::character varying)::text, ('extend'::character varying)::text, ('cancel'::character varying)::text])))
);

ALTER TABLE ONLY public.gift_card_transactions FORCE ROW LEVEL SECURITY;


--
-- Name: gift_cards; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.gift_cards (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    code character varying(40) NOT NULL,
    initial_amount numeric(14,2) NOT NULL,
    balance numeric(14,2) NOT NULL,
    purchaser_customer_id uuid,
    recipient_customer_id uuid,
    recipient_name character varying(150),
    recipient_email character varying(250),
    sale_id uuid,
    status character varying(30) DEFAULT 'active'::character varying NOT NULL,
    expires_at timestamp with time zone,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT gift_cards_balance_check CHECK ((balance >= (0)::numeric)),
    CONSTRAINT gift_cards_initial_amount_check CHECK ((initial_amount > (0)::numeric)),
    CONSTRAINT gift_cards_status_check CHECK (((status)::text = ANY (ARRAY[('active'::character varying)::text, ('redeemed'::character varying)::text, ('expired'::character varying)::text, ('cancelled'::character varying)::text])))
);

ALTER TABLE ONLY public.gift_cards FORCE ROW LEVEL SECURITY;


--
-- Name: help_articles; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.help_articles (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    slug character varying(120) NOT NULL,
    title character varying(150) NOT NULL,
    category character varying(80) NOT NULL,
    summary character varying(255),
    body text NOT NULL,
    permission character varying(80),
    link character varying(255),
    replaces_topic character varying(120),
    is_active boolean DEFAULT true NOT NULL,
    sort_order smallint DEFAULT '0'::smallint NOT NULL,
    created_by uuid,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    roles jsonb
);


--
-- Name: holidays; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.holidays (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    branch_id uuid,
    date date NOT NULL,
    name character varying(150) NOT NULL,
    closed boolean DEFAULT true NOT NULL,
    created_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    open_from time(0) without time zone,
    open_until time(0) without time zone
);

ALTER TABLE ONLY public.holidays FORCE ROW LEVEL SECURITY;


--
-- Name: idempotency_keys; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.idempotency_keys (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid,
    scope character varying(120) NOT NULL,
    key character varying(100) NOT NULL,
    method character varying(10) NOT NULL,
    path character varying(255) NOT NULL,
    request_hash character varying(64) NOT NULL,
    response_status smallint,
    response_type character varying(120),
    response_body text,
    expires_at timestamp(0) with time zone NOT NULL,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

ALTER TABLE ONLY public.idempotency_keys FORCE ROW LEVEL SECURITY;


--
-- Name: integration_logs; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.integration_logs (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    kind character varying(30) NOT NULL,
    provider character varying(40) NOT NULL,
    action character varying(40) NOT NULL,
    ok boolean DEFAULT false NOT NULL,
    message character varying(500),
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

ALTER TABLE ONLY public.integration_logs FORCE ROW LEVEL SECURITY;


--
-- Name: inventory_movements; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.inventory_movements (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    warehouse_id uuid NOT NULL,
    product_id uuid NOT NULL,
    type character varying(30) NOT NULL,
    quantity numeric(14,4) NOT NULL,
    unit_cost numeric(14,2),
    balance_after numeric(14,4),
    reference_type character varying(50),
    reference_id uuid,
    reason character varying(255),
    actor_user_id uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT inventory_movements_quantity_check CHECK ((quantity <> (0)::numeric)),
    CONSTRAINT inventory_movements_type_check CHECK (((type)::text = ANY (ARRAY[('initial'::character varying)::text, ('purchase'::character varying)::text, ('sale'::character varying)::text, ('service_consumption'::character varying)::text, ('adjustment'::character varying)::text, ('transfer_out'::character varying)::text, ('transfer_in'::character varying)::text, ('return'::character varying)::text]))),
    CONSTRAINT inventory_movements_unit_cost_check CHECK ((unit_cost >= (0)::numeric))
);

ALTER TABLE ONLY public.inventory_movements FORCE ROW LEVEL SECURITY;


--
-- Name: invoice_series; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.invoice_series (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    doc_type character varying(20) NOT NULL,
    serie character varying(4) NOT NULL,
    next_number integer DEFAULT 1 NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT invoice_series_doc_type_check CHECK (((doc_type)::text = ANY (ARRAY[('ticket'::character varying)::text, ('boleta'::character varying)::text, ('factura'::character varying)::text, ('nota_credito'::character varying)::text]))),
    CONSTRAINT invoice_series_next_number_check CHECK ((next_number > 0))
);

ALTER TABLE ONLY public.invoice_series FORCE ROW LEVEL SECURITY;


--
-- Name: invoices; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.invoices (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    branch_id uuid,
    sale_id uuid NOT NULL,
    customer_id uuid,
    doc_type character varying(20) NOT NULL,
    serie character varying(4) NOT NULL,
    number integer NOT NULL,
    customer_doc_type character varying(20),
    customer_doc_number character varying(30),
    customer_name character varying(255),
    customer_address character varying(255),
    taxable numeric(14,2) DEFAULT 0 NOT NULL,
    tax numeric(14,2) DEFAULT 0 NOT NULL,
    total numeric(14,2) DEFAULT 0 NOT NULL,
    status character varying(20) DEFAULT 'issued'::character varying NOT NULL,
    provider character varying(40) DEFAULT 'simulated'::character varying NOT NULL,
    simulated boolean DEFAULT true NOT NULL,
    sunat_status character varying(20) DEFAULT 'pending'::character varying NOT NULL,
    sunat_message character varying(255),
    external_id character varying(190),
    reference_invoice_id uuid,
    reason character varying(255),
    issued_by uuid,
    issued_at timestamp with time zone DEFAULT now() NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    currency character(3) DEFAULT 'PEN'::bpchar NOT NULL,
    voided_at timestamp(0) with time zone,
    voided_by uuid,
    void_reason character varying(255),
    sent_at timestamp(0) with time zone,
    pdf_url character varying(500),
    xml_url character varying(500),
    cdr_url character varying(500),
    send_attempts integer DEFAULT 0 NOT NULL,
    next_attempt_at timestamp(0) with time zone,
    void_method character varying(20),
    void_status character varying(20),
    void_ticket character varying(190),
    void_note_id uuid,
    note_type character varying(20),
    CONSTRAINT invoices_doc_type_check CHECK (((doc_type)::text = ANY (ARRAY[('ticket'::character varying)::text, ('boleta'::character varying)::text, ('factura'::character varying)::text, ('nota_credito'::character varying)::text]))),
    CONSTRAINT invoices_status_check CHECK (((status)::text = ANY (ARRAY[('issued'::character varying)::text, ('voided'::character varying)::text]))),
    CONSTRAINT invoices_sunat_status_check CHECK (((sunat_status)::text = ANY (ARRAY[('pending'::character varying)::text, ('accepted'::character varying)::text, ('observed'::character varying)::text, ('rejected'::character varying)::text, ('not_applicable'::character varying)::text])))
);

ALTER TABLE ONLY public.invoices FORCE ROW LEVEL SECURITY;


--
-- Name: job_batches; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.job_batches (
    id character varying(255) NOT NULL,
    name character varying(255) NOT NULL,
    total_jobs integer NOT NULL,
    pending_jobs integer NOT NULL,
    failed_jobs integer NOT NULL,
    failed_job_ids text NOT NULL,
    options text,
    cancelled_at integer,
    created_at integer NOT NULL,
    finished_at integer
);


--
-- Name: jobs; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.jobs (
    id bigint NOT NULL,
    queue character varying(255) NOT NULL,
    payload text NOT NULL,
    attempts smallint NOT NULL,
    reserved_at integer,
    available_at integer NOT NULL,
    created_at integer NOT NULL
);


--
-- Name: jobs_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.jobs_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: jobs_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.jobs_id_seq OWNED BY public.jobs.id;


--
-- Name: link_page_visits; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.link_page_visits (
    tenant_id uuid NOT NULL,
    day date NOT NULL,
    visits integer DEFAULT 0 NOT NULL,
    bookings integer DEFAULT 0 NOT NULL
);

ALTER TABLE ONLY public.link_page_visits FORCE ROW LEVEL SECURITY;


--
-- Name: loyalty_transactions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.loyalty_transactions (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    customer_id uuid NOT NULL,
    type character varying(30) NOT NULL,
    points integer NOT NULL,
    balance_after integer,
    sale_id uuid,
    reason character varying(255),
    expires_at timestamp with time zone,
    actor_user_id uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT loyalty_transactions_points_check CHECK ((points <> 0)),
    CONSTRAINT loyalty_transactions_type_check CHECK (((type)::text = ANY (ARRAY[('earn'::character varying)::text, ('redeem'::character varying)::text, ('adjust'::character varying)::text, ('expire'::character varying)::text, ('referral'::character varying)::text, ('reversal'::character varying)::text])))
);

ALTER TABLE ONLY public.loyalty_transactions FORCE ROW LEVEL SECURITY;


--
-- Name: marketing_campaign_recipients; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.marketing_campaign_recipients (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    marketing_campaign_id uuid NOT NULL,
    customer_id uuid NOT NULL,
    status character varying(30) DEFAULT 'pending'::character varying NOT NULL,
    skip_reason character varying(255),
    sent_at timestamp with time zone,
    message_id uuid,
    channel character varying(20) DEFAULT 'email'::character varying NOT NULL,
    clicks integer DEFAULT 0 NOT NULL,
    clicked_at timestamp with time zone,
    opened_at timestamp with time zone,
    CONSTRAINT marketing_campaign_recipients_status_check CHECK (((status)::text = ANY (ARRAY[('pending'::character varying)::text, ('sent'::character varying)::text, ('delivered'::character varying)::text, ('failed'::character varying)::text, ('skipped'::character varying)::text])))
);

ALTER TABLE ONLY public.marketing_campaign_recipients FORCE ROW LEVEL SECURITY;


--
-- Name: marketing_campaigns; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.marketing_campaigns (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    name character varying(150) NOT NULL,
    channel character varying(30) NOT NULL,
    marketing_template_id uuid,
    coupon_id uuid,
    subject character varying(200),
    body text,
    segment jsonb DEFAULT '{}'::jsonb NOT NULL,
    status character varying(30) DEFAULT 'draft'::character varying NOT NULL,
    scheduled_at timestamp with time zone,
    sent_at timestamp with time zone,
    stats jsonb DEFAULT '{}'::jsonb NOT NULL,
    created_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    audience_label character varying(200),
    whatsapp jsonb,
    CONSTRAINT marketing_campaigns_channel_check CHECK (((channel)::text = ANY (ARRAY[('whatsapp'::character varying)::text, ('email'::character varying)::text, ('sms'::character varying)::text, ('both'::character varying)::text]))),
    CONSTRAINT marketing_campaigns_status_check CHECK (((status)::text = ANY (ARRAY[('draft'::character varying)::text, ('scheduled'::character varying)::text, ('sending'::character varying)::text, ('sent'::character varying)::text, ('cancelled'::character varying)::text, ('blocked'::character varying)::text])))
);

ALTER TABLE ONLY public.marketing_campaigns FORCE ROW LEVEL SECURITY;


--
-- Name: marketing_templates; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.marketing_templates (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    name character varying(150) NOT NULL,
    channel character varying(30) NOT NULL,
    subject character varying(200),
    body text NOT NULL,
    variables jsonb DEFAULT '[]'::jsonb NOT NULL,
    status character varying(30) DEFAULT 'active'::character varying NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT marketing_templates_channel_check CHECK (((channel)::text = ANY (ARRAY[('whatsapp'::character varying)::text, ('email'::character varying)::text, ('sms'::character varying)::text])))
);

ALTER TABLE ONLY public.marketing_templates FORCE ROW LEVEL SECURITY;


--
-- Name: marketplace_listings; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.marketplace_listings (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_ref uuid NOT NULL,
    slug character varying(100) NOT NULL,
    name character varying(160) NOT NULL,
    business_type character varying(150),
    business_type_slug character varying(50),
    business_group character varying(120),
    business_group_slug character varying(50),
    description character varying(600),
    phone character varying(30),
    socials jsonb DEFAULT '{}'::jsonb NOT NULL,
    professionals jsonb DEFAULT '[]'::jsonb NOT NULL,
    price_from numeric(14,2),
    currency character varying(3) DEFAULT 'PEN'::character varying NOT NULL,
    rating_avg numeric(3,2),
    rating_count integer DEFAULT 0 NOT NULL,
    featured boolean DEFAULT false NOT NULL,
    photos_limit smallint DEFAULT '3'::smallint NOT NULL,
    search_text text DEFAULT ''::text NOT NULL,
    status character varying(20) DEFAULT 'published'::character varying NOT NULL,
    suspended_reason character varying(500),
    suspended_at timestamp(0) with time zone,
    published_at timestamp(0) with time zone,
    refreshed_at timestamp(0) with time zone,
    created_at timestamp(0) with time zone,
    updated_at timestamp(0) with time zone,
    CONSTRAINT marketplace_listings_status_check CHECK (((status)::text = ANY ((ARRAY['published'::character varying, 'suspended'::character varying])::text[])))
);


--
-- Name: marketplace_locations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.marketplace_locations (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    listing_id uuid NOT NULL,
    branch_ref uuid NOT NULL,
    name character varying(150) NOT NULL,
    address character varying(255),
    district character varying(100),
    district_slug character varying(100),
    department character varying(100),
    phone character varying(30),
    latitude numeric(9,6),
    longitude numeric(9,6),
    hours jsonb DEFAULT '{}'::jsonb NOT NULL,
    sort smallint DEFAULT '0'::smallint NOT NULL
);


--
-- Name: marketplace_photos; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.marketplace_photos (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    listing_id uuid NOT NULL,
    kind character varying(20) NOT NULL,
    ref character varying(100),
    path character varying(255) NOT NULL,
    sort smallint DEFAULT '0'::smallint NOT NULL,
    CONSTRAINT marketplace_photos_kind_check CHECK (((kind)::text = ANY ((ARRAY['cover'::character varying, 'logo'::character varying, 'gallery'::character varying, 'professional'::character varying, 'review'::character varying])::text[])))
);


--
-- Name: marketplace_redirects; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.marketplace_redirects (
    old_slug character varying(100) NOT NULL,
    tenant_ref uuid NOT NULL,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);


--
-- Name: marketplace_reports; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.marketplace_reports (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    listing_ref uuid NOT NULL,
    listing_name character varying(160) NOT NULL,
    review_ref uuid,
    origin character varying(20) NOT NULL,
    reason character varying(40) NOT NULL,
    detail character varying(1000),
    fingerprint character varying(64),
    status character varying(20) DEFAULT 'open'::character varying NOT NULL,
    resolution character varying(300),
    resolved_at timestamp(0) with time zone,
    resolved_by uuid,
    created_at timestamp(0) with time zone,
    updated_at timestamp(0) with time zone,
    CONSTRAINT marketplace_reports_status_check CHECK (((status)::text = ANY ((ARRAY['open'::character varying, 'resolved'::character varying, 'dismissed'::character varying])::text[])))
);


--
-- Name: marketplace_reviews; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.marketplace_reviews (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    listing_id uuid NOT NULL,
    survey_ref uuid NOT NULL,
    author character varying(60) NOT NULL,
    stars smallint NOT NULL,
    comment character varying(1000),
    service character varying(200),
    reviewed_at timestamp(0) with time zone NOT NULL,
    reply character varying(600),
    replied_at timestamp(0) with time zone,
    hidden_at timestamp(0) with time zone,
    hidden_reason character varying(300),
    photo_hidden_at timestamp(0) with time zone,
    photo_hidden_reason character varying(300),
    CONSTRAINT marketplace_reviews_stars_check CHECK (((stars >= 1) AND (stars <= 5)))
);


--
-- Name: marketplace_services; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.marketplace_services (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    listing_id uuid NOT NULL,
    service_ref uuid NOT NULL,
    name character varying(200) NOT NULL,
    category character varying(150),
    description character varying(300),
    price_from numeric(14,2),
    duration_minutes integer NOT NULL,
    search_text text DEFAULT ''::text NOT NULL,
    sort smallint DEFAULT '0'::smallint NOT NULL
);


--
-- Name: membership_events; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.membership_events (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    membership_id uuid NOT NULL,
    kind character varying(30) NOT NULL,
    detail text,
    sale_id uuid,
    created_by uuid,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

ALTER TABLE ONLY public.membership_events FORCE ROW LEVEL SECURITY;


--
-- Name: membership_plan_items; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.membership_plan_items (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    membership_plan_id uuid NOT NULL,
    service_id uuid NOT NULL,
    sessions integer NOT NULL,
    "position" integer DEFAULT 0 NOT NULL,
    CONSTRAINT membership_plan_items_sessions_check CHECK (((sessions >= 1) AND (sessions <= 99)))
);

ALTER TABLE ONLY public.membership_plan_items FORCE ROW LEVEL SECURITY;


--
-- Name: membership_plans; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.membership_plans (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    name character varying(150) NOT NULL,
    description text,
    price numeric(14,2) DEFAULT 0 NOT NULL,
    billing_period character varying(20) DEFAULT 'monthly'::character varying NOT NULL,
    discount_percent numeric(5,2) DEFAULT 0 NOT NULL,
    sessions_included integer DEFAULT 0 NOT NULL,
    benefits jsonb DEFAULT '{}'::jsonb NOT NULL,
    status character varying(30) DEFAULT 'active'::character varying NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    currency character varying(3),
    discount_scope character varying(20) DEFAULT 'services'::character varying NOT NULL,
    deleted_at timestamp(0) with time zone,
    tax_mode character varying(12),
    tax_rate numeric(5,2),
    CONSTRAINT membership_plans_billing_period_check CHECK (((billing_period)::text = ANY (ARRAY[('monthly'::character varying)::text, ('quarterly'::character varying)::text, ('semiannual'::character varying)::text, ('yearly'::character varying)::text]))),
    CONSTRAINT membership_plans_discount_percent_check CHECK (((discount_percent >= (0)::numeric) AND (discount_percent <= (100)::numeric))),
    CONSTRAINT membership_plans_discount_scope_check CHECK (((discount_scope)::text = ANY (ARRAY[('services'::character varying)::text, ('all'::character varying)::text]))),
    CONSTRAINT membership_plans_price_check CHECK ((price >= (0)::numeric)),
    CONSTRAINT membership_plans_sessions_included_check CHECK ((sessions_included >= 0)),
    CONSTRAINT membership_plans_tax_mode_check CHECK (((tax_mode IS NULL) OR ((tax_mode)::text = ANY (ARRAY[('exonerated'::character varying)::text, ('unaffected'::character varying)::text, ('custom'::character varying)::text])))),
    CONSTRAINT membership_plans_tax_rate_check CHECK (((tax_rate IS NULL) OR ((tax_rate >= (0)::numeric) AND (tax_rate <= (100)::numeric))))
);

ALTER TABLE ONLY public.membership_plans FORCE ROW LEVEL SECURITY;


--
-- Name: membership_usages; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.membership_usages (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    membership_id uuid NOT NULL,
    sale_id uuid NOT NULL,
    service_id uuid NOT NULL,
    appointment_id uuid,
    quantity integer DEFAULT 1 NOT NULL,
    period_start date NOT NULL,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

ALTER TABLE ONLY public.membership_usages FORCE ROW LEVEL SECURITY;


--
-- Name: memberships; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.memberships (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    membership_plan_id uuid NOT NULL,
    customer_id uuid NOT NULL,
    sale_id uuid,
    status character varying(30) DEFAULT 'active'::character varying NOT NULL,
    starts_at date NOT NULL,
    ends_at date NOT NULL,
    paused_at timestamp with time zone,
    paused_days integer DEFAULT 0 NOT NULL,
    auto_renew boolean DEFAULT false NOT NULL,
    cancelled_at timestamp with time zone,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    code character varying(30),
    branch_id uuid,
    name character varying(150),
    price numeric(14,2) DEFAULT '0'::numeric NOT NULL,
    currency character varying(3),
    benefits jsonb,
    created_by uuid,
    cancel_reason text,
    resume_on date,
    CONSTRAINT memberships_check CHECK ((ends_at >= starts_at)),
    CONSTRAINT memberships_paused_days_check CHECK ((paused_days >= 0)),
    CONSTRAINT memberships_status_check CHECK (((status)::text = ANY (ARRAY[('active'::character varying)::text, ('paused'::character varying)::text, ('grace'::character varying)::text, ('expired'::character varying)::text, ('cancelled'::character varying)::text])))
);

ALTER TABLE ONLY public.memberships FORCE ROW LEVEL SECURITY;


--
-- Name: message_settings; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.message_settings (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    kind character varying(40) NOT NULL,
    enabled boolean DEFAULT true NOT NULL,
    subject character varying(255),
    body text,
    options jsonb DEFAULT '{}'::jsonb NOT NULL,
    updated_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL
);

ALTER TABLE ONLY public.message_settings FORCE ROW LEVEL SECURITY;


--
-- Name: messages; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.messages (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    customer_id uuid,
    branch_id uuid,
    channel character varying(20) DEFAULT 'email'::character varying NOT NULL,
    kind character varying(40) NOT NULL,
    status character varying(20) DEFAULT 'queued'::character varying NOT NULL,
    to_address character varying(255),
    to_name character varying(255),
    subject character varying(255),
    body text NOT NULL,
    scheduled_at timestamp with time zone,
    sent_at timestamp with time zone,
    attempts integer DEFAULT 0 NOT NULL,
    error character varying(500),
    provider character varying(40),
    entity_type character varying(40),
    entity_id uuid,
    dedupe_key character varying(190),
    created_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    provider_message_id character varying(190),
    delivered_at timestamp(0) with time zone,
    read_at timestamp(0) with time zone,
    meta jsonb,
    CONSTRAINT messages_channel_check CHECK (((channel)::text = ANY (ARRAY[('email'::character varying)::text, ('whatsapp'::character varying)::text, ('call'::character varying)::text, ('sms'::character varying)::text]))),
    CONSTRAINT messages_status_check CHECK (((status)::text = ANY (ARRAY[('scheduled'::character varying)::text, ('queued'::character varying)::text, ('sent'::character varying)::text, ('simulated'::character varying)::text, ('delivered'::character varying)::text, ('read'::character varying)::text, ('failed'::character varying)::text, ('not_sent'::character varying)::text, ('cancelled'::character varying)::text])))
);

ALTER TABLE ONLY public.messages FORCE ROW LEVEL SECURITY;


--
-- Name: migrations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.migrations (
    id integer NOT NULL,
    migration character varying(255) NOT NULL,
    batch integer NOT NULL
);


--
-- Name: migrations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.migrations_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: migrations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.migrations_id_seq OWNED BY public.migrations.id;


--
-- Name: package_plan_items; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.package_plan_items (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    package_plan_id uuid NOT NULL,
    service_id uuid NOT NULL,
    sessions integer NOT NULL,
    "position" smallint DEFAULT 0 NOT NULL,
    CONSTRAINT package_plan_items_sessions_check CHECK (((sessions >= 1) AND (sessions <= 200)))
);

ALTER TABLE ONLY public.package_plan_items FORCE ROW LEVEL SECURITY;


--
-- Name: package_plans; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.package_plans (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    name character varying(150) NOT NULL,
    description text,
    price numeric(14,2) DEFAULT 0 NOT NULL,
    currency character(3) DEFAULT 'PEN'::bpchar NOT NULL,
    validity_days integer DEFAULT 90 NOT NULL,
    booking_mode character varying(20) DEFAULT 'free'::character varying NOT NULL,
    frequency character varying(20) DEFAULT 'weekly'::character varying NOT NULL,
    custom_days jsonb DEFAULT '[]'::jsonb NOT NULL,
    repeat_weeks smallint DEFAULT 1 NOT NULL,
    professional_mode character varying(20) DEFAULT 'chosen'::character varying NOT NULL,
    late_policy character varying(20) DEFAULT 'lose'::character varying NOT NULL,
    refund_policy character varying(20) DEFAULT 'unused_normal'::character varying NOT NULL,
    terms text,
    status character varying(20) DEFAULT 'active'::character varying NOT NULL,
    deleted_at timestamp with time zone,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    sell_online boolean DEFAULT false NOT NULL,
    tax_mode character varying(12),
    tax_rate numeric(5,2),
    CONSTRAINT package_plans_booking_mode_check CHECK (((booking_mode)::text = ANY (ARRAY[('free'::character varying)::text, ('scheduled'::character varying)::text]))),
    CONSTRAINT package_plans_frequency_check CHECK (((frequency)::text = ANY (ARRAY[('weekly'::character varying)::text, ('twice_weekly'::character varying)::text, ('biweekly'::character varying)::text, ('monthly'::character varying)::text, ('custom'::character varying)::text]))),
    CONSTRAINT package_plans_late_policy_check CHECK (((late_policy)::text = ANY (ARRAY[('lose'::character varying)::text, ('reschedule'::character varying)::text]))),
    CONSTRAINT package_plans_price_check CHECK ((price >= (0)::numeric)),
    CONSTRAINT package_plans_professional_mode_check CHECK (((professional_mode)::text = ANY (ARRAY[('chosen'::character varying)::text, ('any'::character varying)::text]))),
    CONSTRAINT package_plans_refund_policy_check CHECK (((refund_policy)::text = ANY (ARRAY[('none'::character varying)::text, ('unused_normal'::character varying)::text, ('unused_package'::character varying)::text]))),
    CONSTRAINT package_plans_repeat_weeks_check CHECK ((repeat_weeks = ANY (ARRAY[1, 2]))),
    CONSTRAINT package_plans_status_check CHECK (((status)::text = ANY (ARRAY[('active'::character varying)::text, ('inactive'::character varying)::text]))),
    CONSTRAINT package_plans_tax_mode_check CHECK (((tax_mode IS NULL) OR ((tax_mode)::text = ANY (ARRAY[('exonerated'::character varying)::text, ('unaffected'::character varying)::text, ('custom'::character varying)::text])))),
    CONSTRAINT package_plans_tax_rate_check CHECK (((tax_rate IS NULL) OR ((tax_rate >= (0)::numeric) AND (tax_rate <= (100)::numeric)))),
    CONSTRAINT package_plans_validity_days_check CHECK (((validity_days >= 1) AND (validity_days <= 3650)))
);

ALTER TABLE ONLY public.package_plans FORCE ROW LEVEL SECURITY;


--
-- Name: package_usages; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.package_usages (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    customer_package_id uuid NOT NULL,
    service_id uuid NOT NULL,
    appointment_id uuid,
    professional_id uuid,
    sessions integer DEFAULT 1 NOT NULL,
    kind character varying(20) DEFAULT 'attended'::character varying NOT NULL,
    note character varying(255),
    created_by uuid,
    used_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT package_usages_kind_check CHECK (((kind)::text = ANY (ARRAY[('attended'::character varying)::text, ('no_show'::character varying)::text, ('late_cancel'::character varying)::text, ('manual'::character varying)::text]))),
    CONSTRAINT package_usages_sessions_check CHECK ((sessions > 0))
);

ALTER TABLE ONLY public.package_usages FORCE ROW LEVEL SECURITY;


--
-- Name: payment_events; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.payment_events (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid,
    payment_link_id uuid,
    provider character varying(40) NOT NULL,
    event_id character varying(190) NOT NULL,
    event character varying(60) NOT NULL,
    status character varying(20) NOT NULL,
    message character varying(255),
    payload jsonb,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT payment_events_status_check CHECK (((status)::text = ANY (ARRAY[('processed'::character varying)::text, ('duplicate'::character varying)::text, ('ignored'::character varying)::text, ('refunded'::character varying)::text, ('error'::character varying)::text])))
);

ALTER TABLE ONLY public.payment_events FORCE ROW LEVEL SECURITY;


--
-- Name: payment_links; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.payment_links (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    branch_id uuid,
    token character varying(64) NOT NULL,
    purpose character varying(20) NOT NULL,
    status character varying(20) DEFAULT 'pending'::character varying NOT NULL,
    amount numeric(14,2) NOT NULL,
    currency character varying(3) DEFAULT 'PEN'::character varying NOT NULL,
    description character varying(255) NOT NULL,
    sale_id uuid,
    customer_id uuid,
    service_id uuid,
    professional_id uuid,
    customer_dependent_id uuid,
    starts_at timestamp with time zone,
    ends_at timestamp with time zone,
    notes character varying(1000),
    appointment_id uuid,
    payment_id uuid,
    provider character varying(40) DEFAULT 'simulated'::character varying NOT NULL,
    external_id character varying(190),
    cancel_reason character varying(255),
    expires_at timestamp with time zone NOT NULL,
    paid_at timestamp with time zone,
    created_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    checkout_url text,
    checked_at timestamp(0) with time zone,
    held_until timestamp(0) with time zone,
    channel character varying(30),
    tracked_at timestamp(0) with time zone,
    confirming_at timestamp(0) with time zone,
    gateway_reference character varying(120),
    CONSTRAINT payment_links_amount_check CHECK ((amount > (0)::numeric)),
    CONSTRAINT payment_links_purpose_check CHECK (((purpose)::text = ANY (ARRAY[('sale'::character varying)::text, ('deposit'::character varying)::text]))),
    CONSTRAINT payment_links_status_check CHECK (((status)::text = ANY (ARRAY[('pending'::character varying)::text, ('confirming'::character varying)::text, ('review'::character varying)::text, ('paid'::character varying)::text, ('expired'::character varying)::text, ('cancelled'::character varying)::text, ('failed'::character varying)::text])))
);

ALTER TABLE ONLY public.payment_links FORCE ROW LEVEL SECURITY;


--
-- Name: payment_qr_codes; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.payment_qr_codes (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    method character varying(10) NOT NULL,
    holder character varying(150),
    image text NOT NULL,
    updated_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    branch_id uuid,
    CONSTRAINT payment_qr_codes_method_check CHECK (((method)::text = ANY (ARRAY[('yape'::character varying)::text, ('plin'::character varying)::text])))
);

ALTER TABLE ONLY public.payment_qr_codes FORCE ROW LEVEL SECURITY;


--
-- Name: payment_vouchers; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.payment_vouchers (
    id uuid NOT NULL,
    tenant_id uuid NOT NULL,
    payment_link_id uuid NOT NULL,
    branch_id uuid,
    customer_id uuid,
    method character varying(20) NOT NULL,
    account_label character varying(120),
    operation_number character varying(60) NOT NULL,
    paid_on date NOT NULL,
    voucher_path character varying(255) NOT NULL,
    amount numeric(14,2) NOT NULL,
    currency character varying(3) DEFAULT 'PEN'::character varying NOT NULL,
    status character varying(20) DEFAULT 'review'::character varying NOT NULL,
    reason character varying(255),
    reviewed_by uuid,
    reviewed_at timestamp(0) with time zone,
    created_at timestamp(0) with time zone,
    updated_at timestamp(0) with time zone,
    CONSTRAINT payment_vouchers_method_check CHECK (((method)::text = ANY (ARRAY[('transfer'::character varying)::text, ('yape'::character varying)::text, ('plin'::character varying)::text]))),
    CONSTRAINT payment_vouchers_status_check CHECK (((status)::text = ANY (ARRAY[('review'::character varying)::text, ('approved'::character varying)::text, ('rejected'::character varying)::text])))
);

ALTER TABLE ONLY public.payment_vouchers FORCE ROW LEVEL SECURITY;


--
-- Name: payment_webhooks; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.payment_webhooks (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid,
    owner_key character varying(40) NOT NULL,
    provider character varying(30) NOT NULL,
    event_key character varying(190) NOT NULL,
    topic character varying(80),
    reference character varying(120),
    status character varying(20) DEFAULT 'received'::character varying NOT NULL,
    message character varying(500),
    payload jsonb,
    query jsonb,
    headers jsonb,
    attempts smallint DEFAULT '0'::smallint NOT NULL,
    repeats smallint DEFAULT '0'::smallint NOT NULL,
    next_retry_at timestamp(0) with time zone,
    processed_at timestamp(0) with time zone,
    created_at timestamp(0) with time zone,
    updated_at timestamp(0) with time zone
);

ALTER TABLE ONLY public.payment_webhooks FORCE ROW LEVEL SECURITY;


--
-- Name: payments; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.payments (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    branch_id uuid,
    sale_id uuid,
    appointment_id uuid,
    customer_id uuid,
    method character varying(30) NOT NULL,
    status character varying(20) DEFAULT 'confirmed'::character varying NOT NULL,
    amount numeric(14,2) NOT NULL,
    change_amount numeric(14,2) DEFAULT 0 NOT NULL,
    external_reference character varying(190),
    provider character varying(40),
    payment_url character varying(500),
    expires_at timestamp with time zone,
    confirmed_at timestamp with time zone,
    cash_session_id uuid,
    idempotency_key character varying(190),
    created_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    currency character(3) DEFAULT 'PEN'::bpchar NOT NULL,
    fee_amount numeric(14,2),
    reconciled_at timestamp(0) with time zone,
    reconciled_by uuid,
    reconciled_amount numeric(14,2),
    reconcile_note character varying(300),
    CONSTRAINT payments_amount_check CHECK ((amount <> (0)::numeric)),
    CONSTRAINT payments_change_amount_check CHECK ((change_amount >= (0)::numeric)),
    CONSTRAINT payments_fee_amount_check CHECK (((fee_amount IS NULL) OR (fee_amount >= (0)::numeric))),
    CONSTRAINT payments_reconciled_amount_check CHECK (((reconciled_amount IS NULL) OR (reconciled_amount >= (0)::numeric))),
    CONSTRAINT payments_status_check CHECK (((status)::text = ANY (ARRAY[('pending'::character varying)::text, ('confirmed'::character varying)::text, ('failed'::character varying)::text, ('expired'::character varying)::text, ('refunded'::character varying)::text])))
);

ALTER TABLE ONLY public.payments FORCE ROW LEVEL SECURITY;


--
-- Name: permissions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.permissions (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    name character varying(100) NOT NULL,
    module character varying(50) NOT NULL,
    description character varying(255),
    created_at timestamp with time zone DEFAULT now() NOT NULL
);


--
-- Name: personal_access_tokens; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.personal_access_tokens (
    id bigint NOT NULL,
    tokenable_type character varying(255) NOT NULL,
    tokenable_id character varying(255) NOT NULL,
    name character varying(255) NOT NULL,
    token character varying(64) NOT NULL,
    abilities text,
    last_used_at timestamp(0) without time zone,
    expires_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: personal_access_tokens_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.personal_access_tokens_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: personal_access_tokens_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.personal_access_tokens_id_seq OWNED BY public.personal_access_tokens.id;


--
-- Name: pipeline_stages; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.pipeline_stages (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    pipeline_id uuid NOT NULL,
    name character varying(150) NOT NULL,
    color character varying(7) DEFAULT '#0050AA'::character varying,
    probability integer DEFAULT 0,
    stage_order integer DEFAULT 0 NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    system_key character varying(20),
    description character varying(150)
);


--
-- Name: pipelines; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.pipelines (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    name character varying(150) NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    tenant_id uuid
);

ALTER TABLE ONLY public.pipelines FORCE ROW LEVEL SECURITY;


--
-- Name: plan_payments; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.plan_payments (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    subscription_id uuid NOT NULL,
    plan_id uuid NOT NULL,
    billing_cycle character varying(20) NOT NULL,
    kind character varying(20) NOT NULL,
    status character varying(20) DEFAULT 'pending'::character varying NOT NULL,
    amount numeric(14,2) NOT NULL,
    currency character varying(3) NOT NULL,
    provider character varying(40) NOT NULL,
    external_id character varying(190),
    checkout_url text,
    invoice_id uuid,
    message character varying(255),
    created_by uuid,
    paid_at timestamp(0) with time zone,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    method_id character varying(40),
    method_label character varying(120),
    operation_number character varying(60),
    paid_on date,
    voucher_path character varying(255),
    reviewed_by uuid,
    reviewed_at timestamp(0) with time zone,
    intent character varying(20),
    meta jsonb,
    CONSTRAINT plan_payments_kind_check CHECK (((kind)::text = ANY (ARRAY[('link'::character varying)::text, ('card'::character varying)::text, ('charge'::character varying)::text, ('transfer'::character varying)::text]))),
    CONSTRAINT plan_payments_status_check CHECK (((status)::text = ANY (ARRAY[('pending'::character varying)::text, ('review'::character varying)::text, ('paid'::character varying)::text, ('failed'::character varying)::text, ('rejected'::character varying)::text, ('cancelled'::character varying)::text, ('expired'::character varying)::text])))
);

ALTER TABLE ONLY public.plan_payments FORCE ROW LEVEL SECURITY;


--
-- Name: platform_audit_logs; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.platform_audit_logs (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    number bigint NOT NULL,
    code character varying(20) NOT NULL,
    tenant_id uuid,
    actor_user_id uuid,
    actor_type character varying(20),
    actor_name character varying(150),
    impersonator_user_id uuid,
    action character varying(80) NOT NULL,
    entity_type character varying(60),
    entity_id uuid,
    entity_label character varying(200),
    ip_address character varying(45),
    user_agent character varying(500),
    before_data jsonb,
    after_data jsonb,
    audit_event_id uuid,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

ALTER TABLE ONLY public.platform_audit_logs FORCE ROW LEVEL SECURITY;


--
-- Name: platform_audit_logs_number_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.platform_audit_logs_number_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: platform_email_suppressions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.platform_email_suppressions (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    email character varying(190) NOT NULL,
    reason character varying(20) NOT NULL,
    provider character varying(20) NOT NULL,
    detail character varying(300),
    hits integer DEFAULT 1 NOT NULL,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT platform_email_suppressions_reason_check CHECK (((reason)::text = ANY (ARRAY[('bounce'::character varying)::text, ('complaint'::character varying)::text])))
);


--
-- Name: platform_integration_logs; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.platform_integration_logs (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    kind character varying(30) NOT NULL,
    provider character varying(40) NOT NULL,
    action character varying(40) NOT NULL,
    ok boolean DEFAULT false NOT NULL,
    message character varying(500),
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);


--
-- Name: platform_integrations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.platform_integrations (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    kind character varying(30) NOT NULL,
    provider character varying(40) NOT NULL,
    mode character varying(20) DEFAULT 'sandbox'::character varying NOT NULL,
    credentials text,
    settings jsonb DEFAULT '{}'::jsonb NOT NULL,
    status character varying(20) DEFAULT 'active'::character varying NOT NULL,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);


--
-- Name: platform_settings; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.platform_settings (
    key character varying(60) NOT NULL,
    value jsonb,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL
);


--
-- Name: product_brands; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.product_brands (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    name character varying(120) NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL
);

ALTER TABLE ONLY public.product_brands FORCE ROW LEVEL SECURITY;


--
-- Name: product_categories; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.product_categories (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    name character varying(120) NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL
);

ALTER TABLE ONLY public.product_categories FORCE ROW LEVEL SECURITY;


--
-- Name: products; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.products (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    category_id uuid,
    brand_id uuid,
    unit_id uuid,
    sku character varying(60) NOT NULL,
    barcode character varying(60),
    name character varying(200) NOT NULL,
    description text,
    kind character varying(20) DEFAULT 'retail'::character varying NOT NULL,
    cost numeric(14,2) DEFAULT 0 NOT NULL,
    price numeric(14,2) DEFAULT 0 NOT NULL,
    min_stock numeric(14,4) DEFAULT 0 NOT NULL,
    track_stock boolean DEFAULT true NOT NULL,
    status character varying(30) DEFAULT 'active'::character varying NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    deleted_at timestamp with time zone,
    tax_mode character varying(12),
    tax_rate numeric(5,2),
    CONSTRAINT products_cost_check CHECK ((cost >= (0)::numeric)),
    CONSTRAINT products_kind_check CHECK (((kind)::text = ANY (ARRAY[('retail'::character varying)::text, ('supply'::character varying)::text, ('both'::character varying)::text]))),
    CONSTRAINT products_min_stock_check CHECK ((min_stock >= (0)::numeric)),
    CONSTRAINT products_price_check CHECK ((price >= (0)::numeric)),
    CONSTRAINT products_tax_mode_check CHECK (((tax_mode IS NULL) OR ((tax_mode)::text = ANY (ARRAY[('exonerated'::character varying)::text, ('unaffected'::character varying)::text, ('custom'::character varying)::text])))),
    CONSTRAINT products_tax_rate_check CHECK (((tax_rate IS NULL) OR ((tax_rate >= (0)::numeric) AND (tax_rate <= (100)::numeric))))
);

ALTER TABLE ONLY public.products FORCE ROW LEVEL SECURITY;


--
-- Name: professional_schedules; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.professional_schedules (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    professional_id uuid NOT NULL,
    branch_id uuid NOT NULL,
    weekday smallint NOT NULL,
    starts_local time without time zone NOT NULL,
    ends_local time without time zone NOT NULL,
    valid_from date,
    valid_until date,
    CONSTRAINT professional_schedules_check CHECK ((ends_local > starts_local)),
    CONSTRAINT professional_schedules_valid_check CHECK (((valid_from IS NULL) OR (valid_until IS NULL) OR (valid_until >= valid_from))),
    CONSTRAINT professional_schedules_weekday_check CHECK (((weekday >= 0) AND (weekday <= 6)))
);

ALTER TABLE ONLY public.professional_schedules FORCE ROW LEVEL SECURITY;


--
-- Name: professional_specialties; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.professional_specialties (
    tenant_id uuid NOT NULL,
    professional_id uuid NOT NULL,
    specialty_id uuid NOT NULL
);

ALTER TABLE ONLY public.professional_specialties FORCE ROW LEVEL SECURITY;


--
-- Name: professionals; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.professionals (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    user_id uuid,
    type_document_id uuid,
    document_number character varying(30),
    display_name character varying(150) NOT NULL,
    license_number character varying(50),
    phone character varying(30),
    signature_url character varying(255),
    bio text,
    color_code character varying(7) DEFAULT '#022340'::character varying,
    status_id uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    commission_percent numeric(5,2),
    goal_month numeric(12,2),
    online_booking boolean DEFAULT true NOT NULL,
    photo_url character varying(255)
);

ALTER TABLE ONLY public.professionals FORCE ROW LEVEL SECURITY;


--
-- Name: purchase_order_items; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.purchase_order_items (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    purchase_order_id uuid NOT NULL,
    product_id uuid NOT NULL,
    quantity numeric(14,4) NOT NULL,
    received_quantity numeric(14,4) DEFAULT 0 NOT NULL,
    unit_cost numeric(14,2) DEFAULT 0 NOT NULL,
    total numeric(14,2) DEFAULT 0 NOT NULL,
    CONSTRAINT purchase_order_items_quantity_check CHECK ((quantity > (0)::numeric)),
    CONSTRAINT purchase_order_items_received_quantity_check CHECK ((received_quantity >= (0)::numeric)),
    CONSTRAINT purchase_order_items_total_check CHECK ((total >= (0)::numeric)),
    CONSTRAINT purchase_order_items_unit_cost_check CHECK ((unit_cost >= (0)::numeric))
);

ALTER TABLE ONLY public.purchase_order_items FORCE ROW LEVEL SECURITY;


--
-- Name: purchase_orders; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.purchase_orders (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    code character varying(50) NOT NULL,
    supplier_id uuid NOT NULL,
    warehouse_id uuid NOT NULL,
    status character varying(30) DEFAULT 'draft'::character varying NOT NULL,
    subtotal numeric(14,2) DEFAULT 0 NOT NULL,
    tax numeric(14,2) DEFAULT 0 NOT NULL,
    total numeric(14,2) DEFAULT 0 NOT NULL,
    expected_at date,
    received_at timestamp with time zone,
    notes text,
    created_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT purchase_orders_status_check CHECK (((status)::text = ANY (ARRAY[('draft'::character varying)::text, ('sent'::character varying)::text, ('partial'::character varying)::text, ('received'::character varying)::text, ('cancelled'::character varying)::text]))),
    CONSTRAINT purchase_orders_subtotal_check CHECK ((subtotal >= (0)::numeric)),
    CONSTRAINT purchase_orders_tax_check CHECK ((tax >= (0)::numeric)),
    CONSTRAINT purchase_orders_total_check CHECK ((total >= (0)::numeric))
);

ALTER TABLE ONLY public.purchase_orders FORCE ROW LEVEL SECURITY;


--
-- Name: quote_installments; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.quote_installments (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    quote_id uuid NOT NULL,
    number integer NOT NULL,
    due_date date NOT NULL,
    amount numeric(14,2) NOT NULL,
    status character varying(30) DEFAULT 'pending'::character varying NOT NULL,
    payment_id uuid,
    paid_at timestamp with time zone,
    CONSTRAINT quote_installments_amount_check CHECK ((amount > (0)::numeric)),
    CONSTRAINT quote_installments_number_check CHECK ((number > 0)),
    CONSTRAINT quote_installments_status_check CHECK (((status)::text = ANY (ARRAY[('pending'::character varying)::text, ('paid'::character varying)::text, ('overdue'::character varying)::text, ('cancelled'::character varying)::text])))
);

ALTER TABLE ONLY public.quote_installments FORCE ROW LEVEL SECURITY;


--
-- Name: quote_items; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.quote_items (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    quote_id uuid NOT NULL,
    item_type character varying(30) NOT NULL,
    reference_id uuid,
    description character varying(255) NOT NULL,
    quantity numeric(14,4) NOT NULL,
    unit_price numeric(14,2) NOT NULL,
    discount numeric(14,2) DEFAULT 0 NOT NULL,
    total numeric(14,2) NOT NULL,
    sessions_total integer DEFAULT 0 NOT NULL,
    sessions_used integer DEFAULT 0 NOT NULL,
    metadata jsonb DEFAULT '{}'::jsonb NOT NULL,
    sort_order integer DEFAULT 0 NOT NULL,
    CONSTRAINT quote_items_discount_check CHECK ((discount >= (0)::numeric)),
    CONSTRAINT quote_items_item_type_check CHECK (((item_type)::text = ANY (ARRAY[('service'::character varying)::text, ('product'::character varying)::text, ('package'::character varying)::text, ('other'::character varying)::text]))),
    CONSTRAINT quote_items_quantity_check CHECK ((quantity > (0)::numeric)),
    CONSTRAINT quote_items_sessions_total_check CHECK ((sessions_total >= 0)),
    CONSTRAINT quote_items_sessions_used_check CHECK ((sessions_used >= 0)),
    CONSTRAINT quote_items_total_check CHECK ((total >= (0)::numeric)),
    CONSTRAINT quote_items_unit_price_check CHECK ((unit_price >= (0)::numeric))
);

ALTER TABLE ONLY public.quote_items FORCE ROW LEVEL SECURITY;


--
-- Name: quote_status_history; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.quote_status_history (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    quote_id uuid NOT NULL,
    from_status character varying(30),
    to_status character varying(30) NOT NULL,
    actor_user_id uuid,
    note character varying(255),
    created_at timestamp with time zone DEFAULT now() NOT NULL
);

ALTER TABLE ONLY public.quote_status_history FORCE ROW LEVEL SECURITY;


--
-- Name: quotes; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.quotes (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    branch_id uuid,
    customer_id uuid NOT NULL,
    customer_dependent_id uuid,
    professional_id uuid,
    code character varying(50) NOT NULL,
    title character varying(200),
    status character varying(30) DEFAULT 'draft'::character varying NOT NULL,
    valid_until date,
    subtotal numeric(14,2) DEFAULT 0 NOT NULL,
    discount numeric(14,2) DEFAULT 0 NOT NULL,
    tax numeric(14,2) DEFAULT 0 NOT NULL,
    total numeric(14,2) DEFAULT 0 NOT NULL,
    notes text,
    accepted_at timestamp with time zone,
    accepted_via character varying(20),
    sale_id uuid,
    created_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT quotes_accepted_via_check CHECK (((accepted_via)::text = ANY (ARRAY[('staff'::character varying)::text, ('portal'::character varying)::text]))),
    CONSTRAINT quotes_discount_check CHECK ((discount >= (0)::numeric)),
    CONSTRAINT quotes_status_check CHECK (((status)::text = ANY (ARRAY[('draft'::character varying)::text, ('sent'::character varying)::text, ('accepted'::character varying)::text, ('rejected'::character varying)::text, ('expired'::character varying)::text, ('cancelled'::character varying)::text]))),
    CONSTRAINT quotes_subtotal_check CHECK ((subtotal >= (0)::numeric)),
    CONSTRAINT quotes_tax_check CHECK ((tax >= (0)::numeric)),
    CONSTRAINT quotes_total_check CHECK ((total >= (0)::numeric))
);

ALTER TABLE ONLY public.quotes FORCE ROW LEVEL SECURITY;


--
-- Name: recalls; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recalls (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    customer_id uuid NOT NULL,
    customer_dependent_id uuid,
    care_record_id uuid,
    source_appointment_id uuid,
    service_id uuid,
    professional_id uuid,
    label character varying(150) NOT NULL,
    due_date date NOT NULL,
    status character varying(30) DEFAULT 'pending'::character varying NOT NULL,
    notified_at timestamp with time zone,
    appointment_id uuid,
    notes text,
    closed_reason character varying(255),
    created_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    closed_at timestamp(0) with time zone,
    CONSTRAINT recalls_status_check CHECK (((status)::text = ANY (ARRAY[('pending'::character varying)::text, ('notified'::character varying)::text, ('booked'::character varying)::text, ('done'::character varying)::text, ('cancelled'::character varying)::text])))
);

ALTER TABLE ONLY public.recalls FORCE ROW LEVEL SECURITY;


--
-- Name: record_template_services; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.record_template_services (
    tenant_id uuid NOT NULL,
    record_template_id uuid NOT NULL,
    service_id uuid NOT NULL
);

ALTER TABLE ONLY public.record_template_services FORCE ROW LEVEL SECURITY;


--
-- Name: record_templates; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.record_templates (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    name character varying(150) NOT NULL,
    description character varying(255),
    fields jsonb DEFAULT '[]'::jsonb NOT NULL,
    consent_text text,
    require_consent boolean DEFAULT false NOT NULL,
    require_signature boolean DEFAULT false NOT NULL,
    is_default boolean DEFAULT false NOT NULL,
    version integer DEFAULT 1 NOT NULL,
    status character varying(30) DEFAULT 'active'::character varying NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    is_confidential boolean DEFAULT false NOT NULL
);

ALTER TABLE ONLY public.record_templates FORCE ROW LEVEL SECURITY;


--
-- Name: refund_requests; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.refund_requests (
    id uuid NOT NULL,
    tenant_id uuid NOT NULL,
    sale_id uuid NOT NULL,
    branch_id uuid,
    amount numeric(14,2) NOT NULL,
    currency character varying(3) DEFAULT 'PEN'::character varying NOT NULL,
    method character varying(20) NOT NULL,
    cash_session_id uuid,
    reason character varying(255) NOT NULL,
    status character varying(20) DEFAULT 'pending'::character varying NOT NULL,
    requested_by uuid NOT NULL,
    reviewed_by uuid,
    reviewed_at timestamp(0) with time zone,
    review_notes character varying(255),
    sale_refund_id uuid,
    created_at timestamp(0) with time zone,
    updated_at timestamp(0) with time zone,
    restock jsonb,
    CONSTRAINT refund_requests_status_check CHECK (((status)::text = ANY (ARRAY[('pending'::character varying)::text, ('approved'::character varying)::text, ('rejected'::character varying)::text])))
);

ALTER TABLE ONLY public.refund_requests FORCE ROW LEVEL SECURITY;


--
-- Name: role_permissions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.role_permissions (
    role_id uuid NOT NULL,
    permission_id uuid NOT NULL
);


--
-- Name: roles; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.roles (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid,
    name character varying(100) NOT NULL,
    slug character varying(100) NOT NULL,
    description character varying(255),
    is_system boolean DEFAULT false NOT NULL,
    permissions_seeded_at timestamp with time zone,
    scope character varying(20) DEFAULT 'tenant'::character varying NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    catalog_known jsonb,
    CONSTRAINT roles_scope_check CHECK (((scope)::text = ANY (ARRAY[('tenant'::character varying)::text, ('branch'::character varying)::text, ('own'::character varying)::text])))
);

ALTER TABLE ONLY public.roles FORCE ROW LEVEL SECURITY;


--
-- Name: room_blocks; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.room_blocks (
    id uuid NOT NULL,
    tenant_id uuid NOT NULL,
    room_id uuid NOT NULL,
    starts_at timestamp(0) with time zone NOT NULL,
    ends_at timestamp(0) with time zone NOT NULL,
    reason character varying(255) NOT NULL,
    created_by uuid,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

ALTER TABLE ONLY public.room_blocks FORCE ROW LEVEL SECURITY;


--
-- Name: rooms; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.rooms (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    branch_id uuid NOT NULL,
    name character varying(100) NOT NULL,
    description character varying(255),
    kind character varying(20) DEFAULT 'room'::character varying NOT NULL,
    parent_id uuid,
    status character varying(30) DEFAULT 'active'::character varying NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    capacity integer DEFAULT 1 NOT NULL,
    maintenance_reason character varying(255),
    maintenance_since timestamp(0) with time zone,
    space_type character varying(30),
    CONSTRAINT rooms_capacity_check CHECK (((capacity >= 1) AND (capacity <= 500))),
    CONSTRAINT rooms_kind_check CHECK (((kind)::text = ANY (ARRAY[('room'::character varying)::text, ('equipment'::character varying)::text])))
);

ALTER TABLE ONLY public.rooms FORCE ROW LEVEL SECURITY;


--
-- Name: saas_addons; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.saas_addons (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    code character varying(40) NOT NULL,
    name character varying(120) NOT NULL,
    description character varying(300),
    monthly_price numeric(12,2) DEFAULT '0'::numeric NOT NULL,
    currency character varying(3) DEFAULT 'PEN'::character varying NOT NULL,
    module_key character varying(60),
    limit_key character varying(40),
    limit_amount integer DEFAULT 0 NOT NULL,
    max_quantity smallint DEFAULT '1'::smallint NOT NULL,
    status character varying(20) DEFAULT 'inactive'::character varying NOT NULL,
    presentation_order smallint DEFAULT '0'::smallint NOT NULL,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT saas_addons_status_check CHECK (((status)::text = ANY (ARRAY[('active'::character varying)::text, ('inactive'::character varying)::text])))
);


--
-- Name: saas_announcement_dismissals; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.saas_announcement_dismissals (
    announcement_id uuid NOT NULL,
    user_id uuid NOT NULL,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);


--
-- Name: saas_announcements; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.saas_announcements (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    title character varying(150) NOT NULL,
    body text NOT NULL,
    kind character varying(20) DEFAULT 'news'::character varying NOT NULL,
    audience character varying(20) DEFAULT 'all'::character varying NOT NULL,
    plan_ids jsonb DEFAULT '[]'::jsonb NOT NULL,
    business_type_ids jsonb DEFAULT '[]'::jsonb NOT NULL,
    starts_at timestamp(0) with time zone NOT NULL,
    ends_at timestamp(0) with time zone,
    created_by uuid,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    link_url character varying(500),
    link_label character varying(60),
    published boolean DEFAULT true NOT NULL,
    CONSTRAINT saas_announcements_audience_check CHECK (((audience)::text = ANY (ARRAY[('all'::character varying)::text, ('plans'::character varying)::text, ('business_types'::character varying)::text]))),
    CONSTRAINT saas_announcements_kind_check CHECK (((kind)::text = ANY (ARRAY[('news'::character varying)::text, ('maintenance'::character varying)::text, ('important'::character varying)::text])))
);


--
-- Name: saas_cancellations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.saas_cancellations (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    subscription_id uuid NOT NULL,
    reason character varying(30) NOT NULL,
    details character varying(500),
    status character varying(20) DEFAULT 'scheduled'::character varying NOT NULL,
    offer character varying(120),
    offer_accepted boolean DEFAULT false NOT NULL,
    effective_at timestamp(0) with time zone,
    requested_by uuid,
    resumed_at timestamp(0) with time zone,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT saas_cancellations_status_check CHECK (((status)::text = ANY (ARRAY[('scheduled'::character varying)::text, ('done'::character varying)::text, ('resumed'::character varying)::text, ('kept'::character varying)::text])))
);

ALTER TABLE ONLY public.saas_cancellations FORCE ROW LEVEL SECURITY;


--
-- Name: saas_coupon_redemptions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.saas_coupon_redemptions (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    coupon_id uuid NOT NULL,
    tenant_id uuid NOT NULL,
    subscription_id uuid NOT NULL,
    code character varying(30) NOT NULL,
    percent_off numeric(5,2),
    amount_off numeric(12,2),
    plan_ids jsonb DEFAULT '[]'::jsonb NOT NULL,
    cycles_left integer NOT NULL,
    cycles_used integer DEFAULT 0 NOT NULL,
    source character varying(20) DEFAULT 'signup'::character varying NOT NULL,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

ALTER TABLE ONLY public.saas_coupon_redemptions FORCE ROW LEVEL SECURITY;


--
-- Name: saas_coupons; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.saas_coupons (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    code character varying(30) NOT NULL,
    description character varying(200),
    percent_off numeric(5,2),
    amount_off numeric(12,2),
    months integer DEFAULT 1 NOT NULL,
    max_uses integer,
    used integer DEFAULT 0 NOT NULL,
    valid_until date,
    active boolean DEFAULT true NOT NULL,
    plan_ids jsonb DEFAULT '[]'::jsonb NOT NULL,
    created_by uuid,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT saas_coupons_months_check CHECK (((months >= 1) AND (months <= 36))),
    CONSTRAINT saas_coupons_used_check CHECK (((used >= 0) AND ((max_uses IS NULL) OR (used <= max_uses)))),
    CONSTRAINT saas_coupons_value_check CHECK ((((percent_off IS NOT NULL) AND (percent_off > (0)::numeric) AND (percent_off <= (100)::numeric) AND (amount_off IS NULL)) OR ((amount_off IS NOT NULL) AND (amount_off > (0)::numeric) AND (percent_off IS NULL))))
);


--
-- Name: saas_dunning_attempts; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.saas_dunning_attempts (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    subscription_id uuid NOT NULL,
    period_end timestamp(0) with time zone NOT NULL,
    day integer NOT NULL,
    kind character varying(20) NOT NULL,
    result character varying(20) NOT NULL,
    message character varying(255),
    plan_payment_id uuid,
    actor_id uuid,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT saas_dunning_attempts_kind_check CHECK (((kind)::text = ANY (ARRAY[('retry'::character varying)::text, ('remind'::character varying)::text, ('readonly'::character varying)::text, ('cancel'::character varying)::text, ('extend'::character varying)::text])))
);

ALTER TABLE ONLY public.saas_dunning_attempts FORCE ROW LEVEL SECURITY;


--
-- Name: saas_events; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.saas_events (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    subscription_id uuid,
    type character varying(30) NOT NULL,
    plan_id uuid,
    previous_plan_id uuid,
    mrr_before numeric(14,2) DEFAULT '0'::numeric NOT NULL,
    mrr_after numeric(14,2) DEFAULT '0'::numeric NOT NULL,
    mrr_delta numeric(14,2) DEFAULT '0'::numeric NOT NULL,
    amount numeric(14,2),
    currency character varying(3) DEFAULT 'PEN'::character varying NOT NULL,
    meta jsonb DEFAULT '{}'::jsonb NOT NULL,
    occurred_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    seq bigint NOT NULL,
    CONSTRAINT saas_events_type_check CHECK (((type)::text = ANY (ARRAY[('trial'::character varying)::text, ('new'::character varying)::text, ('expansion'::character varying)::text, ('contraction'::character varying)::text, ('churn'::character varying)::text, ('reactivation'::character varying)::text, ('payment'::character varying)::text, ('cancel_scheduled'::character varying)::text, ('cancel_resumed'::character varying)::text])))
);

ALTER TABLE ONLY public.saas_events FORCE ROW LEVEL SECURITY;


--
-- Name: saas_events_seq_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.saas_events_seq_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: saas_events_seq_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.saas_events_seq_seq OWNED BY public.saas_events.seq;


--
-- Name: saas_invoice_series; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.saas_invoice_series (
    doc_type character varying(20) NOT NULL,
    serie character varying(4) NOT NULL,
    next_number integer DEFAULT 1 NOT NULL,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);


--
-- Name: saas_modules; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.saas_modules (
    key character varying(50) NOT NULL,
    name character varying(150) NOT NULL,
    is_core boolean DEFAULT false NOT NULL,
    sort_order integer DEFAULT 0 NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    group_key character varying(50),
    group_title character varying(80),
    group_sort integer DEFAULT 0 NOT NULL,
    hint text,
    off_effect text
);


--
-- Name: saas_payment_methods; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.saas_payment_methods (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    subscription_id uuid,
    provider character varying(40) NOT NULL,
    customer_ref character varying(190),
    card_ref character varying(190) NOT NULL,
    brand character varying(40),
    last4 character varying(4),
    status character varying(20) DEFAULT 'active'::character varying NOT NULL,
    created_by uuid,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

ALTER TABLE ONLY public.saas_payment_methods FORCE ROW LEVEL SECURITY;


--
-- Name: saas_plans; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.saas_plans (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    name character varying(100) NOT NULL,
    slug character varying(100) NOT NULL,
    code_internal character varying(50),
    description text,
    price_monthly numeric(14,2) DEFAULT 0 NOT NULL,
    price_yearly numeric(14,2) DEFAULT 0 NOT NULL,
    currency character varying(10) DEFAULT 'PEN'::character varying NOT NULL,
    trial_config jsonb DEFAULT '{}'::jsonb NOT NULL,
    subscription_config jsonb DEFAULT '{}'::jsonb NOT NULL,
    modules jsonb DEFAULT '{}'::jsonb NOT NULL,
    limits jsonb DEFAULT '{}'::jsonb NOT NULL,
    consumption jsonb DEFAULT '{}'::jsonb NOT NULL,
    support jsonb DEFAULT '{}'::jsonb NOT NULL,
    features jsonb DEFAULT '{}'::jsonb NOT NULL,
    status character varying(30) DEFAULT 'active'::character varying NOT NULL,
    presentation_order integer DEFAULT 1 NOT NULL,
    is_public_catalog boolean DEFAULT true NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    is_popular boolean DEFAULT false NOT NULL,
    tagline character varying(160),
    CONSTRAINT saas_plans_price_monthly_check CHECK ((price_monthly >= (0)::numeric)),
    CONSTRAINT saas_plans_price_yearly_check CHECK ((price_yearly >= (0)::numeric))
);


--
-- Name: saas_referrals; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.saas_referrals (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    referrer_tenant_id uuid NOT NULL,
    referred_tenant_id uuid NOT NULL,
    code character varying(12) NOT NULL,
    status character varying(20) DEFAULT 'pending'::character varying NOT NULL,
    reward_kind character varying(20),
    reward_value numeric(8,2),
    reward_note character varying(255),
    rewarded_at timestamp(0) with time zone,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT saas_referrals_status_check CHECK (((status)::text = ANY (ARRAY[('pending'::character varying)::text, ('rewarded'::character varying)::text, ('void'::character varying)::text])))
);


--
-- Name: saas_support_messages; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.saas_support_messages (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    ticket_id uuid NOT NULL,
    tenant_id uuid NOT NULL,
    author_id uuid,
    side character varying(10) NOT NULL,
    body text NOT NULL,
    attachment_path character varying(255),
    attachment_name character varying(150),
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT saas_support_messages_side_check CHECK (((side)::text = ANY (ARRAY[('tenant'::character varying)::text, ('platform'::character varying)::text])))
);

ALTER TABLE ONLY public.saas_support_messages FORCE ROW LEVEL SECURITY;


--
-- Name: saas_support_sessions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.saas_support_sessions (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    platform_user_id uuid,
    as_user_id uuid,
    token_id bigint,
    reason character varying(500) NOT NULL,
    ticket_id uuid,
    started_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    expires_at timestamp(0) with time zone,
    ended_at timestamp(0) with time zone
);

ALTER TABLE ONLY public.saas_support_sessions FORCE ROW LEVEL SECURITY;


--
-- Name: saas_support_tickets; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.saas_support_tickets (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    code character varying(20) NOT NULL,
    subject character varying(150) NOT NULL,
    topic character varying(30) DEFAULT 'other'::character varying NOT NULL,
    priority character varying(10) DEFAULT 'normal'::character varying NOT NULL,
    status character varying(20) DEFAULT 'open'::character varying NOT NULL,
    created_by uuid,
    assigned_to uuid,
    access_until timestamp(0) with time zone,
    due_at timestamp(0) with time zone,
    first_response_at timestamp(0) with time zone,
    resolved_at timestamp(0) with time zone,
    last_message_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT saas_support_tickets_priority_check CHECK (((priority)::text = ANY (ARRAY[('low'::character varying)::text, ('normal'::character varying)::text, ('high'::character varying)::text, ('urgent'::character varying)::text]))),
    CONSTRAINT saas_support_tickets_status_check CHECK (((status)::text = ANY (ARRAY[('open'::character varying)::text, ('in_progress'::character varying)::text, ('waiting'::character varying)::text, ('resolved'::character varying)::text])))
);

ALTER TABLE ONLY public.saas_support_tickets FORCE ROW LEVEL SECURITY;


--
-- Name: sale_items; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.sale_items (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    sale_id uuid NOT NULL,
    item_type character varying(30) NOT NULL,
    reference_id uuid,
    description character varying(255) NOT NULL,
    quantity numeric(14,4) NOT NULL,
    unit_price numeric(14,2) NOT NULL,
    discount numeric(14,2) DEFAULT 0 NOT NULL,
    total numeric(14,2) NOT NULL,
    professional_id uuid,
    appointment_id uuid,
    "position" integer DEFAULT 0 NOT NULL,
    details jsonb,
    tax_kind character varying(12),
    tax_rate numeric(5,2),
    CONSTRAINT sale_items_discount_check CHECK ((discount >= (0)::numeric)),
    CONSTRAINT sale_items_quantity_check CHECK ((quantity > (0)::numeric)),
    CONSTRAINT sale_items_tax_kind_check CHECK (((tax_kind IS NULL) OR ((tax_kind)::text = ANY (ARRAY[('taxed'::character varying)::text, ('exonerated'::character varying)::text, ('unaffected'::character varying)::text])))),
    CONSTRAINT sale_items_total_check CHECK ((total >= (0)::numeric)),
    CONSTRAINT sale_items_unit_price_check CHECK ((unit_price >= (0)::numeric))
);

ALTER TABLE ONLY public.sale_items FORCE ROW LEVEL SECURITY;


--
-- Name: sale_refunds; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.sale_refunds (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    sale_id uuid NOT NULL,
    amount numeric(14,2) NOT NULL,
    method character varying(30) NOT NULL,
    reason character varying(255) NOT NULL,
    payment_id uuid,
    invoice_id uuid,
    created_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT sale_refunds_amount_check CHECK ((amount > (0)::numeric))
);

ALTER TABLE ONLY public.sale_refunds FORCE ROW LEVEL SECURITY;


--
-- Name: sales; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.sales (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    branch_id uuid NOT NULL,
    customer_id uuid,
    appointment_id uuid,
    code character varying(30) NOT NULL,
    status character varying(30) DEFAULT 'pending'::character varying NOT NULL,
    subtotal numeric(14,2) DEFAULT 0 NOT NULL,
    discount numeric(14,2) DEFAULT 0 NOT NULL,
    tax numeric(14,2) DEFAULT 0 NOT NULL,
    tip numeric(14,2) DEFAULT 0 NOT NULL,
    total numeric(14,2) DEFAULT 0 NOT NULL,
    paid numeric(14,2) DEFAULT 0 NOT NULL,
    balance numeric(14,2) DEFAULT 0 NOT NULL,
    tax_rate numeric(5,2) DEFAULT 18 NOT NULL,
    prices_include_tax boolean DEFAULT true NOT NULL,
    notes character varying(500),
    void_reason character varying(255),
    deposit_outcome character varying(20),
    created_by uuid,
    paid_at timestamp with time zone,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    currency character(3) DEFAULT 'PEN'::bpchar NOT NULL,
    converted_from character(3),
    exchange_rate numeric(18,8),
    manual_discount numeric(14,2) DEFAULT '0'::numeric NOT NULL,
    discount_reason character varying(255),
    discount_by uuid,
    tax_detail jsonb,
    tip_professional_id uuid,
    CONSTRAINT sales_deposit_outcome_check CHECK (((deposit_outcome)::text = ANY (ARRAY[('refund_due'::character varying)::text, ('retained'::character varying)::text, ('refunded'::character varying)::text, ('credited'::character varying)::text]))),
    CONSTRAINT sales_discount_check CHECK ((discount >= (0)::numeric)),
    CONSTRAINT sales_manual_discount_check CHECK ((manual_discount >= (0)::numeric)),
    CONSTRAINT sales_status_check CHECK (((status)::text = ANY (ARRAY[('pending'::character varying)::text, ('partial'::character varying)::text, ('paid'::character varying)::text, ('void'::character varying)::text, ('partially_refunded'::character varying)::text, ('refunded'::character varying)::text]))),
    CONSTRAINT sales_subtotal_check CHECK ((subtotal >= (0)::numeric)),
    CONSTRAINT sales_tax_check CHECK ((tax >= (0)::numeric)),
    CONSTRAINT sales_tip_check CHECK ((tip >= (0)::numeric)),
    CONSTRAINT sales_total_check CHECK ((total >= (0)::numeric))
);

ALTER TABLE ONLY public.sales FORCE ROW LEVEL SECURITY;


--
-- Name: sample_records; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.sample_records (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    table_name character varying(60) NOT NULL,
    record_id uuid NOT NULL,
    "position" integer DEFAULT 0 NOT NULL,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

ALTER TABLE ONLY public.sample_records FORCE ROW LEVEL SECURITY;


--
-- Name: service_branch_prices; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.service_branch_prices (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    service_id uuid NOT NULL,
    branch_id uuid NOT NULL,
    price numeric(14,2) NOT NULL,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT service_branch_prices_price_check CHECK ((price >= (0)::numeric))
);

ALTER TABLE ONLY public.service_branch_prices FORCE ROW LEVEL SECURITY;


--
-- Name: service_branches; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.service_branches (
    tenant_id uuid NOT NULL,
    service_id uuid NOT NULL,
    branch_id uuid NOT NULL
);

ALTER TABLE ONLY public.service_branches FORCE ROW LEVEL SECURITY;


--
-- Name: service_categories; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.service_categories (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    name character varying(120) NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    color character varying(7)
);

ALTER TABLE ONLY public.service_categories FORCE ROW LEVEL SECURITY;


--
-- Name: service_professionals; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.service_professionals (
    tenant_id uuid NOT NULL,
    service_id uuid NOT NULL,
    professional_id uuid NOT NULL
);

ALTER TABLE ONLY public.service_professionals FORCE ROW LEVEL SECURITY;


--
-- Name: service_rooms; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.service_rooms (
    tenant_id uuid NOT NULL,
    service_id uuid NOT NULL,
    room_id uuid NOT NULL,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

ALTER TABLE ONLY public.service_rooms FORCE ROW LEVEL SECURITY;


--
-- Name: service_supplies; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.service_supplies (
    tenant_id uuid NOT NULL,
    service_id uuid NOT NULL,
    product_id uuid NOT NULL,
    quantity numeric(14,4) NOT NULL,
    CONSTRAINT service_supplies_quantity_check CHECK ((quantity > (0)::numeric))
);

ALTER TABLE ONLY public.service_supplies FORCE ROW LEVEL SECURITY;


--
-- Name: services; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.services (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    category_id uuid,
    name character varying(150) NOT NULL,
    duration_minutes integer NOT NULL,
    buffer_before_minutes integer DEFAULT 0 NOT NULL,
    buffer_after_minutes integer DEFAULT 0 NOT NULL,
    price numeric(14,2) DEFAULT 0 NOT NULL,
    code character varying(30),
    requires_deposit boolean DEFAULT false NOT NULL,
    deposit_type character varying(10) DEFAULT 'percent'::character varying NOT NULL,
    deposit_value numeric(14,2) DEFAULT 30 NOT NULL,
    online_booking boolean DEFAULT true NOT NULL,
    is_virtual boolean DEFAULT false NOT NULL,
    kind character varying(20) DEFAULT 'individual'::character varying NOT NULL,
    capacity integer DEFAULT 1 NOT NULL,
    recall_label character varying(150),
    recall_days integer,
    recall_service_id uuid,
    status_id uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    video_url character varying(500),
    description text,
    requires_record boolean DEFAULT false NOT NULL,
    tax_mode character varying(12),
    tax_rate numeric(5,2),
    CONSTRAINT services_buffer_after_minutes_check CHECK ((buffer_after_minutes >= 0)),
    CONSTRAINT services_buffer_before_minutes_check CHECK ((buffer_before_minutes >= 0)),
    CONSTRAINT services_capacity_check CHECK ((capacity >= 1)),
    CONSTRAINT services_check CHECK ((((kind)::text = 'group'::text) OR (capacity = 1))),
    CONSTRAINT services_check1 CHECK (((recall_label IS NULL) = (recall_days IS NULL))),
    CONSTRAINT services_deposit_type_check CHECK (((deposit_type)::text = ANY (ARRAY[('percent'::character varying)::text, ('amount'::character varying)::text]))),
    CONSTRAINT services_deposit_value_check CHECK ((deposit_value >= (0)::numeric)),
    CONSTRAINT services_duration_minutes_check CHECK ((duration_minutes > 0)),
    CONSTRAINT services_kind_check CHECK (((kind)::text = ANY (ARRAY[('individual'::character varying)::text, ('group'::character varying)::text]))),
    CONSTRAINT services_price_check CHECK ((price >= (0)::numeric)),
    CONSTRAINT services_recall_days_check CHECK ((recall_days > 0)),
    CONSTRAINT services_tax_mode_check CHECK (((tax_mode IS NULL) OR ((tax_mode)::text = ANY (ARRAY[('exonerated'::character varying)::text, ('unaffected'::character varying)::text, ('custom'::character varying)::text])))),
    CONSTRAINT services_tax_rate_check CHECK (((tax_rate IS NULL) OR ((tax_rate >= (0)::numeric) AND (tax_rate <= (100)::numeric))))
);

ALTER TABLE ONLY public.services FORCE ROW LEVEL SECURITY;


--
-- Name: sessions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.sessions (
    id character varying(255) NOT NULL,
    user_id uuid,
    ip_address character varying(45),
    user_agent text,
    payload text NOT NULL,
    last_activity integer NOT NULL
);


--
-- Name: slot_holds; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.slot_holds (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    branch_id uuid NOT NULL,
    service_id uuid NOT NULL,
    professional_id uuid NOT NULL,
    customer_id uuid,
    token character varying(64) NOT NULL,
    starts_at timestamp(0) with time zone NOT NULL,
    ends_at timestamp(0) with time zone NOT NULL,
    held_until timestamp(0) with time zone NOT NULL,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

ALTER TABLE ONLY public.slot_holds FORCE ROW LEVEL SECURITY;


--
-- Name: specialties; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.specialties (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    name character varying(150) NOT NULL,
    description character varying(255),
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL
);

ALTER TABLE ONLY public.specialties FORCE ROW LEVEL SECURITY;


--
-- Name: status_modules; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.status_modules (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    name character varying(100) NOT NULL,
    description character varying(255),
    created_at timestamp with time zone DEFAULT now() NOT NULL
);


--
-- Name: statuses; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.statuses (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid,
    module_id uuid NOT NULL,
    name character varying(100) NOT NULL,
    slug character varying(100) NOT NULL,
    color character varying(7) DEFAULT '#022340'::character varying,
    is_default boolean DEFAULT false NOT NULL,
    sort_order integer DEFAULT 0 NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL
);

ALTER TABLE ONLY public.statuses FORCE ROW LEVEL SECURITY;


--
-- Name: stock_balances; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.stock_balances (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    warehouse_id uuid NOT NULL,
    product_id uuid NOT NULL,
    quantity numeric(14,4) DEFAULT 0 NOT NULL,
    in_transit numeric(14,4) DEFAULT 0 NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT stock_balances_in_transit_check CHECK ((in_transit >= (0)::numeric))
);

ALTER TABLE ONLY public.stock_balances FORCE ROW LEVEL SECURITY;


--
-- Name: stock_transfer_items; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.stock_transfer_items (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    stock_transfer_id uuid NOT NULL,
    product_id uuid NOT NULL,
    quantity numeric(14,4) NOT NULL,
    received_quantity numeric(14,4) DEFAULT 0 NOT NULL,
    CONSTRAINT stock_transfer_items_quantity_check CHECK ((quantity > (0)::numeric)),
    CONSTRAINT stock_transfer_items_received_quantity_check CHECK ((received_quantity >= (0)::numeric))
);

ALTER TABLE ONLY public.stock_transfer_items FORCE ROW LEVEL SECURITY;


--
-- Name: stock_transfers; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.stock_transfers (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    code character varying(50) NOT NULL,
    from_warehouse_id uuid NOT NULL,
    to_warehouse_id uuid NOT NULL,
    status character varying(30) DEFAULT 'draft'::character varying NOT NULL,
    notes text,
    created_by uuid,
    received_by uuid,
    sent_at timestamp with time zone,
    received_at timestamp with time zone,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT stock_transfers_check CHECK ((from_warehouse_id <> to_warehouse_id)),
    CONSTRAINT stock_transfers_status_check CHECK (((status)::text = ANY (ARRAY[('draft'::character varying)::text, ('in_transit'::character varying)::text, ('received'::character varying)::text, ('cancelled'::character varying)::text])))
);

ALTER TABLE ONLY public.stock_transfers FORCE ROW LEVEL SECURITY;


--
-- Name: subscription_invoices; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.subscription_invoices (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    subscription_id uuid NOT NULL,
    tenant_id uuid NOT NULL,
    status_id uuid NOT NULL,
    amount numeric(12,2) NOT NULL,
    currency character varying(3) DEFAULT 'PEN'::character varying NOT NULL,
    billing_reason character varying(50),
    invoice_date timestamp with time zone DEFAULT now() NOT NULL,
    due_date timestamp with time zone,
    paid_at timestamp with time zone,
    external_invoice_id character varying(255),
    period_start timestamp with time zone,
    period_end timestamp with time zone,
    notes character varying(255),
    hosted_invoice_url text,
    pdf_url text,
    created_at timestamp with time zone DEFAULT now(),
    updated_at timestamp with time zone DEFAULT now(),
    doc_type character varying(20),
    serie character varying(4),
    number integer,
    customer_doc_type character varying(30),
    customer_doc_number character varying(20),
    customer_name character varying(200),
    customer_address character varying(255),
    tax numeric(12,2),
    provider character varying(30),
    simulated boolean DEFAULT false NOT NULL,
    sunat_status character varying(20),
    sunat_message character varying(255),
    external_doc_id character varying(190),
    doc_pdf_url character varying(500),
    send_attempts smallint DEFAULT '0'::smallint NOT NULL,
    next_attempt_at timestamp(0) with time zone,
    issued_at timestamp(0) with time zone,
    list_amount numeric(12,2)
);

ALTER TABLE ONLY public.subscription_invoices FORCE ROW LEVEL SECURITY;


--
-- Name: subscriptions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.subscriptions (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    plan_id uuid NOT NULL,
    status character varying(30) DEFAULT 'trialing'::character varying NOT NULL,
    billing_cycle character varying(20) DEFAULT 'monthly'::character varying NOT NULL,
    starts_at timestamp with time zone NOT NULL,
    ends_at timestamp with time zone,
    trial_ends_at timestamp with time zone,
    canceled_at timestamp with time zone,
    external_provider character varying(50),
    external_subscription_id character varying(190),
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    requires_card boolean DEFAULT false NOT NULL,
    card_status character varying(20),
    card_brand character varying(40),
    card_last4 character varying(4),
    card_authorized_at timestamp(0) with time zone,
    last_charge_failed_at timestamp(0) with time zone,
    pending_plan_id uuid,
    pending_billing_cycle character varying(20),
    grace_extra_days integer DEFAULT 0 NOT NULL,
    cancel_at timestamp(0) with time zone,
    discount_percent numeric(5,2) DEFAULT '0'::numeric NOT NULL,
    discount_cycles integer DEFAULT 0 NOT NULL,
    card_exp_month smallint,
    card_exp_year smallint,
    card_expiry_notice character varying(40)
);

ALTER TABLE ONLY public.subscriptions FORCE ROW LEVEL SECURITY;


--
-- Name: suppliers; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.suppliers (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    type_document_id uuid,
    document_number character varying(30),
    name character varying(200) NOT NULL,
    contact_name character varying(150),
    email character varying(250),
    phone character varying(50),
    address character varying(255),
    status character varying(30) DEFAULT 'active'::character varying NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL
);

ALTER TABLE ONLY public.suppliers FORCE ROW LEVEL SECURITY;


--
-- Name: surveys; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.surveys (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    appointment_id uuid NOT NULL,
    customer_id uuid NOT NULL,
    professional_id uuid,
    service_id uuid,
    branch_id uuid,
    token character varying(64) NOT NULL,
    status character varying(20) DEFAULT 'scheduled'::character varying NOT NULL,
    skip_reason character varying(255),
    send_at timestamp with time zone NOT NULL,
    sent_at timestamp with time zone,
    expires_at timestamp with time zone NOT NULL,
    message_id uuid,
    answered_at timestamp with time zone,
    score smallint,
    comment text,
    publish_consent boolean DEFAULT false NOT NULL,
    published boolean DEFAULT false NOT NULL,
    published_at timestamp with time zone,
    published_by uuid,
    hidden_at timestamp with time zone,
    hidden_by uuid,
    reply text,
    replied_at timestamp with time zone,
    replied_by uuid,
    google_invited boolean DEFAULT false NOT NULL,
    google_clicked_at timestamp with time zone,
    follow_up character varying(20),
    follow_up_note character varying(1000),
    follow_up_by uuid,
    follow_up_at timestamp with time zone,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    photo_path character varying(255),
    CONSTRAINT surveys_follow_up_check CHECK (((follow_up IS NULL) OR ((follow_up)::text = ANY (ARRAY[('pending'::character varying)::text, ('contacted'::character varying)::text, ('resolved'::character varying)::text])))),
    CONSTRAINT surveys_publish_check CHECK (((NOT published) OR publish_consent)),
    CONSTRAINT surveys_score_check CHECK (((score IS NULL) OR ((score >= 0) AND (score <= 10)))),
    CONSTRAINT surveys_status_check CHECK (((status)::text = ANY (ARRAY[('scheduled'::character varying)::text, ('sent'::character varying)::text, ('answered'::character varying)::text, ('skipped'::character varying)::text, ('expired'::character varying)::text])))
);

ALTER TABLE ONLY public.surveys FORCE ROW LEVEL SECURITY;


--
-- Name: tenant_addons; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.tenant_addons (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    addon_id uuid NOT NULL,
    quantity smallint DEFAULT '1'::smallint NOT NULL,
    monthly_price numeric(12,2) DEFAULT '0'::numeric NOT NULL,
    status character varying(20) DEFAULT 'active'::character varying NOT NULL,
    plan_payment_id uuid,
    requested_by uuid,
    since timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    ends_at timestamp(0) with time zone,
    removed_at timestamp(0) with time zone,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    removed_reason character varying(20),
    CONSTRAINT tenant_addons_status_check CHECK (((status)::text = ANY (ARRAY[('pending'::character varying)::text, ('active'::character varying)::text, ('removed'::character varying)::text])))
);

ALTER TABLE ONLY public.tenant_addons FORCE ROW LEVEL SECURITY;


--
-- Name: tenant_contacts; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.tenant_contacts (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    user_id uuid,
    first_name character varying(250) NOT NULL,
    last_name character varying(250) NOT NULL,
    email character varying(250) NOT NULL,
    phone character varying(50),
    "position" character varying(150),
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL
);

ALTER TABLE ONLY public.tenant_contacts FORCE ROW LEVEL SECURITY;


--
-- Name: tenant_integrations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.tenant_integrations (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    kind character varying(30) NOT NULL,
    provider character varying(40) DEFAULT 'simulated'::character varying NOT NULL,
    mode character varying(20) DEFAULT 'simulated'::character varying NOT NULL,
    credentials text,
    settings jsonb DEFAULT '{}'::jsonb NOT NULL,
    status character varying(20) DEFAULT 'active'::character varying NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT tenant_integrations_kind_check CHECK (((kind)::text = ANY (ARRAY[('payments'::character varying)::text, ('invoicing'::character varying)::text, ('messaging'::character varying)::text, ('email'::character varying)::text, ('whatsapp'::character varying)::text, ('transfer'::character varying)::text, ('ai'::character varying)::text, ('sms'::character varying)::text]))),
    CONSTRAINT tenant_integrations_mode_check CHECK (((mode)::text = ANY (ARRAY[('simulated'::character varying)::text, ('sandbox'::character varying)::text, ('production'::character varying)::text])))
);

ALTER TABLE ONLY public.tenant_integrations FORCE ROW LEVEL SECURITY;


--
-- Name: tenant_sequences; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.tenant_sequences (
    tenant_id uuid NOT NULL,
    key character varying(60) NOT NULL,
    next_value bigint DEFAULT 1 NOT NULL
);

ALTER TABLE ONLY public.tenant_sequences FORCE ROW LEVEL SECURITY;


--
-- Name: tenant_settings; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.tenant_settings (
    tenant_id uuid NOT NULL,
    vocabulary jsonb DEFAULT '{}'::jsonb NOT NULL,
    modules_off jsonb DEFAULT '[]'::jsonb NOT NULL,
    rules jsonb DEFAULT '{}'::jsonb NOT NULL,
    brand_color character varying(7),
    logo_url character varying(255),
    allow_customer_signup boolean DEFAULT true NOT NULL,
    appointment_statuses jsonb DEFAULT '{}'::jsonb NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    branding jsonb DEFAULT '{}'::jsonb NOT NULL,
    booking_page jsonb,
    onboarding_hidden_at timestamp(0) with time zone,
    marketplace jsonb DEFAULT '{}'::jsonb NOT NULL
);

ALTER TABLE ONLY public.tenant_settings FORCE ROW LEVEL SECURITY;


--
-- Name: tenants; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.tenants (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    name character varying(150) NOT NULL,
    slug character varying(100) NOT NULL,
    code character(8) NOT NULL,
    business_type_id uuid,
    timezone character varying(64) DEFAULT 'America/Lima'::character varying NOT NULL,
    status character varying(30) DEFAULT 'active'::character varying NOT NULL,
    suspension_reason character varying(255),
    modules_off jsonb DEFAULT '[]'::jsonb NOT NULL,
    business_profile jsonb,
    business_profile_synced_at timestamp with time zone,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    deleted_at timestamp with time zone,
    referral_code character varying(12),
    billing jsonb,
    data_purged_at timestamp(0) with time zone,
    deletion_requested_at timestamp(0) with time zone,
    delete_on timestamp(0) with time zone,
    deletion_reason character varying(500),
    deletion_requested_by uuid,
    restoring_since timestamp with time zone,
    CONSTRAINT tenants_code_check CHECK ((code ~ '^[0-9]{8}$'::text))
);


--
-- Name: type_documents; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.type_documents (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    name character varying(250) NOT NULL,
    length integer,
    minimum integer,
    value character varying(5),
    status smallint NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL
);


--
-- Name: units; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.units (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid,
    name character varying(80) NOT NULL,
    abbreviation character varying(15) NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL
);

ALTER TABLE ONLY public.units FORCE ROW LEVEL SECURITY;


--
-- Name: user_notifications; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.user_notifications (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid,
    user_id uuid NOT NULL,
    type character varying(60) NOT NULL,
    title character varying(190) NOT NULL,
    body character varying(500),
    link character varying(255),
    entity_type character varying(50),
    entity_id uuid,
    dedupe_key character varying(190),
    read_at timestamp with time zone,
    created_at timestamp with time zone DEFAULT now() NOT NULL
);

ALTER TABLE ONLY public.user_notifications FORCE ROW LEVEL SECURITY;


--
-- Name: user_permissions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.user_permissions (
    tenant_id uuid NOT NULL,
    user_id uuid NOT NULL,
    permission_id uuid NOT NULL,
    granted boolean NOT NULL,
    created_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL
);

ALTER TABLE ONLY public.user_permissions FORCE ROW LEVEL SECURITY;


--
-- Name: user_roles; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.user_roles (
    tenant_id uuid,
    user_id uuid NOT NULL,
    role_id uuid NOT NULL
);

ALTER TABLE ONLY public.user_roles FORCE ROW LEVEL SECURITY;


--
-- Name: users; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.users (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid,
    first_name character varying(100) NOT NULL,
    last_name character varying(100) NOT NULL,
    email character varying(190) NOT NULL,
    password_hash character varying(255) NOT NULL,
    phone character varying(30),
    avatar_url character varying(255),
    is_owner boolean DEFAULT false NOT NULL,
    status character varying(30) DEFAULT 'active'::character varying NOT NULL,
    email_verified_at timestamp with time zone,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    branch_id uuid,
    last_login_at timestamp(0) with time zone,
    mfa_mode character varying(10),
    failed_logins smallint DEFAULT '0'::smallint NOT NULL,
    locked_until timestamp(0) with time zone,
    must_change_password boolean DEFAULT false NOT NULL,
    notice_settings jsonb,
    extra_branch_ids jsonb DEFAULT '[]'::jsonb NOT NULL,
    theme character varying(10)
);

ALTER TABLE ONLY public.users FORCE ROW LEVEL SECURITY;


--
-- Name: waitlist_entries; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.waitlist_entries (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    branch_id uuid NOT NULL,
    customer_id uuid NOT NULL,
    customer_dependent_id uuid,
    service_id uuid NOT NULL,
    professional_id uuid,
    date_from date NOT NULL,
    date_to date,
    time_from time without time zone,
    time_to time without time zone,
    notes text,
    status character varying(30) DEFAULT 'waiting'::character varying NOT NULL,
    priority integer DEFAULT 0 NOT NULL,
    notified_at timestamp with time zone,
    expires_at timestamp with time zone,
    appointment_id uuid,
    created_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    windows jsonb,
    CONSTRAINT waitlist_entries_check CHECK (((date_to IS NULL) OR (date_to >= date_from))),
    CONSTRAINT waitlist_entries_check1 CHECK (((time_to IS NULL) OR (time_from IS NULL) OR (time_to > time_from))),
    CONSTRAINT waitlist_entries_status_check CHECK (((status)::text = ANY (ARRAY[('waiting'::character varying)::text, ('notified'::character varying)::text, ('booked'::character varying)::text, ('expired'::character varying)::text, ('cancelled'::character varying)::text])))
);

ALTER TABLE ONLY public.waitlist_entries FORCE ROW LEVEL SECURITY;


--
-- Name: waitlist_offers; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.waitlist_offers (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    waitlist_entry_id uuid NOT NULL,
    appointment_id uuid NOT NULL,
    status character varying(20) DEFAULT 'open'::character varying NOT NULL,
    notified_at timestamp with time zone DEFAULT now() NOT NULL,
    expires_at timestamp with time zone NOT NULL,
    closed_at timestamp with time zone,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT waitlist_offers_status_check CHECK (((status)::text = ANY (ARRAY[('open'::character varying)::text, ('expired'::character varying)::text, ('booked'::character varying)::text, ('void'::character varying)::text])))
);

ALTER TABLE ONLY public.waitlist_offers FORCE ROW LEVEL SECURITY;


--
-- Name: walkin_entries; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.walkin_entries (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    branch_id uuid NOT NULL,
    customer_id uuid NOT NULL,
    customer_dependent_id uuid,
    service_id uuid NOT NULL,
    professional_id uuid,
    appointment_id uuid,
    ticket character varying(20) NOT NULL,
    status character varying(20) DEFAULT 'waiting'::character varying NOT NULL,
    source character varying(20) DEFAULT 'staff'::character varying NOT NULL,
    notes text,
    waited_minutes integer,
    arrived_at timestamp with time zone DEFAULT now() NOT NULL,
    served_at timestamp with time zone,
    done_at timestamp with time zone,
    left_at timestamp with time zone,
    created_by uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT walkin_entries_source_check CHECK (((source)::text = ANY (ARRAY[('staff'::character varying)::text, ('kiosk'::character varying)::text]))),
    CONSTRAINT walkin_entries_status_check CHECK (((status)::text = ANY (ARRAY[('waiting'::character varying)::text, ('serving'::character varying)::text, ('done'::character varying)::text, ('left'::character varying)::text])))
);

ALTER TABLE ONLY public.walkin_entries FORCE ROW LEVEL SECURITY;


--
-- Name: warehouses; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.warehouses (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    branch_id uuid,
    name character varying(150) NOT NULL,
    is_default boolean DEFAULT false NOT NULL,
    status character varying(30) DEFAULT 'active'::character varying NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL
);

ALTER TABLE ONLY public.warehouses FORCE ROW LEVEL SECURITY;


--
-- Name: web_lead_events; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.web_lead_events (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    lead_id uuid NOT NULL,
    kind character varying(10) NOT NULL,
    from_stage character varying(20),
    to_stage character varying(20),
    body text,
    user_id uuid,
    user_name character varying(150),
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);


--
-- Name: web_leads; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.web_leads (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid,
    name character varying(150) NOT NULL,
    email character varying(190),
    phone character varying(30),
    business character varying(200),
    business_type character varying(50),
    professionals integer,
    source character varying(20) NOT NULL,
    utm jsonb DEFAULT '{}'::jsonb NOT NULL,
    stage character varying(20) DEFAULT 'new'::character varying NOT NULL,
    coupon character varying(30),
    lost_reason character varying(200),
    trial_at timestamp(0) with time zone,
    paid_at timestamp(0) with time zone,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    heard_from character varying(40),
    CONSTRAINT web_leads_stage_check CHECK (((stage)::text = ANY (ARRAY[('new'::character varying)::text, ('contacted'::character varying)::text, ('trial'::character varying)::text, ('paid'::character varying)::text, ('lost'::character varying)::text])))
);

ALTER TABLE ONLY public.web_leads FORCE ROW LEVEL SECURITY;


--
-- Name: web_posts; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.web_posts (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    slug character varying(90) NOT NULL,
    title character varying(160) NOT NULL,
    excerpt character varying(300),
    body text NOT NULL,
    business_type character varying(50),
    seo_title character varying(120),
    seo_description character varying(300),
    cover_path character varying(255),
    status character varying(20) DEFAULT 'draft'::character varying NOT NULL,
    published_at timestamp(0) with time zone,
    author character varying(150),
    created_by uuid,
    created_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    keyword character varying(80),
    views integer DEFAULT 0 NOT NULL,
    CONSTRAINT web_posts_status_check CHECK (((status)::text = ANY (ARRAY[('draft'::character varying)::text, ('published'::character varying)::text])))
);


--
-- Name: web_visits; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.web_visits (
    day date NOT NULL,
    page character varying(20) NOT NULL,
    source character varying(40) NOT NULL,
    business_type character varying(50) DEFAULT ''::character varying NOT NULL,
    visits integer DEFAULT 0 NOT NULL
);


--
-- Name: webhook_deliveries; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.webhook_deliveries (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    webhook_id uuid NOT NULL,
    event_id uuid NOT NULL,
    event character varying(60) NOT NULL,
    payload jsonb NOT NULL,
    status character varying(20) DEFAULT 'pending'::character varying NOT NULL,
    attempts integer DEFAULT 0 NOT NULL,
    next_attempt_at timestamp(0) with time zone,
    response_code integer,
    response_body character varying(1000),
    error character varying(500),
    duration_ms integer,
    delivered_at timestamp(0) with time zone,
    created_at timestamp(0) with time zone,
    updated_at timestamp(0) with time zone,
    CONSTRAINT webhook_deliveries_status_check CHECK (((status)::text = ANY (ARRAY[('pending'::character varying)::text, ('retrying'::character varying)::text, ('sent'::character varying)::text, ('failed'::character varying)::text])))
);

ALTER TABLE ONLY public.webhook_deliveries FORCE ROW LEVEL SECURITY;


--
-- Name: webhook_endpoints; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.webhook_endpoints (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    url character varying(500) NOT NULL,
    description character varying(150),
    events jsonb DEFAULT '[]'::jsonb NOT NULL,
    secret text NOT NULL,
    active boolean DEFAULT true NOT NULL,
    created_by uuid,
    created_at timestamp(0) with time zone,
    updated_at timestamp(0) with time zone
);

ALTER TABLE ONLY public.webhook_endpoints FORCE ROW LEVEL SECURITY;


--
-- Name: whatsapp_conversations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.whatsapp_conversations (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    customer_id uuid,
    phone character varying(30),
    contact_name character varying(190),
    status character varying(20) DEFAULT 'open'::character varying NOT NULL,
    handoff_reason character varying(255),
    handoff_at timestamp(0) with time zone,
    last_inbound_at timestamp(0) with time zone,
    last_message_at timestamp(0) with time zone,
    unread integer DEFAULT 0 NOT NULL,
    created_at timestamp(0) with time zone,
    updated_at timestamp(0) with time zone,
    assistant_started_at timestamp(0) with time zone,
    handoff_summary text,
    channel character varying(10) DEFAULT 'whatsapp'::character varying NOT NULL,
    email character varying(190),
    subject character varying(255),
    CONSTRAINT whatsapp_conversations_channel_check CHECK (((channel)::text = ANY ((ARRAY['whatsapp'::character varying, 'email'::character varying])::text[]))),
    CONSTRAINT whatsapp_conversations_status_check CHECK (((status)::text = ANY (ARRAY[('open'::character varying)::text, ('needs_human'::character varying)::text, ('closed'::character varying)::text])))
);

ALTER TABLE ONLY public.whatsapp_conversations FORCE ROW LEVEL SECURITY;


--
-- Name: whatsapp_messages; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.whatsapp_messages (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    conversation_id uuid NOT NULL,
    direction character varying(3) NOT NULL,
    type character varying(20) DEFAULT 'text'::character varying NOT NULL,
    body text NOT NULL,
    template character varying(120),
    status character varying(20) NOT NULL,
    provider_message_id character varying(190),
    message_id uuid,
    sent_by uuid,
    by_assistant boolean DEFAULT false NOT NULL,
    error character varying(500),
    sent_at timestamp(0) with time zone,
    delivered_at timestamp(0) with time zone,
    read_at timestamp(0) with time zone,
    created_at timestamp(0) with time zone,
    updated_at timestamp(0) with time zone,
    media_path character varying(500),
    media_mime character varying(120),
    media_name character varying(190),
    subject character varying(255),
    CONSTRAINT whatsapp_messages_direction_check CHECK (((direction)::text = ANY (ARRAY[('in'::character varying)::text, ('out'::character varying)::text]))),
    CONSTRAINT whatsapp_messages_status_check CHECK (((status)::text = ANY (ARRAY[('received'::character varying)::text, ('queued'::character varying)::text, ('sent'::character varying)::text, ('simulated'::character varying)::text, ('delivered'::character varying)::text, ('read'::character varying)::text, ('failed'::character varying)::text])))
);

ALTER TABLE ONLY public.whatsapp_messages FORCE ROW LEVEL SECURITY;


--
-- Name: whatsapp_templates; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.whatsapp_templates (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    tenant_id uuid NOT NULL,
    provider character varying(20) NOT NULL,
    name character varying(120) NOT NULL,
    language character varying(10) NOT NULL,
    status character varying(20) NOT NULL,
    category character varying(30),
    body text,
    params smallint DEFAULT '0'::smallint NOT NULL,
    reason character varying(500),
    external_id character varying(80),
    submitted_by uuid,
    submitted_at timestamp(0) with time zone,
    synced_at timestamp(0) with time zone,
    created_at timestamp(0) with time zone,
    updated_at timestamp(0) with time zone
);

ALTER TABLE ONLY public.whatsapp_templates FORCE ROW LEVEL SECURITY;


--
-- Name: failed_jobs id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.failed_jobs ALTER COLUMN id SET DEFAULT nextval('public.failed_jobs_id_seq'::regclass);


--
-- Name: jobs id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.jobs ALTER COLUMN id SET DEFAULT nextval('public.jobs_id_seq'::regclass);


--
-- Name: migrations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.migrations ALTER COLUMN id SET DEFAULT nextval('public.migrations_id_seq'::regclass);


--
-- Name: personal_access_tokens id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.personal_access_tokens ALTER COLUMN id SET DEFAULT nextval('public.personal_access_tokens_id_seq'::regclass);


--
-- Name: saas_events seq; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_events ALTER COLUMN seq SET DEFAULT nextval('public.saas_events_seq_seq'::regclass);


--
-- Name: account_tokens account_tokens_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.account_tokens
    ADD CONSTRAINT account_tokens_pkey PRIMARY KEY (id);


--
-- Name: api_keys api_keys_key_hash_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.api_keys
    ADD CONSTRAINT api_keys_key_hash_unique UNIQUE (key_hash);


--
-- Name: api_keys api_keys_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.api_keys
    ADD CONSTRAINT api_keys_pkey PRIMARY KEY (id);


--
-- Name: appointment_series appointment_series_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointment_series
    ADD CONSTRAINT appointment_series_pkey PRIMARY KEY (id);


--
-- Name: appointment_status_history appointment_status_history_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointment_status_history
    ADD CONSTRAINT appointment_status_history_pkey PRIMARY KEY (id);


--
-- Name: appointments appointments_no_overlap; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointments
    ADD CONSTRAINT appointments_no_overlap EXCLUDE USING gist (professional_id WITH =, tstzrange(starts_at, ends_at, '[)'::text) WITH &&) WHERE (((status)::text <> ALL (ARRAY[('cancelled'::character varying)::text, ('no_show'::character varying)::text])));


--
-- Name: appointments appointments_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointments
    ADD CONSTRAINT appointments_pkey PRIMARY KEY (id);


--
-- Name: appointments appointments_tenant_id_code_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointments
    ADD CONSTRAINT appointments_tenant_id_code_key UNIQUE (tenant_id, code);


--
-- Name: assistant_logs assistant_logs_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.assistant_logs
    ADD CONSTRAINT assistant_logs_pkey PRIMARY KEY (id);


--
-- Name: audit_events audit_events_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.audit_events
    ADD CONSTRAINT audit_events_pkey PRIMARY KEY (id);


--
-- Name: automation_logs automation_logs_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.automation_logs
    ADD CONSTRAINT automation_logs_pkey PRIMARY KEY (id);


--
-- Name: automation_rules automation_rules_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.automation_rules
    ADD CONSTRAINT automation_rules_pkey PRIMARY KEY (id);


--
-- Name: availability_blocks availability_blocks_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.availability_blocks
    ADD CONSTRAINT availability_blocks_pkey PRIMARY KEY (id);


--
-- Name: backups backups_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.backups
    ADD CONSTRAINT backups_pkey PRIMARY KEY (id);


--
-- Name: blog_posts blog_posts_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.blog_posts
    ADD CONSTRAINT blog_posts_pkey PRIMARY KEY (id);


--
-- Name: blog_posts blog_posts_tenant_id_slug_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.blog_posts
    ADD CONSTRAINT blog_posts_tenant_id_slug_unique UNIQUE (tenant_id, slug);


--
-- Name: branch_hours branch_hours_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.branch_hours
    ADD CONSTRAINT branch_hours_pkey PRIMARY KEY (id);


--
-- Name: branches branches_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.branches
    ADD CONSTRAINT branches_pkey PRIMARY KEY (id);


--
-- Name: branches branches_tenant_id_name_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.branches
    ADD CONSTRAINT branches_tenant_id_name_key UNIQUE (tenant_id, name);


--
-- Name: business_type_versions business_type_versions_business_type_id_number_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.business_type_versions
    ADD CONSTRAINT business_type_versions_business_type_id_number_unique UNIQUE (business_type_id, number);


--
-- Name: business_type_versions business_type_versions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.business_type_versions
    ADD CONSTRAINT business_type_versions_pkey PRIMARY KEY (id);


--
-- Name: business_types business_types_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.business_types
    ADD CONSTRAINT business_types_pkey PRIMARY KEY (id);


--
-- Name: business_types business_types_slug_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.business_types
    ADD CONSTRAINT business_types_slug_key UNIQUE (slug);


--
-- Name: cache_locks cache_locks_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cache_locks
    ADD CONSTRAINT cache_locks_pkey PRIMARY KEY (key);


--
-- Name: cache cache_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cache
    ADD CONSTRAINT cache_pkey PRIMARY KEY (key);


--
-- Name: calendar_feeds calendar_feeds_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.calendar_feeds
    ADD CONSTRAINT calendar_feeds_pkey PRIMARY KEY (id);


--
-- Name: calendar_feeds calendar_feeds_tenant_id_branch_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.calendar_feeds
    ADD CONSTRAINT calendar_feeds_tenant_id_branch_id_unique UNIQUE (tenant_id, branch_id);


--
-- Name: calendar_feeds calendar_feeds_tenant_id_professional_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.calendar_feeds
    ADD CONSTRAINT calendar_feeds_tenant_id_professional_id_unique UNIQUE (tenant_id, professional_id);


--
-- Name: calendar_feeds calendar_feeds_token_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.calendar_feeds
    ADD CONSTRAINT calendar_feeds_token_unique UNIQUE (token);


--
-- Name: care_record_addenda care_record_addenda_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.care_record_addenda
    ADD CONSTRAINT care_record_addenda_pkey PRIMARY KEY (id);


--
-- Name: care_record_files care_record_files_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.care_record_files
    ADD CONSTRAINT care_record_files_pkey PRIMARY KEY (id);


--
-- Name: care_record_reads care_record_reads_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.care_record_reads
    ADD CONSTRAINT care_record_reads_pkey PRIMARY KEY (id);


--
-- Name: care_records care_records_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.care_records
    ADD CONSTRAINT care_records_pkey PRIMARY KEY (id);


--
-- Name: cash_movements cash_movements_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cash_movements
    ADD CONSTRAINT cash_movements_pkey PRIMARY KEY (id);


--
-- Name: cash_registers cash_registers_branch_id_name_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cash_registers
    ADD CONSTRAINT cash_registers_branch_id_name_key UNIQUE (branch_id, name);


--
-- Name: cash_registers cash_registers_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cash_registers
    ADD CONSTRAINT cash_registers_pkey PRIMARY KEY (id);


--
-- Name: cash_sessions cash_sessions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cash_sessions
    ADD CONSTRAINT cash_sessions_pkey PRIMARY KEY (id);


--
-- Name: class_enrollments class_enrollments_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.class_enrollments
    ADD CONSTRAINT class_enrollments_pkey PRIMARY KEY (id);


--
-- Name: class_sessions class_sessions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.class_sessions
    ADD CONSTRAINT class_sessions_pkey PRIMARY KEY (id);


--
-- Name: commission_entries commission_entries_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.commission_entries
    ADD CONSTRAINT commission_entries_pkey PRIMARY KEY (id);


--
-- Name: commission_rules commission_rules_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.commission_rules
    ADD CONSTRAINT commission_rules_pkey PRIMARY KEY (id);


--
-- Name: companies companies_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.companies
    ADD CONSTRAINT companies_pkey PRIMARY KEY (id);


--
-- Name: companies companies_tenant_id_trade_name_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.companies
    ADD CONSTRAINT companies_tenant_id_trade_name_key UNIQUE (tenant_id, trade_name);


--
-- Name: complaints complaints_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.complaints
    ADD CONSTRAINT complaints_pkey PRIMARY KEY (id);


--
-- Name: coupon_redemptions coupon_redemptions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.coupon_redemptions
    ADD CONSTRAINT coupon_redemptions_pkey PRIMARY KEY (id);


--
-- Name: coupons coupons_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.coupons
    ADD CONSTRAINT coupons_pkey PRIMARY KEY (id);


--
-- Name: coupons coupons_tenant_id_code_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.coupons
    ADD CONSTRAINT coupons_tenant_id_code_key UNIQUE (tenant_id, code);


--
-- Name: currencies currencies_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.currencies
    ADD CONSTRAINT currencies_pkey PRIMARY KEY (code);


--
-- Name: currency_change_rows currency_change_rows_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.currency_change_rows
    ADD CONSTRAINT currency_change_rows_pkey PRIMARY KEY (id);


--
-- Name: currency_changes currency_changes_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.currency_changes
    ADD CONSTRAINT currency_changes_pkey PRIMARY KEY (id);


--
-- Name: customer_consent_events customer_consent_events_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_consent_events
    ADD CONSTRAINT customer_consent_events_pkey PRIMARY KEY (id);


--
-- Name: customer_consents customer_consents_customer_id_channel_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_consents
    ADD CONSTRAINT customer_consents_customer_id_channel_key UNIQUE (customer_id, channel);


--
-- Name: customer_consents customer_consents_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_consents
    ADD CONSTRAINT customer_consents_pkey PRIMARY KEY (id);


--
-- Name: customer_dependents customer_dependents_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_dependents
    ADD CONSTRAINT customer_dependents_pkey PRIMARY KEY (id);


--
-- Name: customer_messages customer_messages_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_messages
    ADD CONSTRAINT customer_messages_pkey PRIMARY KEY (id);


--
-- Name: customer_notes customer_notes_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_notes
    ADD CONSTRAINT customer_notes_pkey PRIMARY KEY (id);


--
-- Name: customer_package_events customer_package_events_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_package_events
    ADD CONSTRAINT customer_package_events_pkey PRIMARY KEY (id);


--
-- Name: customer_package_items customer_package_items_customer_package_id_service_id_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_package_items
    ADD CONSTRAINT customer_package_items_customer_package_id_service_id_key UNIQUE (customer_package_id, service_id);


--
-- Name: customer_package_items customer_package_items_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_package_items
    ADD CONSTRAINT customer_package_items_pkey PRIMARY KEY (id);


--
-- Name: customer_packages customer_packages_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_packages
    ADD CONSTRAINT customer_packages_pkey PRIMARY KEY (id);


--
-- Name: customer_packages customer_packages_tenant_id_code_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_packages
    ADD CONSTRAINT customer_packages_tenant_id_code_key UNIQUE (tenant_id, code);


--
-- Name: customer_referrals customer_referrals_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_referrals
    ADD CONSTRAINT customer_referrals_pkey PRIMARY KEY (id);


--
-- Name: customer_referrals customer_referrals_tenant_id_referred_customer_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_referrals
    ADD CONSTRAINT customer_referrals_tenant_id_referred_customer_id_unique UNIQUE (tenant_id, referred_customer_id);


--
-- Name: customer_stage_changes customer_stage_changes_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_stage_changes
    ADD CONSTRAINT customer_stage_changes_pkey PRIMARY KEY (id);


--
-- Name: customer_tag_assignments customer_tag_assignments_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_tag_assignments
    ADD CONSTRAINT customer_tag_assignments_pkey PRIMARY KEY (customer_id, customer_tag_id);


--
-- Name: customer_tags customer_tags_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_tags
    ADD CONSTRAINT customer_tags_pkey PRIMARY KEY (id);


--
-- Name: customer_tags customer_tags_tenant_id_name_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_tags
    ADD CONSTRAINT customer_tags_tenant_id_name_key UNIQUE (tenant_id, name);


--
-- Name: customers customers_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customers
    ADD CONSTRAINT customers_pkey PRIMARY KEY (id);


--
-- Name: customers customers_tenant_id_code_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customers
    ADD CONSTRAINT customers_tenant_id_code_key UNIQUE (tenant_id, code);


--
-- Name: data_erasures data_erasures_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.data_erasures
    ADD CONSTRAINT data_erasures_pkey PRIMARY KEY (id);


--
-- Name: data_exports data_exports_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.data_exports
    ADD CONSTRAINT data_exports_pkey PRIMARY KEY (id);


--
-- Name: data_import_keys data_import_keys_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.data_import_keys
    ADD CONSTRAINT data_import_keys_pkey PRIMARY KEY (id);


--
-- Name: data_import_keys data_import_keys_tenant_id_kind_external_key_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.data_import_keys
    ADD CONSTRAINT data_import_keys_tenant_id_kind_external_key_unique UNIQUE (tenant_id, kind, external_key);


--
-- Name: data_imports data_imports_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.data_imports
    ADD CONSTRAINT data_imports_pkey PRIMARY KEY (id);


--
-- Name: email_suppressions email_suppressions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_suppressions
    ADD CONSTRAINT email_suppressions_pkey PRIMARY KEY (id);


--
-- Name: email_suppressions email_suppressions_tenant_id_email_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_suppressions
    ADD CONSTRAINT email_suppressions_tenant_id_email_unique UNIQUE (tenant_id, email);


--
-- Name: error_logs error_logs_fingerprint_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.error_logs
    ADD CONSTRAINT error_logs_fingerprint_unique UNIQUE (fingerprint);


--
-- Name: error_logs error_logs_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.error_logs
    ADD CONSTRAINT error_logs_pkey PRIMARY KEY (id);


--
-- Name: exchange_rates exchange_rates_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.exchange_rates
    ADD CONSTRAINT exchange_rates_pkey PRIMARY KEY (id);


--
-- Name: exchange_rates exchange_rates_tenant_id_base_currency_currency_rate_date_sourc; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.exchange_rates
    ADD CONSTRAINT exchange_rates_tenant_id_base_currency_currency_rate_date_sourc UNIQUE (tenant_id, base_currency, currency, rate_date, source);


--
-- Name: failed_jobs failed_jobs_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.failed_jobs
    ADD CONSTRAINT failed_jobs_pkey PRIMARY KEY (id);


--
-- Name: failed_jobs failed_jobs_uuid_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.failed_jobs
    ADD CONSTRAINT failed_jobs_uuid_unique UNIQUE (uuid);


--
-- Name: gift_card_transactions gift_card_transactions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.gift_card_transactions
    ADD CONSTRAINT gift_card_transactions_pkey PRIMARY KEY (id);


--
-- Name: gift_cards gift_cards_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.gift_cards
    ADD CONSTRAINT gift_cards_pkey PRIMARY KEY (id);


--
-- Name: gift_cards gift_cards_tenant_id_code_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.gift_cards
    ADD CONSTRAINT gift_cards_tenant_id_code_key UNIQUE (tenant_id, code);


--
-- Name: help_articles help_articles_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.help_articles
    ADD CONSTRAINT help_articles_pkey PRIMARY KEY (id);


--
-- Name: help_articles help_articles_slug_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.help_articles
    ADD CONSTRAINT help_articles_slug_unique UNIQUE (slug);


--
-- Name: holidays holidays_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.holidays
    ADD CONSTRAINT holidays_pkey PRIMARY KEY (id);


--
-- Name: idempotency_keys idempotency_keys_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.idempotency_keys
    ADD CONSTRAINT idempotency_keys_pkey PRIMARY KEY (id);


--
-- Name: idempotency_keys idempotency_keys_scope_key_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.idempotency_keys
    ADD CONSTRAINT idempotency_keys_scope_key_unique UNIQUE (scope, key);


--
-- Name: integration_logs integration_logs_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.integration_logs
    ADD CONSTRAINT integration_logs_pkey PRIMARY KEY (id);


--
-- Name: inventory_movements inventory_movements_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.inventory_movements
    ADD CONSTRAINT inventory_movements_pkey PRIMARY KEY (id);


--
-- Name: invoice_series invoice_series_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.invoice_series
    ADD CONSTRAINT invoice_series_pkey PRIMARY KEY (id);


--
-- Name: invoice_series invoice_series_tenant_id_doc_type_serie_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.invoice_series
    ADD CONSTRAINT invoice_series_tenant_id_doc_type_serie_key UNIQUE (tenant_id, doc_type, serie);


--
-- Name: invoices invoices_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.invoices
    ADD CONSTRAINT invoices_pkey PRIMARY KEY (id);


--
-- Name: invoices invoices_tenant_id_doc_type_serie_number_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.invoices
    ADD CONSTRAINT invoices_tenant_id_doc_type_serie_number_key UNIQUE (tenant_id, doc_type, serie, number);


--
-- Name: job_batches job_batches_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.job_batches
    ADD CONSTRAINT job_batches_pkey PRIMARY KEY (id);


--
-- Name: jobs jobs_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.jobs
    ADD CONSTRAINT jobs_pkey PRIMARY KEY (id);


--
-- Name: link_page_visits link_page_visits_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.link_page_visits
    ADD CONSTRAINT link_page_visits_pkey PRIMARY KEY (tenant_id, day);


--
-- Name: loyalty_transactions loyalty_transactions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.loyalty_transactions
    ADD CONSTRAINT loyalty_transactions_pkey PRIMARY KEY (id);


--
-- Name: marketing_campaign_recipients marketing_campaign_recipients_campaign_customer_channel_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketing_campaign_recipients
    ADD CONSTRAINT marketing_campaign_recipients_campaign_customer_channel_key UNIQUE (marketing_campaign_id, customer_id, channel);


--
-- Name: marketing_campaign_recipients marketing_campaign_recipients_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketing_campaign_recipients
    ADD CONSTRAINT marketing_campaign_recipients_pkey PRIMARY KEY (id);


--
-- Name: marketing_campaigns marketing_campaigns_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketing_campaigns
    ADD CONSTRAINT marketing_campaigns_pkey PRIMARY KEY (id);


--
-- Name: marketing_templates marketing_templates_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketing_templates
    ADD CONSTRAINT marketing_templates_pkey PRIMARY KEY (id);


--
-- Name: marketing_templates marketing_templates_tenant_id_name_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketing_templates
    ADD CONSTRAINT marketing_templates_tenant_id_name_key UNIQUE (tenant_id, name);


--
-- Name: marketplace_listings marketplace_listings_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketplace_listings
    ADD CONSTRAINT marketplace_listings_pkey PRIMARY KEY (id);


--
-- Name: marketplace_listings marketplace_listings_slug_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketplace_listings
    ADD CONSTRAINT marketplace_listings_slug_unique UNIQUE (slug);


--
-- Name: marketplace_listings marketplace_listings_tenant_ref_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketplace_listings
    ADD CONSTRAINT marketplace_listings_tenant_ref_unique UNIQUE (tenant_ref);


--
-- Name: marketplace_locations marketplace_locations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketplace_locations
    ADD CONSTRAINT marketplace_locations_pkey PRIMARY KEY (id);


--
-- Name: marketplace_photos marketplace_photos_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketplace_photos
    ADD CONSTRAINT marketplace_photos_pkey PRIMARY KEY (id);


--
-- Name: marketplace_redirects marketplace_redirects_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketplace_redirects
    ADD CONSTRAINT marketplace_redirects_pkey PRIMARY KEY (old_slug);


--
-- Name: marketplace_reports marketplace_reports_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketplace_reports
    ADD CONSTRAINT marketplace_reports_pkey PRIMARY KEY (id);


--
-- Name: marketplace_reviews marketplace_reviews_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketplace_reviews
    ADD CONSTRAINT marketplace_reviews_pkey PRIMARY KEY (id);


--
-- Name: marketplace_reviews marketplace_reviews_survey_ref_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketplace_reviews
    ADD CONSTRAINT marketplace_reviews_survey_ref_unique UNIQUE (survey_ref);


--
-- Name: marketplace_services marketplace_services_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketplace_services
    ADD CONSTRAINT marketplace_services_pkey PRIMARY KEY (id);


--
-- Name: membership_events membership_events_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.membership_events
    ADD CONSTRAINT membership_events_pkey PRIMARY KEY (id);


--
-- Name: membership_plan_items membership_plan_items_membership_plan_id_service_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.membership_plan_items
    ADD CONSTRAINT membership_plan_items_membership_plan_id_service_id_unique UNIQUE (membership_plan_id, service_id);


--
-- Name: membership_plan_items membership_plan_items_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.membership_plan_items
    ADD CONSTRAINT membership_plan_items_pkey PRIMARY KEY (id);


--
-- Name: membership_plans membership_plans_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.membership_plans
    ADD CONSTRAINT membership_plans_pkey PRIMARY KEY (id);


--
-- Name: membership_usages membership_usages_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.membership_usages
    ADD CONSTRAINT membership_usages_pkey PRIMARY KEY (id);


--
-- Name: memberships memberships_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.memberships
    ADD CONSTRAINT memberships_pkey PRIMARY KEY (id);


--
-- Name: message_settings message_settings_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.message_settings
    ADD CONSTRAINT message_settings_pkey PRIMARY KEY (id);


--
-- Name: message_settings message_settings_tenant_id_kind_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.message_settings
    ADD CONSTRAINT message_settings_tenant_id_kind_key UNIQUE (tenant_id, kind);


--
-- Name: messages messages_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.messages
    ADD CONSTRAINT messages_pkey PRIMARY KEY (id);


--
-- Name: messages messages_tenant_id_dedupe_key_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.messages
    ADD CONSTRAINT messages_tenant_id_dedupe_key_key UNIQUE (tenant_id, dedupe_key);


--
-- Name: migrations migrations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.migrations
    ADD CONSTRAINT migrations_pkey PRIMARY KEY (id);


--
-- Name: package_plan_items package_plan_items_package_plan_id_service_id_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.package_plan_items
    ADD CONSTRAINT package_plan_items_package_plan_id_service_id_key UNIQUE (package_plan_id, service_id);


--
-- Name: package_plan_items package_plan_items_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.package_plan_items
    ADD CONSTRAINT package_plan_items_pkey PRIMARY KEY (id);


--
-- Name: package_plans package_plans_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.package_plans
    ADD CONSTRAINT package_plans_pkey PRIMARY KEY (id);


--
-- Name: package_usages package_usages_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.package_usages
    ADD CONSTRAINT package_usages_pkey PRIMARY KEY (id);


--
-- Name: payment_events payment_events_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_events
    ADD CONSTRAINT payment_events_pkey PRIMARY KEY (id);


--
-- Name: payment_events payment_events_provider_event_id_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_events
    ADD CONSTRAINT payment_events_provider_event_id_key UNIQUE (provider, event_id);


--
-- Name: payment_links payment_links_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_links
    ADD CONSTRAINT payment_links_pkey PRIMARY KEY (id);


--
-- Name: payment_links payment_links_token_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_links
    ADD CONSTRAINT payment_links_token_key UNIQUE (token);


--
-- Name: payment_qr_codes payment_qr_codes_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_qr_codes
    ADD CONSTRAINT payment_qr_codes_pkey PRIMARY KEY (id);


--
-- Name: payment_vouchers payment_vouchers_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_vouchers
    ADD CONSTRAINT payment_vouchers_pkey PRIMARY KEY (id);


--
-- Name: payment_webhooks payment_webhooks_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_webhooks
    ADD CONSTRAINT payment_webhooks_pkey PRIMARY KEY (id);


--
-- Name: payment_webhooks payment_webhooks_provider_owner_key_event_key_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_webhooks
    ADD CONSTRAINT payment_webhooks_provider_owner_key_event_key_unique UNIQUE (provider, owner_key, event_key);


--
-- Name: payments payments_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payments
    ADD CONSTRAINT payments_pkey PRIMARY KEY (id);


--
-- Name: payments payments_tenant_id_idempotency_key_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payments
    ADD CONSTRAINT payments_tenant_id_idempotency_key_key UNIQUE (tenant_id, idempotency_key);


--
-- Name: permissions permissions_name_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.permissions
    ADD CONSTRAINT permissions_name_key UNIQUE (name);


--
-- Name: permissions permissions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.permissions
    ADD CONSTRAINT permissions_pkey PRIMARY KEY (id);


--
-- Name: personal_access_tokens personal_access_tokens_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.personal_access_tokens
    ADD CONSTRAINT personal_access_tokens_pkey PRIMARY KEY (id);


--
-- Name: personal_access_tokens personal_access_tokens_token_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.personal_access_tokens
    ADD CONSTRAINT personal_access_tokens_token_key UNIQUE (token);


--
-- Name: pipeline_stages pipeline_stages_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.pipeline_stages
    ADD CONSTRAINT pipeline_stages_pkey PRIMARY KEY (id);


--
-- Name: pipelines pipelines_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.pipelines
    ADD CONSTRAINT pipelines_pkey PRIMARY KEY (id);


--
-- Name: plan_payments plan_payments_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.plan_payments
    ADD CONSTRAINT plan_payments_pkey PRIMARY KEY (id);


--
-- Name: plan_payments plan_payments_provider_kind_external_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.plan_payments
    ADD CONSTRAINT plan_payments_provider_kind_external_id_unique UNIQUE (provider, kind, external_id);


--
-- Name: platform_audit_logs platform_audit_logs_audit_event_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.platform_audit_logs
    ADD CONSTRAINT platform_audit_logs_audit_event_id_unique UNIQUE (audit_event_id);


--
-- Name: platform_audit_logs platform_audit_logs_code_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.platform_audit_logs
    ADD CONSTRAINT platform_audit_logs_code_unique UNIQUE (code);


--
-- Name: platform_audit_logs platform_audit_logs_number_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.platform_audit_logs
    ADD CONSTRAINT platform_audit_logs_number_unique UNIQUE (number);


--
-- Name: platform_audit_logs platform_audit_logs_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.platform_audit_logs
    ADD CONSTRAINT platform_audit_logs_pkey PRIMARY KEY (id);


--
-- Name: platform_email_suppressions platform_email_suppressions_email_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.platform_email_suppressions
    ADD CONSTRAINT platform_email_suppressions_email_unique UNIQUE (email);


--
-- Name: platform_email_suppressions platform_email_suppressions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.platform_email_suppressions
    ADD CONSTRAINT platform_email_suppressions_pkey PRIMARY KEY (id);


--
-- Name: platform_integration_logs platform_integration_logs_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.platform_integration_logs
    ADD CONSTRAINT platform_integration_logs_pkey PRIMARY KEY (id);


--
-- Name: platform_integrations platform_integrations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.platform_integrations
    ADD CONSTRAINT platform_integrations_pkey PRIMARY KEY (id);


--
-- Name: platform_settings platform_settings_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.platform_settings
    ADD CONSTRAINT platform_settings_pkey PRIMARY KEY (key);


--
-- Name: product_brands product_brands_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.product_brands
    ADD CONSTRAINT product_brands_pkey PRIMARY KEY (id);


--
-- Name: product_brands product_brands_tenant_id_name_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.product_brands
    ADD CONSTRAINT product_brands_tenant_id_name_key UNIQUE (tenant_id, name);


--
-- Name: product_categories product_categories_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.product_categories
    ADD CONSTRAINT product_categories_pkey PRIMARY KEY (id);


--
-- Name: product_categories product_categories_tenant_id_name_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.product_categories
    ADD CONSTRAINT product_categories_tenant_id_name_key UNIQUE (tenant_id, name);


--
-- Name: products products_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.products
    ADD CONSTRAINT products_pkey PRIMARY KEY (id);


--
-- Name: professional_schedules professional_schedules_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.professional_schedules
    ADD CONSTRAINT professional_schedules_pkey PRIMARY KEY (id);


--
-- Name: professional_specialties professional_specialties_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.professional_specialties
    ADD CONSTRAINT professional_specialties_pkey PRIMARY KEY (professional_id, specialty_id);


--
-- Name: professionals professionals_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.professionals
    ADD CONSTRAINT professionals_pkey PRIMARY KEY (id);


--
-- Name: purchase_order_items purchase_order_items_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.purchase_order_items
    ADD CONSTRAINT purchase_order_items_pkey PRIMARY KEY (id);


--
-- Name: purchase_orders purchase_orders_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.purchase_orders
    ADD CONSTRAINT purchase_orders_pkey PRIMARY KEY (id);


--
-- Name: purchase_orders purchase_orders_tenant_id_code_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.purchase_orders
    ADD CONSTRAINT purchase_orders_tenant_id_code_key UNIQUE (tenant_id, code);


--
-- Name: quote_installments quote_installments_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.quote_installments
    ADD CONSTRAINT quote_installments_pkey PRIMARY KEY (id);


--
-- Name: quote_installments quote_installments_quote_id_number_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.quote_installments
    ADD CONSTRAINT quote_installments_quote_id_number_key UNIQUE (quote_id, number);


--
-- Name: quote_items quote_items_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.quote_items
    ADD CONSTRAINT quote_items_pkey PRIMARY KEY (id);


--
-- Name: quote_status_history quote_status_history_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.quote_status_history
    ADD CONSTRAINT quote_status_history_pkey PRIMARY KEY (id);


--
-- Name: quotes quotes_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.quotes
    ADD CONSTRAINT quotes_pkey PRIMARY KEY (id);


--
-- Name: quotes quotes_tenant_id_code_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.quotes
    ADD CONSTRAINT quotes_tenant_id_code_key UNIQUE (tenant_id, code);


--
-- Name: recalls recalls_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recalls
    ADD CONSTRAINT recalls_pkey PRIMARY KEY (id);


--
-- Name: record_template_services record_template_services_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.record_template_services
    ADD CONSTRAINT record_template_services_pkey PRIMARY KEY (record_template_id, service_id);


--
-- Name: record_templates record_templates_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.record_templates
    ADD CONSTRAINT record_templates_pkey PRIMARY KEY (id);


--
-- Name: record_templates record_templates_tenant_id_name_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.record_templates
    ADD CONSTRAINT record_templates_tenant_id_name_key UNIQUE (tenant_id, name);


--
-- Name: refund_requests refund_requests_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.refund_requests
    ADD CONSTRAINT refund_requests_pkey PRIMARY KEY (id);


--
-- Name: role_permissions role_permissions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.role_permissions
    ADD CONSTRAINT role_permissions_pkey PRIMARY KEY (role_id, permission_id);


--
-- Name: roles roles_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.roles
    ADD CONSTRAINT roles_pkey PRIMARY KEY (id);


--
-- Name: roles roles_tenant_id_slug_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.roles
    ADD CONSTRAINT roles_tenant_id_slug_key UNIQUE (tenant_id, slug);


--
-- Name: room_blocks room_blocks_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.room_blocks
    ADD CONSTRAINT room_blocks_pkey PRIMARY KEY (id);


--
-- Name: rooms rooms_branch_id_name_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.rooms
    ADD CONSTRAINT rooms_branch_id_name_key UNIQUE (branch_id, name);


--
-- Name: rooms rooms_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.rooms
    ADD CONSTRAINT rooms_pkey PRIMARY KEY (id);


--
-- Name: saas_addons saas_addons_code_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_addons
    ADD CONSTRAINT saas_addons_code_unique UNIQUE (code);


--
-- Name: saas_addons saas_addons_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_addons
    ADD CONSTRAINT saas_addons_pkey PRIMARY KEY (id);


--
-- Name: saas_announcement_dismissals saas_announcement_dismissals_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_announcement_dismissals
    ADD CONSTRAINT saas_announcement_dismissals_pkey PRIMARY KEY (announcement_id, user_id);


--
-- Name: saas_announcements saas_announcements_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_announcements
    ADD CONSTRAINT saas_announcements_pkey PRIMARY KEY (id);


--
-- Name: saas_cancellations saas_cancellations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_cancellations
    ADD CONSTRAINT saas_cancellations_pkey PRIMARY KEY (id);


--
-- Name: saas_coupon_redemptions saas_coupon_redemptions_coupon_id_tenant_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_coupon_redemptions
    ADD CONSTRAINT saas_coupon_redemptions_coupon_id_tenant_id_unique UNIQUE (coupon_id, tenant_id);


--
-- Name: saas_coupon_redemptions saas_coupon_redemptions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_coupon_redemptions
    ADD CONSTRAINT saas_coupon_redemptions_pkey PRIMARY KEY (id);


--
-- Name: saas_coupons saas_coupons_code_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_coupons
    ADD CONSTRAINT saas_coupons_code_unique UNIQUE (code);


--
-- Name: saas_coupons saas_coupons_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_coupons
    ADD CONSTRAINT saas_coupons_pkey PRIMARY KEY (id);


--
-- Name: saas_dunning_attempts saas_dunning_attempts_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_dunning_attempts
    ADD CONSTRAINT saas_dunning_attempts_pkey PRIMARY KEY (id);


--
-- Name: saas_events saas_events_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_events
    ADD CONSTRAINT saas_events_pkey PRIMARY KEY (id);


--
-- Name: saas_invoice_series saas_invoice_series_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_invoice_series
    ADD CONSTRAINT saas_invoice_series_pkey PRIMARY KEY (doc_type, serie);


--
-- Name: saas_modules saas_modules_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_modules
    ADD CONSTRAINT saas_modules_pkey PRIMARY KEY (key);


--
-- Name: saas_payment_methods saas_payment_methods_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_payment_methods
    ADD CONSTRAINT saas_payment_methods_pkey PRIMARY KEY (id);


--
-- Name: saas_payment_methods saas_payment_methods_provider_card_ref_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_payment_methods
    ADD CONSTRAINT saas_payment_methods_provider_card_ref_unique UNIQUE (provider, card_ref);


--
-- Name: saas_plans saas_plans_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_plans
    ADD CONSTRAINT saas_plans_pkey PRIMARY KEY (id);


--
-- Name: saas_plans saas_plans_slug_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_plans
    ADD CONSTRAINT saas_plans_slug_key UNIQUE (slug);


--
-- Name: saas_referrals saas_referrals_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_referrals
    ADD CONSTRAINT saas_referrals_pkey PRIMARY KEY (id);


--
-- Name: saas_referrals saas_referrals_referred_tenant_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_referrals
    ADD CONSTRAINT saas_referrals_referred_tenant_id_unique UNIQUE (referred_tenant_id);


--
-- Name: saas_support_messages saas_support_messages_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_support_messages
    ADD CONSTRAINT saas_support_messages_pkey PRIMARY KEY (id);


--
-- Name: saas_support_sessions saas_support_sessions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_support_sessions
    ADD CONSTRAINT saas_support_sessions_pkey PRIMARY KEY (id);


--
-- Name: saas_support_tickets saas_support_tickets_code_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_support_tickets
    ADD CONSTRAINT saas_support_tickets_code_unique UNIQUE (code);


--
-- Name: saas_support_tickets saas_support_tickets_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_support_tickets
    ADD CONSTRAINT saas_support_tickets_pkey PRIMARY KEY (id);


--
-- Name: sale_items sale_items_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sale_items
    ADD CONSTRAINT sale_items_pkey PRIMARY KEY (id);


--
-- Name: sale_refunds sale_refunds_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sale_refunds
    ADD CONSTRAINT sale_refunds_pkey PRIMARY KEY (id);


--
-- Name: sales sales_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sales
    ADD CONSTRAINT sales_pkey PRIMARY KEY (id);


--
-- Name: sales sales_tenant_id_code_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sales
    ADD CONSTRAINT sales_tenant_id_code_key UNIQUE (tenant_id, code);


--
-- Name: sample_records sample_records_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sample_records
    ADD CONSTRAINT sample_records_pkey PRIMARY KEY (id);


--
-- Name: service_branch_prices service_branch_prices_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_branch_prices
    ADD CONSTRAINT service_branch_prices_pkey PRIMARY KEY (id);


--
-- Name: service_branch_prices service_branch_prices_service_id_branch_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_branch_prices
    ADD CONSTRAINT service_branch_prices_service_id_branch_id_unique UNIQUE (service_id, branch_id);


--
-- Name: service_branches service_branches_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_branches
    ADD CONSTRAINT service_branches_pkey PRIMARY KEY (service_id, branch_id);


--
-- Name: service_categories service_categories_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_categories
    ADD CONSTRAINT service_categories_pkey PRIMARY KEY (id);


--
-- Name: service_categories service_categories_tenant_id_name_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_categories
    ADD CONSTRAINT service_categories_tenant_id_name_key UNIQUE (tenant_id, name);


--
-- Name: service_professionals service_professionals_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_professionals
    ADD CONSTRAINT service_professionals_pkey PRIMARY KEY (service_id, professional_id);


--
-- Name: service_rooms service_rooms_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_rooms
    ADD CONSTRAINT service_rooms_pkey PRIMARY KEY (service_id, room_id);


--
-- Name: service_supplies service_supplies_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_supplies
    ADD CONSTRAINT service_supplies_pkey PRIMARY KEY (service_id, product_id);


--
-- Name: services services_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.services
    ADD CONSTRAINT services_pkey PRIMARY KEY (id);


--
-- Name: sessions sessions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sessions
    ADD CONSTRAINT sessions_pkey PRIMARY KEY (id);


--
-- Name: slot_holds slot_holds_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.slot_holds
    ADD CONSTRAINT slot_holds_pkey PRIMARY KEY (id);


--
-- Name: slot_holds slot_holds_token_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.slot_holds
    ADD CONSTRAINT slot_holds_token_unique UNIQUE (token);


--
-- Name: specialties specialties_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.specialties
    ADD CONSTRAINT specialties_pkey PRIMARY KEY (id);


--
-- Name: specialties specialties_tenant_id_name_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.specialties
    ADD CONSTRAINT specialties_tenant_id_name_key UNIQUE (tenant_id, name);


--
-- Name: status_modules status_modules_name_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.status_modules
    ADD CONSTRAINT status_modules_name_key UNIQUE (name);


--
-- Name: status_modules status_modules_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.status_modules
    ADD CONSTRAINT status_modules_pkey PRIMARY KEY (id);


--
-- Name: statuses statuses_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.statuses
    ADD CONSTRAINT statuses_pkey PRIMARY KEY (id);


--
-- Name: statuses statuses_tenant_id_module_id_slug_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.statuses
    ADD CONSTRAINT statuses_tenant_id_module_id_slug_key UNIQUE (tenant_id, module_id, slug);


--
-- Name: stock_balances stock_balances_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.stock_balances
    ADD CONSTRAINT stock_balances_pkey PRIMARY KEY (id);


--
-- Name: stock_balances stock_balances_warehouse_id_product_id_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.stock_balances
    ADD CONSTRAINT stock_balances_warehouse_id_product_id_key UNIQUE (warehouse_id, product_id);


--
-- Name: stock_transfer_items stock_transfer_items_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.stock_transfer_items
    ADD CONSTRAINT stock_transfer_items_pkey PRIMARY KEY (id);


--
-- Name: stock_transfers stock_transfers_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.stock_transfers
    ADD CONSTRAINT stock_transfers_pkey PRIMARY KEY (id);


--
-- Name: stock_transfers stock_transfers_tenant_id_code_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.stock_transfers
    ADD CONSTRAINT stock_transfers_tenant_id_code_key UNIQUE (tenant_id, code);


--
-- Name: subscription_invoices subscription_invoices_doc_type_serie_number_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.subscription_invoices
    ADD CONSTRAINT subscription_invoices_doc_type_serie_number_unique UNIQUE (doc_type, serie, number);


--
-- Name: subscription_invoices subscription_invoices_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.subscription_invoices
    ADD CONSTRAINT subscription_invoices_pkey PRIMARY KEY (id);


--
-- Name: subscriptions subscriptions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.subscriptions
    ADD CONSTRAINT subscriptions_pkey PRIMARY KEY (id);


--
-- Name: suppliers suppliers_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.suppliers
    ADD CONSTRAINT suppliers_pkey PRIMARY KEY (id);


--
-- Name: surveys surveys_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.surveys
    ADD CONSTRAINT surveys_pkey PRIMARY KEY (id);


--
-- Name: tenant_addons tenant_addons_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tenant_addons
    ADD CONSTRAINT tenant_addons_pkey PRIMARY KEY (id);


--
-- Name: tenant_addons tenant_addons_tenant_id_addon_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tenant_addons
    ADD CONSTRAINT tenant_addons_tenant_id_addon_id_unique UNIQUE (tenant_id, addon_id);


--
-- Name: tenant_contacts tenant_contacts_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tenant_contacts
    ADD CONSTRAINT tenant_contacts_pkey PRIMARY KEY (id);


--
-- Name: tenant_integrations tenant_integrations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tenant_integrations
    ADD CONSTRAINT tenant_integrations_pkey PRIMARY KEY (id);


--
-- Name: tenant_sequences tenant_sequences_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tenant_sequences
    ADD CONSTRAINT tenant_sequences_pkey PRIMARY KEY (tenant_id, key);


--
-- Name: tenant_settings tenant_settings_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tenant_settings
    ADD CONSTRAINT tenant_settings_pkey PRIMARY KEY (tenant_id);


--
-- Name: tenants tenants_code_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tenants
    ADD CONSTRAINT tenants_code_key UNIQUE (code);


--
-- Name: tenants tenants_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tenants
    ADD CONSTRAINT tenants_pkey PRIMARY KEY (id);


--
-- Name: tenants tenants_referral_code_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tenants
    ADD CONSTRAINT tenants_referral_code_unique UNIQUE (referral_code);


--
-- Name: tenants tenants_slug_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tenants
    ADD CONSTRAINT tenants_slug_key UNIQUE (slug);


--
-- Name: type_documents type_documents_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.type_documents
    ADD CONSTRAINT type_documents_pkey PRIMARY KEY (id);


--
-- Name: units units_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.units
    ADD CONSTRAINT units_pkey PRIMARY KEY (id);


--
-- Name: user_notifications user_notifications_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_notifications
    ADD CONSTRAINT user_notifications_pkey PRIMARY KEY (id);


--
-- Name: user_notifications user_notifications_user_id_dedupe_key_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_notifications
    ADD CONSTRAINT user_notifications_user_id_dedupe_key_key UNIQUE (user_id, dedupe_key);


--
-- Name: user_permissions user_permissions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_permissions
    ADD CONSTRAINT user_permissions_pkey PRIMARY KEY (user_id, permission_id);


--
-- Name: user_roles user_roles_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_roles
    ADD CONSTRAINT user_roles_pkey PRIMARY KEY (user_id, role_id);


--
-- Name: users users_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.users
    ADD CONSTRAINT users_pkey PRIMARY KEY (id);


--
-- Name: waitlist_entries waitlist_entries_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.waitlist_entries
    ADD CONSTRAINT waitlist_entries_pkey PRIMARY KEY (id);


--
-- Name: waitlist_offers waitlist_offers_once; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.waitlist_offers
    ADD CONSTRAINT waitlist_offers_once UNIQUE (waitlist_entry_id, appointment_id);


--
-- Name: waitlist_offers waitlist_offers_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.waitlist_offers
    ADD CONSTRAINT waitlist_offers_pkey PRIMARY KEY (id);


--
-- Name: walkin_entries walkin_entries_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.walkin_entries
    ADD CONSTRAINT walkin_entries_pkey PRIMARY KEY (id);


--
-- Name: warehouses warehouses_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.warehouses
    ADD CONSTRAINT warehouses_pkey PRIMARY KEY (id);


--
-- Name: warehouses warehouses_tenant_id_name_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.warehouses
    ADD CONSTRAINT warehouses_tenant_id_name_key UNIQUE (tenant_id, name);


--
-- Name: web_lead_events web_lead_events_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.web_lead_events
    ADD CONSTRAINT web_lead_events_pkey PRIMARY KEY (id);


--
-- Name: web_leads web_leads_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.web_leads
    ADD CONSTRAINT web_leads_pkey PRIMARY KEY (id);


--
-- Name: web_posts web_posts_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.web_posts
    ADD CONSTRAINT web_posts_pkey PRIMARY KEY (id);


--
-- Name: web_posts web_posts_slug_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.web_posts
    ADD CONSTRAINT web_posts_slug_unique UNIQUE (slug);


--
-- Name: web_visits web_visits_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.web_visits
    ADD CONSTRAINT web_visits_pkey PRIMARY KEY (day, page, source, business_type);


--
-- Name: webhook_deliveries webhook_deliveries_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.webhook_deliveries
    ADD CONSTRAINT webhook_deliveries_pkey PRIMARY KEY (id);


--
-- Name: webhook_endpoints webhook_endpoints_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.webhook_endpoints
    ADD CONSTRAINT webhook_endpoints_pkey PRIMARY KEY (id);


--
-- Name: whatsapp_conversations whatsapp_conversations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.whatsapp_conversations
    ADD CONSTRAINT whatsapp_conversations_pkey PRIMARY KEY (id);


--
-- Name: whatsapp_conversations whatsapp_conversations_tenant_id_phone_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.whatsapp_conversations
    ADD CONSTRAINT whatsapp_conversations_tenant_id_phone_unique UNIQUE (tenant_id, phone);


--
-- Name: whatsapp_messages whatsapp_messages_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.whatsapp_messages
    ADD CONSTRAINT whatsapp_messages_pkey PRIMARY KEY (id);


--
-- Name: whatsapp_templates whatsapp_templates_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.whatsapp_templates
    ADD CONSTRAINT whatsapp_templates_pkey PRIMARY KEY (id);


--
-- Name: whatsapp_templates whatsapp_templates_tenant_id_name_language_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.whatsapp_templates
    ADD CONSTRAINT whatsapp_templates_tenant_id_name_language_unique UNIQUE (tenant_id, name, language);


--
-- Name: account_tokens_account_type_account_id_kind_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX account_tokens_account_type_account_id_kind_index ON public.account_tokens USING btree (account_type, account_id, kind);


--
-- Name: account_tokens_token_hash_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX account_tokens_token_hash_index ON public.account_tokens USING btree (token_hash);


--
-- Name: api_keys_tenant_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX api_keys_tenant_id_created_at_index ON public.api_keys USING btree (tenant_id, created_at);


--
-- Name: appointment_series_tenant_id_customer_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX appointment_series_tenant_id_customer_id_index ON public.appointment_series USING btree (tenant_id, customer_id);


--
-- Name: appointments_room_starts_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX appointments_room_starts_index ON public.appointments USING btree (room_id, starts_at);


--
-- Name: appointments_series_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX appointments_series_id_index ON public.appointments USING btree (series_id);


--
-- Name: appointments_tenant_channel_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX appointments_tenant_channel_idx ON public.appointments USING btree (tenant_id, channel) WHERE (channel IS NOT NULL);


--
-- Name: assistant_logs_tenant_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX assistant_logs_tenant_id_created_at_index ON public.assistant_logs USING btree (tenant_id, created_at);


--
-- Name: automation_logs_rule_customer; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX automation_logs_rule_customer ON public.automation_logs USING btree (automation_rule_id, customer_id, created_at DESC);


--
-- Name: automation_logs_tenant_customer; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX automation_logs_tenant_customer ON public.automation_logs USING btree (tenant_id, customer_id, created_at DESC);


--
-- Name: automation_rules_tenant_trigger_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX automation_rules_tenant_trigger_unique ON public.automation_rules USING btree (tenant_id, trigger_event);


--
-- Name: availability_blocks_tenant_id_series_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX availability_blocks_tenant_id_series_id_index ON public.availability_blocks USING btree (tenant_id, series_id);


--
-- Name: backups_scope_kind_status_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX backups_scope_kind_status_index ON public.backups USING btree (scope, kind, status);


--
-- Name: backups_tenant_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX backups_tenant_id_created_at_index ON public.backups USING btree (tenant_id, created_at);


--
-- Name: blog_posts_tenant_id_status_published_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX blog_posts_tenant_id_status_published_at_index ON public.blog_posts USING btree (tenant_id, status, published_at);


--
-- Name: care_record_files_care_record_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX care_record_files_care_record_id_created_at_index ON public.care_record_files USING btree (care_record_id, created_at);


--
-- Name: care_record_reads_care_record_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX care_record_reads_care_record_id_created_at_index ON public.care_record_reads USING btree (care_record_id, created_at);


--
-- Name: care_record_reads_tenant_id_user_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX care_record_reads_tenant_id_user_id_index ON public.care_record_reads USING btree (tenant_id, user_id);


--
-- Name: class_enrollments_once_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX class_enrollments_once_idx ON public.class_enrollments USING btree (class_session_id, customer_id) WHERE ((status)::text <> 'cancelled'::text);


--
-- Name: class_enrollments_sale_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX class_enrollments_sale_idx ON public.class_enrollments USING btree (sale_id);


--
-- Name: class_enrollments_session_status_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX class_enrollments_session_status_idx ON public.class_enrollments USING btree (class_session_id, status, created_at);


--
-- Name: class_enrollments_tenant_customer_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX class_enrollments_tenant_customer_idx ON public.class_enrollments USING btree (tenant_id, customer_id);


--
-- Name: class_sessions_professional_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX class_sessions_professional_idx ON public.class_sessions USING btree (professional_id, starts_at);


--
-- Name: class_sessions_room_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX class_sessions_room_idx ON public.class_sessions USING btree (room_id, starts_at);


--
-- Name: class_sessions_series_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX class_sessions_series_idx ON public.class_sessions USING btree (series_id);


--
-- Name: class_sessions_tenant_start_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX class_sessions_tenant_start_idx ON public.class_sessions USING btree (tenant_id, starts_at);


--
-- Name: commission_entries_refund_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX commission_entries_refund_unique ON public.commission_entries USING btree (refund_id, reverses_id) WHERE ((source)::text = 'refund'::text);


--
-- Name: commission_entries_sale_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX commission_entries_sale_id_index ON public.commission_entries USING btree (sale_id);


--
-- Name: commission_entries_sale_item_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX commission_entries_sale_item_unique ON public.commission_entries USING btree (sale_item_id) WHERE ((source)::text = 'sale'::text);


--
-- Name: commission_entries_tenant_id_period_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX commission_entries_tenant_id_period_index ON public.commission_entries USING btree (tenant_id, period);


--
-- Name: commission_entries_tenant_id_professional_id_period_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX commission_entries_tenant_id_professional_id_period_index ON public.commission_entries USING btree (tenant_id, professional_id, period);


--
-- Name: commission_entries_tip_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX commission_entries_tip_unique ON public.commission_entries USING btree (sale_id) WHERE ((source)::text = 'tip'::text);


--
-- Name: commission_entries_usage_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX commission_entries_usage_unique ON public.commission_entries USING btree (package_usage_id) WHERE ((source)::text = 'package_use'::text);


--
-- Name: commission_rules_one_per_case; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX commission_rules_one_per_case ON public.commission_rules USING btree (tenant_id, kind, COALESCE(professional_id, '00000000-0000-0000-0000-000000000000'::uuid), COALESCE(service_id, '00000000-0000-0000-0000-000000000000'::uuid), COALESCE(product_id, '00000000-0000-0000-0000-000000000000'::uuid), COALESCE(category_id, '00000000-0000-0000-0000-000000000000'::uuid));


--
-- Name: commission_rules_tenant_id_kind_active_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX commission_rules_tenant_id_kind_active_index ON public.commission_rules USING btree (tenant_id, kind, active);


--
-- Name: complaints_number_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX complaints_number_unique ON public.complaints USING btree (COALESCE(tenant_id, '00000000-0000-0000-0000-000000000000'::uuid), year, number);


--
-- Name: complaints_tenant_id_status_due_on_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX complaints_tenant_id_status_due_on_index ON public.complaints USING btree (tenant_id, status, due_on);


--
-- Name: coupon_redemptions_coupon_customer_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX coupon_redemptions_coupon_customer_index ON public.coupon_redemptions USING btree (coupon_id, customer_id);


--
-- Name: currency_change_rows_currency_change_id_table_name_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX currency_change_rows_currency_change_id_table_name_index ON public.currency_change_rows USING btree (currency_change_id, table_name);


--
-- Name: customer_consent_events_customer_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX customer_consent_events_customer_id_created_at_index ON public.customer_consent_events USING btree (customer_id, created_at);


--
-- Name: customer_notes_customer_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX customer_notes_customer_id_created_at_index ON public.customer_notes USING btree (customer_id, created_at);


--
-- Name: customer_packages_quote_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX customer_packages_quote_id_index ON public.customer_packages USING btree (quote_id);


--
-- Name: customer_referrals_tenant_id_referrer_customer_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX customer_referrals_tenant_id_referrer_customer_id_index ON public.customer_referrals USING btree (tenant_id, referrer_customer_id);


--
-- Name: customer_tag_assignments_tag; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX customer_tag_assignments_tag ON public.customer_tag_assignments USING btree (customer_tag_id);


--
-- Name: customers_phone_digits; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX customers_phone_digits ON public.customers USING btree (tenant_id, regexp_replace((COALESCE(phone, ''::character varying))::text, '[^0-9]'::text, ''::text, 'g'::text));


--
-- Name: data_erasures_tenant_id_table_name_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX data_erasures_tenant_id_table_name_index ON public.data_erasures USING btree (tenant_id, table_name);


--
-- Name: data_exports_status_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX data_exports_status_index ON public.data_exports USING btree (status);


--
-- Name: data_exports_tenant_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX data_exports_tenant_id_created_at_index ON public.data_exports USING btree (tenant_id, created_at);


--
-- Name: data_imports_tenant_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX data_imports_tenant_id_created_at_index ON public.data_imports USING btree (tenant_id, created_at);


--
-- Name: error_logs_resolved_at_last_seen_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX error_logs_resolved_at_last_seen_at_index ON public.error_logs USING btree (resolved_at, last_seen_at);


--
-- Name: exchange_rates_tenant_id_currency_rate_date_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX exchange_rates_tenant_id_currency_rate_date_index ON public.exchange_rates USING btree (tenant_id, currency, rate_date);


--
-- Name: help_articles_is_active_category_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX help_articles_is_active_category_index ON public.help_articles USING btree (is_active, category);


--
-- Name: idempotency_keys_expires_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idempotency_keys_expires_at_index ON public.idempotency_keys USING btree (expires_at);


--
-- Name: idempotency_keys_tenant_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idempotency_keys_tenant_id_index ON public.idempotency_keys USING btree (tenant_id);


--
-- Name: idx_appointments_currency; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_appointments_currency ON public.appointments USING btree (tenant_id, currency);


--
-- Name: idx_appointments_package; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_appointments_package ON public.appointments USING btree (customer_package_id) WHERE (customer_package_id IS NOT NULL);


--
-- Name: idx_appt_customer; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_appt_customer ON public.appointments USING btree (tenant_id, customer_id, starts_at);


--
-- Name: idx_appt_history; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_appt_history ON public.appointment_status_history USING btree (appointment_id, created_at);


--
-- Name: idx_appt_prof_time; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_appt_prof_time ON public.appointments USING btree (tenant_id, professional_id, starts_at, ends_at);


--
-- Name: idx_appt_tenant_branch_date; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_appt_tenant_branch_date ON public.appointments USING btree (tenant_id, branch_id, starts_at);


--
-- Name: idx_appt_tenant_start; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_appt_tenant_start ON public.appointments USING btree (tenant_id, starts_at);


--
-- Name: idx_audit_action_time; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_audit_action_time ON public.audit_events USING btree (action, created_at);


--
-- Name: idx_audit_actor_time; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_audit_actor_time ON public.audit_events USING btree (actor_user_id, created_at);


--
-- Name: idx_audit_impersonator_time; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_audit_impersonator_time ON public.audit_events USING btree (impersonator_user_id, created_at);


--
-- Name: idx_audit_tenant_time; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_audit_tenant_time ON public.audit_events USING btree (tenant_id, created_at);


--
-- Name: idx_automation_logs_rule; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_automation_logs_rule ON public.automation_logs USING btree (tenant_id, automation_rule_id, created_at);


--
-- Name: idx_automation_rules_tenant_event; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_automation_rules_tenant_event ON public.automation_rules USING btree (tenant_id, trigger_event);


--
-- Name: idx_blocks_tenant_time; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_blocks_tenant_time ON public.availability_blocks USING btree (tenant_id, starts_at, ends_at);


--
-- Name: idx_branch_hours_branch; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_branch_hours_branch ON public.branch_hours USING btree (branch_id, weekday);


--
-- Name: idx_branches_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_branches_tenant ON public.branches USING btree (tenant_id);


--
-- Name: idx_campaign_recipients_campaign; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_campaign_recipients_campaign ON public.marketing_campaign_recipients USING btree (marketing_campaign_id, status);


--
-- Name: idx_care_record_addenda_record; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_care_record_addenda_record ON public.care_record_addenda USING btree (tenant_id, care_record_id);


--
-- Name: idx_care_records_appointment; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX idx_care_records_appointment ON public.care_records USING btree (appointment_id) WHERE (appointment_id IS NOT NULL);


--
-- Name: idx_care_records_customer; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_care_records_customer ON public.care_records USING btree (tenant_id, customer_id, created_at);


--
-- Name: idx_cash_movements_session; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cash_movements_session ON public.cash_movements USING btree (tenant_id, cash_session_id);


--
-- Name: idx_cash_sessions_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cash_sessions_tenant ON public.cash_sessions USING btree (tenant_id, opened_at);


--
-- Name: idx_companies_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_companies_tenant ON public.companies USING btree (tenant_id);


--
-- Name: idx_coupon_redemptions_coupon; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_coupon_redemptions_coupon ON public.coupon_redemptions USING btree (tenant_id, coupon_id);


--
-- Name: idx_currency_changes_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_currency_changes_tenant ON public.currency_changes USING btree (tenant_id, created_at DESC);


--
-- Name: idx_customer_dependents_customer; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_customer_dependents_customer ON public.customer_dependents USING btree (tenant_id, customer_id);


--
-- Name: idx_customer_messages_customer; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_customer_messages_customer ON public.customer_messages USING btree (tenant_id, customer_id, created_at);


--
-- Name: idx_customer_package_events; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_customer_package_events ON public.customer_package_events USING btree (customer_package_id, created_at);


--
-- Name: idx_customer_packages_customer; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_customer_packages_customer ON public.customer_packages USING btree (tenant_id, customer_id);


--
-- Name: idx_customer_packages_sale; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_customer_packages_sale ON public.customer_packages USING btree (sale_id);


--
-- Name: idx_customer_packages_status; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_customer_packages_status ON public.customer_packages USING btree (tenant_id, status, expires_at);


--
-- Name: idx_customer_stage_changes_customer; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_customer_stage_changes_customer ON public.customer_stage_changes USING btree (customer_id, created_at DESC);


--
-- Name: idx_customers_login; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_customers_login ON public.customers USING btree (lower((email)::text)) WHERE (password_hash IS NOT NULL);


--
-- Name: idx_customers_status; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_customers_status ON public.customers USING btree (status_id);


--
-- Name: idx_customers_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_customers_tenant ON public.customers USING btree (tenant_id);


--
-- Name: idx_customers_tenant_document; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_customers_tenant_document ON public.customers USING btree (tenant_id, document_number);


--
-- Name: idx_customers_tenant_email; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_customers_tenant_email ON public.customers USING btree (tenant_id, email);


--
-- Name: idx_customers_tenant_phone; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_customers_tenant_phone ON public.customers USING btree (tenant_id, phone);


--
-- Name: idx_gift_card_transactions_card; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_gift_card_transactions_card ON public.gift_card_transactions USING btree (tenant_id, gift_card_id);


--
-- Name: idx_holidays_tenant_date; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_holidays_tenant_date ON public.holidays USING btree (tenant_id, date);


--
-- Name: idx_holidays_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX idx_holidays_unique ON public.holidays USING btree (tenant_id, date, COALESCE(branch_id, '00000000-0000-0000-0000-000000000000'::uuid));


--
-- Name: idx_inventory_movements_product; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_inventory_movements_product ON public.inventory_movements USING btree (tenant_id, product_id, created_at);


--
-- Name: idx_inventory_movements_warehouse; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_inventory_movements_warehouse ON public.inventory_movements USING btree (tenant_id, warehouse_id, created_at);


--
-- Name: idx_invoices_retry; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_invoices_retry ON public.invoices USING btree (next_attempt_at) WHERE (((status)::text = 'issued'::text) AND ((sunat_status)::text = 'pending'::text));


--
-- Name: idx_invoices_sale; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_invoices_sale ON public.invoices USING btree (tenant_id, sale_id);


--
-- Name: idx_loyalty_transactions_customer; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_loyalty_transactions_customer ON public.loyalty_transactions USING btree (tenant_id, customer_id, created_at);


--
-- Name: idx_marketing_campaigns_tenant_status; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_marketing_campaigns_tenant_status ON public.marketing_campaigns USING btree (tenant_id, status);


--
-- Name: idx_memberships_customer; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_memberships_customer ON public.memberships USING btree (tenant_id, customer_id);


--
-- Name: idx_memberships_status_end; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_memberships_status_end ON public.memberships USING btree (tenant_id, status, ends_at);


--
-- Name: idx_messages_customer; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_messages_customer ON public.messages USING btree (tenant_id, customer_id);


--
-- Name: idx_messages_due; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_messages_due ON public.messages USING btree (status, scheduled_at) WHERE ((status)::text = ANY (ARRAY[('scheduled'::character varying)::text, ('queued'::character varying)::text]));


--
-- Name: idx_messages_month_usage; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_messages_month_usage ON public.messages USING btree (tenant_id, channel, sent_at) WHERE ((status)::text = ANY (ARRAY[('sent'::character varying)::text, ('simulated'::character varying)::text, ('delivered'::character varying)::text, ('read'::character varying)::text]));


--
-- Name: idx_messages_provider_message; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_messages_provider_message ON public.messages USING btree (provider_message_id) WHERE (provider_message_id IS NOT NULL);


--
-- Name: idx_messages_tenant_created; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_messages_tenant_created ON public.messages USING btree (tenant_id, created_at DESC);


--
-- Name: idx_package_usages_package; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_package_usages_package ON public.package_usages USING btree (tenant_id, customer_package_id);


--
-- Name: idx_payment_events_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_payment_events_tenant ON public.payment_events USING btree (tenant_id, created_at);


--
-- Name: idx_payment_links_sale; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_payment_links_sale ON public.payment_links USING btree (sale_id);


--
-- Name: idx_payment_links_slot; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_payment_links_slot ON public.payment_links USING btree (professional_id, starts_at) WHERE (((purpose)::text = 'deposit'::text) AND ((status)::text = 'pending'::text));


--
-- Name: idx_payment_links_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_payment_links_tenant ON public.payment_links USING btree (tenant_id, status, created_at);


--
-- Name: idx_payments_sale; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_payments_sale ON public.payments USING btree (tenant_id, sale_id);


--
-- Name: idx_payments_tenant_created; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_payments_tenant_created ON public.payments USING btree (tenant_id, created_at);


--
-- Name: idx_pipeline_stages_pipeline; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_pipeline_stages_pipeline ON public.pipeline_stages USING btree (pipeline_id);


--
-- Name: idx_products_tenant_barcode; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_products_tenant_barcode ON public.products USING btree (tenant_id, barcode);


--
-- Name: idx_products_tenant_status; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_products_tenant_status ON public.products USING btree (tenant_id, status);


--
-- Name: idx_prof_schedule; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_prof_schedule ON public.professional_schedules USING btree (tenant_id, professional_id, branch_id, weekday);


--
-- Name: idx_professionals_document; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_professionals_document ON public.professionals USING btree (tenant_id, document_number);


--
-- Name: idx_professionals_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_professionals_tenant ON public.professionals USING btree (tenant_id);


--
-- Name: idx_purchase_order_items_order; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_purchase_order_items_order ON public.purchase_order_items USING btree (tenant_id, purchase_order_id);


--
-- Name: idx_quote_items_quote; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_quote_items_quote ON public.quote_items USING btree (tenant_id, quote_id);


--
-- Name: idx_quote_status_history_quote; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_quote_status_history_quote ON public.quote_status_history USING btree (tenant_id, quote_id);


--
-- Name: idx_quotes_customer; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_quotes_customer ON public.quotes USING btree (tenant_id, customer_id);


--
-- Name: idx_quotes_tenant_status; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_quotes_tenant_status ON public.quotes USING btree (tenant_id, status);


--
-- Name: idx_recalls_customer; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_recalls_customer ON public.recalls USING btree (tenant_id, customer_id);


--
-- Name: idx_recalls_tenant_due; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_recalls_tenant_due ON public.recalls USING btree (tenant_id, status, due_date);


--
-- Name: idx_roles_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_roles_tenant ON public.roles USING btree (tenant_id);


--
-- Name: idx_rooms_branch; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_rooms_branch ON public.rooms USING btree (branch_id);


--
-- Name: idx_sale_items_appointment; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_sale_items_appointment ON public.sale_items USING btree (appointment_id) WHERE (appointment_id IS NOT NULL);


--
-- Name: idx_sale_items_sale; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_sale_items_sale ON public.sale_items USING btree (tenant_id, sale_id);


--
-- Name: idx_sale_refunds_sale; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_sale_refunds_sale ON public.sale_refunds USING btree (tenant_id, sale_id);


--
-- Name: idx_sales_appointment; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_sales_appointment ON public.sales USING btree (tenant_id, appointment_id);


--
-- Name: idx_sales_currency; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_sales_currency ON public.sales USING btree (tenant_id, currency);


--
-- Name: idx_sales_tenant_created; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_sales_tenant_created ON public.sales USING btree (tenant_id, created_at);


--
-- Name: idx_services_tenant_status; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_services_tenant_status ON public.services USING btree (tenant_id, status_id);


--
-- Name: idx_specialties_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_specialties_tenant ON public.specialties USING btree (tenant_id);


--
-- Name: idx_statuses_tenant_module; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_statuses_tenant_module ON public.statuses USING btree (tenant_id, module_id);


--
-- Name: idx_stock_balances_tenant_product; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_stock_balances_tenant_product ON public.stock_balances USING btree (tenant_id, product_id);


--
-- Name: idx_stock_transfer_items_transfer; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_stock_transfer_items_transfer ON public.stock_transfer_items USING btree (tenant_id, stock_transfer_id);


--
-- Name: idx_subscription_invoices_subscription; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_subscription_invoices_subscription ON public.subscription_invoices USING btree (subscription_id);


--
-- Name: idx_subscription_invoices_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_subscription_invoices_tenant ON public.subscription_invoices USING btree (tenant_id);


--
-- Name: idx_subscriptions_status; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_subscriptions_status ON public.subscriptions USING btree (status);


--
-- Name: idx_subscriptions_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_subscriptions_tenant ON public.subscriptions USING btree (tenant_id);


--
-- Name: idx_suppliers_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_suppliers_tenant ON public.suppliers USING btree (tenant_id);


--
-- Name: idx_tenant_contacts_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_tenant_contacts_tenant ON public.tenant_contacts USING btree (tenant_id);


--
-- Name: idx_tenants_business_type; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_tenants_business_type ON public.tenants USING btree (business_type_id);


--
-- Name: idx_units_global_abbr; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX idx_units_global_abbr ON public.units USING btree (abbreviation) WHERE (tenant_id IS NULL);


--
-- Name: idx_units_tenant_abbr; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX idx_units_tenant_abbr ON public.units USING btree (tenant_id, abbreviation) WHERE (tenant_id IS NOT NULL);


--
-- Name: idx_user_notifications_inbox; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_user_notifications_inbox ON public.user_notifications USING btree (user_id, created_at DESC);


--
-- Name: idx_user_notifications_unread; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_user_notifications_unread ON public.user_notifications USING btree (user_id) WHERE (read_at IS NULL);


--
-- Name: idx_user_permissions_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_user_permissions_tenant ON public.user_permissions USING btree (tenant_id, user_id);


--
-- Name: idx_user_roles_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_user_roles_tenant ON public.user_roles USING btree (tenant_id, user_id);


--
-- Name: idx_users_saas_email; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX idx_users_saas_email ON public.users USING btree (email) WHERE (tenant_id IS NULL);


--
-- Name: idx_users_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_users_tenant ON public.users USING btree (tenant_id);


--
-- Name: idx_users_tenant_email; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX idx_users_tenant_email ON public.users USING btree (tenant_id, email) WHERE (tenant_id IS NOT NULL);


--
-- Name: idx_waitlist_customer; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_waitlist_customer ON public.waitlist_entries USING btree (tenant_id, customer_id);


--
-- Name: idx_waitlist_tenant_status; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_waitlist_tenant_status ON public.waitlist_entries USING btree (tenant_id, branch_id, status, date_from);


--
-- Name: integration_logs_tenant_id_kind_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX integration_logs_tenant_id_kind_created_at_index ON public.integration_logs USING btree (tenant_id, kind, created_at);


--
-- Name: jobs_queue_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX jobs_queue_index ON public.jobs USING btree (queue);


--
-- Name: marketplace_listings_status_business_group_slug_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX marketplace_listings_status_business_group_slug_index ON public.marketplace_listings USING btree (status, business_group_slug);


--
-- Name: marketplace_listings_status_business_type_slug_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX marketplace_listings_status_business_type_slug_index ON public.marketplace_listings USING btree (status, business_type_slug);


--
-- Name: marketplace_locations_district_slug_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX marketplace_locations_district_slug_index ON public.marketplace_locations USING btree (district_slug);


--
-- Name: marketplace_locations_listing_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX marketplace_locations_listing_id_index ON public.marketplace_locations USING btree (listing_id);


--
-- Name: marketplace_photos_listing_id_kind_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX marketplace_photos_listing_id_kind_index ON public.marketplace_photos USING btree (listing_id, kind);


--
-- Name: marketplace_redirects_tenant_ref_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX marketplace_redirects_tenant_ref_index ON public.marketplace_redirects USING btree (tenant_ref);


--
-- Name: marketplace_reports_status_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX marketplace_reports_status_created_at_index ON public.marketplace_reports USING btree (status, created_at);


--
-- Name: marketplace_reviews_listing_id_reviewed_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX marketplace_reviews_listing_id_reviewed_at_index ON public.marketplace_reviews USING btree (listing_id, reviewed_at);


--
-- Name: marketplace_services_listing_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX marketplace_services_listing_id_index ON public.marketplace_services USING btree (listing_id);


--
-- Name: membership_events_membership_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX membership_events_membership_id_created_at_index ON public.membership_events USING btree (membership_id, created_at);


--
-- Name: membership_plans_name_alive; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX membership_plans_name_alive ON public.membership_plans USING btree (tenant_id, lower((name)::text)) WHERE (deleted_at IS NULL);


--
-- Name: membership_usages_membership_id_period_start_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX membership_usages_membership_id_period_start_index ON public.membership_usages USING btree (membership_id, period_start);


--
-- Name: payment_qr_codes_branch_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX payment_qr_codes_branch_unique ON public.payment_qr_codes USING btree (tenant_id, branch_id, method) WHERE (branch_id IS NOT NULL);


--
-- Name: payment_qr_codes_company_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX payment_qr_codes_company_unique ON public.payment_qr_codes USING btree (tenant_id, method) WHERE (branch_id IS NULL);


--
-- Name: payment_vouchers_tenant_id_status_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX payment_vouchers_tenant_id_status_index ON public.payment_vouchers USING btree (tenant_id, status);


--
-- Name: payment_webhooks_owner_key_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX payment_webhooks_owner_key_created_at_index ON public.payment_webhooks USING btree (owner_key, created_at);


--
-- Name: payment_webhooks_status_next_retry_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX payment_webhooks_status_next_retry_at_index ON public.payment_webhooks USING btree (status, next_retry_at);


--
-- Name: payments_tenant_id_reconciled_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX payments_tenant_id_reconciled_at_index ON public.payments USING btree (tenant_id, reconciled_at);


--
-- Name: pipelines_tenant_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX pipelines_tenant_unique ON public.pipelines USING btree (tenant_id) WHERE (tenant_id IS NOT NULL);


--
-- Name: plan_payments_status_kind_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX plan_payments_status_kind_index ON public.plan_payments USING btree (status, kind);


--
-- Name: plan_payments_tenant_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX plan_payments_tenant_id_created_at_index ON public.plan_payments USING btree (tenant_id, created_at);


--
-- Name: platform_audit_logs_action_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX platform_audit_logs_action_index ON public.platform_audit_logs USING btree (action);


--
-- Name: platform_audit_logs_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX platform_audit_logs_created_at_index ON public.platform_audit_logs USING btree (created_at);


--
-- Name: platform_audit_logs_tenant_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX platform_audit_logs_tenant_id_created_at_index ON public.platform_audit_logs USING btree (tenant_id, created_at);


--
-- Name: platform_integration_logs_kind_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX platform_integration_logs_kind_created_at_index ON public.platform_integration_logs USING btree (kind, created_at);


--
-- Name: platform_integrations_kind_provider_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX platform_integrations_kind_provider_unique ON public.platform_integrations USING btree (kind, provider);


--
-- Name: products_tenant_id_sku_active_key; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX products_tenant_id_sku_active_key ON public.products USING btree (tenant_id, sku) WHERE (deleted_at IS NULL);


--
-- Name: recalls_tenant_id_closed_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recalls_tenant_id_closed_at_index ON public.recalls USING btree (tenant_id, closed_at);


--
-- Name: refund_requests_sale_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX refund_requests_sale_id_index ON public.refund_requests USING btree (sale_id);


--
-- Name: refund_requests_tenant_id_status_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX refund_requests_tenant_id_status_index ON public.refund_requests USING btree (tenant_id, status);


--
-- Name: room_blocks_tenant_id_room_id_starts_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX room_blocks_tenant_id_room_id_starts_at_index ON public.room_blocks USING btree (tenant_id, room_id, starts_at);


--
-- Name: saas_announcements_starts_at_ends_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX saas_announcements_starts_at_ends_at_index ON public.saas_announcements USING btree (starts_at, ends_at);


--
-- Name: saas_cancellations_tenant_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX saas_cancellations_tenant_id_created_at_index ON public.saas_cancellations USING btree (tenant_id, created_at);


--
-- Name: saas_coupon_redemptions_subscription_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX saas_coupon_redemptions_subscription_id_index ON public.saas_coupon_redemptions USING btree (subscription_id);


--
-- Name: saas_dunning_attempts_auto_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX saas_dunning_attempts_auto_unique ON public.saas_dunning_attempts USING btree (subscription_id, period_end, day, kind) WHERE (actor_id IS NULL);


--
-- Name: saas_dunning_attempts_subscription_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX saas_dunning_attempts_subscription_id_created_at_index ON public.saas_dunning_attempts USING btree (subscription_id, created_at);


--
-- Name: saas_events_occurred_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX saas_events_occurred_at_index ON public.saas_events USING btree (occurred_at);


--
-- Name: saas_events_tenant_id_occurred_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX saas_events_tenant_id_occurred_at_index ON public.saas_events USING btree (tenant_id, occurred_at);


--
-- Name: saas_payment_methods_tenant_id_status_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX saas_payment_methods_tenant_id_status_index ON public.saas_payment_methods USING btree (tenant_id, status);


--
-- Name: saas_referrals_referrer_tenant_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX saas_referrals_referrer_tenant_id_index ON public.saas_referrals USING btree (referrer_tenant_id);


--
-- Name: saas_support_messages_ticket_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX saas_support_messages_ticket_id_created_at_index ON public.saas_support_messages USING btree (ticket_id, created_at);


--
-- Name: saas_support_sessions_tenant_id_started_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX saas_support_sessions_tenant_id_started_at_index ON public.saas_support_sessions USING btree (tenant_id, started_at);


--
-- Name: saas_support_tickets_status_due_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX saas_support_tickets_status_due_at_index ON public.saas_support_tickets USING btree (status, due_at);


--
-- Name: saas_support_tickets_tenant_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX saas_support_tickets_tenant_id_created_at_index ON public.saas_support_tickets USING btree (tenant_id, created_at);


--
-- Name: sample_records_tenant_id_table_name_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sample_records_tenant_id_table_name_index ON public.sample_records USING btree (tenant_id, table_name);


--
-- Name: service_branches_branch_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX service_branches_branch_id_index ON public.service_branches USING btree (branch_id);


--
-- Name: service_rooms_tenant_id_room_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX service_rooms_tenant_id_room_id_index ON public.service_rooms USING btree (tenant_id, room_id);


--
-- Name: services_tenant_code_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX services_tenant_code_unique ON public.services USING btree (tenant_id, lower(TRIM(BOTH FROM code))) WHERE ((code IS NOT NULL) AND (TRIM(BOTH FROM code) <> ''::text));


--
-- Name: slot_holds_tenant_id_professional_id_held_until_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX slot_holds_tenant_id_professional_id_held_until_index ON public.slot_holds USING btree (tenant_id, professional_id, held_until);


--
-- Name: subscription_invoices_sunat_status_next_attempt_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX subscription_invoices_sunat_status_next_attempt_at_index ON public.subscription_invoices USING btree (sunat_status, next_attempt_at);


--
-- Name: surveys_appointment_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX surveys_appointment_idx ON public.surveys USING btree (appointment_id);


--
-- Name: surveys_customer_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX surveys_customer_idx ON public.surveys USING btree (customer_id);


--
-- Name: surveys_professional_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX surveys_professional_idx ON public.surveys USING btree (professional_id);


--
-- Name: surveys_published_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX surveys_published_idx ON public.surveys USING btree (tenant_id, published) WHERE published;


--
-- Name: surveys_tenant_answered_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX surveys_tenant_answered_idx ON public.surveys USING btree (tenant_id, answered_at);


--
-- Name: surveys_tenant_status_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX surveys_tenant_status_idx ON public.surveys USING btree (tenant_id, status, send_at);


--
-- Name: surveys_token_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX surveys_token_idx ON public.surveys USING btree (token);


--
-- Name: tenant_integrations_tenant_kind_provider_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX tenant_integrations_tenant_kind_provider_unique ON public.tenant_integrations USING btree (tenant_id, kind, provider);


--
-- Name: tenants_slug_lower_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX tenants_slug_lower_unique ON public.tenants USING btree (lower((slug)::text));


--
-- Name: uq_cash_sessions_open; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX uq_cash_sessions_open ON public.cash_sessions USING btree (cash_register_id) WHERE ((status)::text = 'open'::text);


--
-- Name: uq_package_plans_name; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX uq_package_plans_name ON public.package_plans USING btree (tenant_id, lower((name)::text)) WHERE (deleted_at IS NULL);


--
-- Name: uq_package_usages_appointment; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX uq_package_usages_appointment ON public.package_usages USING btree (appointment_id) WHERE (appointment_id IS NOT NULL);


--
-- Name: waitlist_offers_appointment_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX waitlist_offers_appointment_idx ON public.waitlist_offers USING btree (appointment_id);


--
-- Name: waitlist_offers_open_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX waitlist_offers_open_idx ON public.waitlist_offers USING btree (tenant_id, status, expires_at);


--
-- Name: walkin_entries_appointment_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX walkin_entries_appointment_idx ON public.walkin_entries USING btree (appointment_id);


--
-- Name: walkin_entries_tenant_arrived_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX walkin_entries_tenant_arrived_idx ON public.walkin_entries USING btree (tenant_id, arrived_at DESC);


--
-- Name: walkin_entries_tenant_branch_status_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX walkin_entries_tenant_branch_status_idx ON public.walkin_entries USING btree (tenant_id, branch_id, status, arrived_at);


--
-- Name: walkin_entries_tenant_customer_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX walkin_entries_tenant_customer_idx ON public.walkin_entries USING btree (tenant_id, customer_id, status);


--
-- Name: web_lead_events_lead_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX web_lead_events_lead_id_created_at_index ON public.web_lead_events USING btree (lead_id, created_at);


--
-- Name: web_leads_stage_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX web_leads_stage_created_at_index ON public.web_leads USING btree (stage, created_at);


--
-- Name: web_leads_tenant_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX web_leads_tenant_id_index ON public.web_leads USING btree (tenant_id);


--
-- Name: web_posts_status_published_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX web_posts_status_published_at_index ON public.web_posts USING btree (status, published_at);


--
-- Name: webhook_deliveries_status_next_attempt_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX webhook_deliveries_status_next_attempt_at_index ON public.webhook_deliveries USING btree (status, next_attempt_at);


--
-- Name: webhook_deliveries_webhook_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX webhook_deliveries_webhook_id_created_at_index ON public.webhook_deliveries USING btree (webhook_id, created_at);


--
-- Name: webhook_endpoints_tenant_id_active_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX webhook_endpoints_tenant_id_active_index ON public.webhook_endpoints USING btree (tenant_id, active);


--
-- Name: whatsapp_conversations_tenant_email_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX whatsapp_conversations_tenant_email_unique ON public.whatsapp_conversations USING btree (tenant_id, lower((email)::text)) WHERE ((channel)::text = 'email'::text);


--
-- Name: whatsapp_conversations_tenant_id_last_message_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX whatsapp_conversations_tenant_id_last_message_at_index ON public.whatsapp_conversations USING btree (tenant_id, last_message_at);


--
-- Name: whatsapp_messages_conversation_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX whatsapp_messages_conversation_id_created_at_index ON public.whatsapp_messages USING btree (conversation_id, created_at);


--
-- Name: whatsapp_messages_tenant_id_provider_message_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX whatsapp_messages_tenant_id_provider_message_id_index ON public.whatsapp_messages USING btree (tenant_id, provider_message_id);


--
-- Name: appointments appointments_buffer_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER appointments_buffer_guard BEFORE INSERT OR UPDATE ON public.appointments FOR EACH ROW EXECUTE FUNCTION public.appointments_buffer_guard();


--
-- Name: audit_events audit_events_sin_cambios; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER audit_events_sin_cambios BEFORE DELETE OR UPDATE ON public.audit_events FOR EACH ROW EXECUTE FUNCTION public.audit_events_inalterable();


--
-- Name: audit_events audit_events_sin_vaciar; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER audit_events_sin_vaciar BEFORE TRUNCATE ON public.audit_events FOR EACH STATEMENT EXECUTE FUNCTION public.audit_events_inalterable();


--
-- Name: complaints complaints_keep_original; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER complaints_keep_original BEFORE UPDATE ON public.complaints FOR EACH ROW EXECUTE FUNCTION public.complaints_keep_original();


--
-- Name: platform_audit_logs platform_audit_logs_sin_cambios; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER platform_audit_logs_sin_cambios BEFORE DELETE OR UPDATE ON public.platform_audit_logs FOR EACH ROW EXECUTE FUNCTION public.platform_audit_logs_inalterable();


--
-- Name: platform_audit_logs platform_audit_logs_sin_vaciar; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER platform_audit_logs_sin_vaciar BEFORE TRUNCATE ON public.platform_audit_logs FOR EACH STATEMENT EXECUTE FUNCTION public.platform_audit_logs_inalterable();


--
-- Name: api_keys api_keys_created_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.api_keys
    ADD CONSTRAINT api_keys_created_by_foreign FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: api_keys api_keys_revoked_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.api_keys
    ADD CONSTRAINT api_keys_revoked_by_foreign FOREIGN KEY (revoked_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: api_keys api_keys_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.api_keys
    ADD CONSTRAINT api_keys_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: appointment_series appointment_series_customer_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointment_series
    ADD CONSTRAINT appointment_series_customer_id_foreign FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE CASCADE;


--
-- Name: appointment_series appointment_series_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointment_series
    ADD CONSTRAINT appointment_series_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: appointment_status_history appointment_status_history_actor_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointment_status_history
    ADD CONSTRAINT appointment_status_history_actor_customer_id_fkey FOREIGN KEY (actor_customer_id) REFERENCES public.customers(id) ON DELETE SET NULL;


--
-- Name: appointment_status_history appointment_status_history_actor_user_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointment_status_history
    ADD CONSTRAINT appointment_status_history_actor_user_id_fkey FOREIGN KEY (actor_user_id) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: appointment_status_history appointment_status_history_appointment_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointment_status_history
    ADD CONSTRAINT appointment_status_history_appointment_id_fkey FOREIGN KEY (appointment_id) REFERENCES public.appointments(id) ON DELETE CASCADE;


--
-- Name: appointment_status_history appointment_status_history_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointment_status_history
    ADD CONSTRAINT appointment_status_history_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: appointments appointments_branch_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointments
    ADD CONSTRAINT appointments_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES public.branches(id) ON DELETE CASCADE;


--
-- Name: appointments appointments_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointments
    ADD CONSTRAINT appointments_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: appointments appointments_currency_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointments
    ADD CONSTRAINT appointments_currency_fkey FOREIGN KEY (currency) REFERENCES public.currencies(code);


--
-- Name: appointments appointments_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointments
    ADD CONSTRAINT appointments_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE CASCADE;


--
-- Name: appointments appointments_customer_package_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointments
    ADD CONSTRAINT appointments_customer_package_id_fkey FOREIGN KEY (customer_package_id) REFERENCES public.customer_packages(id) ON DELETE SET NULL;


--
-- Name: appointments appointments_professional_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointments
    ADD CONSTRAINT appointments_professional_id_fkey FOREIGN KEY (professional_id) REFERENCES public.professionals(id) ON DELETE RESTRICT;


--
-- Name: appointments appointments_room_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointments
    ADD CONSTRAINT appointments_room_id_fkey FOREIGN KEY (room_id) REFERENCES public.rooms(id) ON DELETE SET NULL;


--
-- Name: appointments appointments_series_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointments
    ADD CONSTRAINT appointments_series_id_foreign FOREIGN KEY (series_id) REFERENCES public.appointment_series(id) ON DELETE SET NULL;


--
-- Name: appointments appointments_service_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointments
    ADD CONSTRAINT appointments_service_id_fkey FOREIGN KEY (service_id) REFERENCES public.services(id) ON DELETE RESTRICT;


--
-- Name: appointments appointments_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointments
    ADD CONSTRAINT appointments_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: assistant_logs assistant_logs_conversation_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.assistant_logs
    ADD CONSTRAINT assistant_logs_conversation_id_foreign FOREIGN KEY (conversation_id) REFERENCES public.whatsapp_conversations(id) ON DELETE CASCADE;


--
-- Name: assistant_logs assistant_logs_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.assistant_logs
    ADD CONSTRAINT assistant_logs_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: audit_events audit_events_actor_user_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.audit_events
    ADD CONSTRAINT audit_events_actor_user_id_fkey FOREIGN KEY (actor_user_id) REFERENCES public.users(id);


--
-- Name: audit_events audit_events_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.audit_events
    ADD CONSTRAINT audit_events_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id);


--
-- Name: automation_logs automation_logs_appointment_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.automation_logs
    ADD CONSTRAINT automation_logs_appointment_id_fkey FOREIGN KEY (appointment_id) REFERENCES public.appointments(id) ON DELETE SET NULL;


--
-- Name: automation_logs automation_logs_automation_rule_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.automation_logs
    ADD CONSTRAINT automation_logs_automation_rule_id_fkey FOREIGN KEY (automation_rule_id) REFERENCES public.automation_rules(id) ON DELETE CASCADE;


--
-- Name: automation_logs automation_logs_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.automation_logs
    ADD CONSTRAINT automation_logs_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE SET NULL;


--
-- Name: automation_logs automation_logs_message_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.automation_logs
    ADD CONSTRAINT automation_logs_message_id_fkey FOREIGN KEY (message_id) REFERENCES public.messages(id) ON DELETE SET NULL;


--
-- Name: automation_logs automation_logs_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.automation_logs
    ADD CONSTRAINT automation_logs_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: automation_rules automation_rules_coupon_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.automation_rules
    ADD CONSTRAINT automation_rules_coupon_id_fkey FOREIGN KEY (coupon_id) REFERENCES public.coupons(id) ON DELETE SET NULL;


--
-- Name: automation_rules automation_rules_marketing_template_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.automation_rules
    ADD CONSTRAINT automation_rules_marketing_template_id_fkey FOREIGN KEY (marketing_template_id) REFERENCES public.marketing_templates(id) ON DELETE SET NULL;


--
-- Name: automation_rules automation_rules_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.automation_rules
    ADD CONSTRAINT automation_rules_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: automation_rules automation_rules_updated_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.automation_rules
    ADD CONSTRAINT automation_rules_updated_by_fkey FOREIGN KEY (updated_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: availability_blocks availability_blocks_branch_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.availability_blocks
    ADD CONSTRAINT availability_blocks_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES public.branches(id);


--
-- Name: availability_blocks availability_blocks_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.availability_blocks
    ADD CONSTRAINT availability_blocks_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: availability_blocks availability_blocks_professional_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.availability_blocks
    ADD CONSTRAINT availability_blocks_professional_id_fkey FOREIGN KEY (professional_id) REFERENCES public.professionals(id);


--
-- Name: availability_blocks availability_blocks_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.availability_blocks
    ADD CONSTRAINT availability_blocks_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id);


--
-- Name: backups backups_created_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.backups
    ADD CONSTRAINT backups_created_by_foreign FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: backups backups_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.backups
    ADD CONSTRAINT backups_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: blog_posts blog_posts_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.blog_posts
    ADD CONSTRAINT blog_posts_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: branch_hours branch_hours_branch_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.branch_hours
    ADD CONSTRAINT branch_hours_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES public.branches(id) ON DELETE CASCADE;


--
-- Name: branch_hours branch_hours_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.branch_hours
    ADD CONSTRAINT branch_hours_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: branches branches_company_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.branches
    ADD CONSTRAINT branches_company_id_fkey FOREIGN KEY (company_id) REFERENCES public.companies(id);


--
-- Name: branches branches_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.branches
    ADD CONSTRAINT branches_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id);


--
-- Name: business_type_versions business_type_versions_business_type_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.business_type_versions
    ADD CONSTRAINT business_type_versions_business_type_id_foreign FOREIGN KEY (business_type_id) REFERENCES public.business_types(id) ON DELETE CASCADE;


--
-- Name: calendar_feeds calendar_feeds_branch_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.calendar_feeds
    ADD CONSTRAINT calendar_feeds_branch_id_foreign FOREIGN KEY (branch_id) REFERENCES public.branches(id) ON DELETE CASCADE;


--
-- Name: calendar_feeds calendar_feeds_created_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.calendar_feeds
    ADD CONSTRAINT calendar_feeds_created_by_foreign FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: calendar_feeds calendar_feeds_professional_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.calendar_feeds
    ADD CONSTRAINT calendar_feeds_professional_id_foreign FOREIGN KEY (professional_id) REFERENCES public.professionals(id) ON DELETE CASCADE;


--
-- Name: calendar_feeds calendar_feeds_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.calendar_feeds
    ADD CONSTRAINT calendar_feeds_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: care_record_addenda care_record_addenda_author_user_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.care_record_addenda
    ADD CONSTRAINT care_record_addenda_author_user_id_fkey FOREIGN KEY (author_user_id) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: care_record_addenda care_record_addenda_care_record_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.care_record_addenda
    ADD CONSTRAINT care_record_addenda_care_record_id_fkey FOREIGN KEY (care_record_id) REFERENCES public.care_records(id) ON DELETE CASCADE;


--
-- Name: care_record_addenda care_record_addenda_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.care_record_addenda
    ADD CONSTRAINT care_record_addenda_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: care_record_files care_record_files_care_record_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.care_record_files
    ADD CONSTRAINT care_record_files_care_record_id_foreign FOREIGN KEY (care_record_id) REFERENCES public.care_records(id) ON DELETE CASCADE;


--
-- Name: care_record_files care_record_files_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.care_record_files
    ADD CONSTRAINT care_record_files_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: care_record_files care_record_files_uploaded_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.care_record_files
    ADD CONSTRAINT care_record_files_uploaded_by_foreign FOREIGN KEY (uploaded_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: care_record_reads care_record_reads_care_record_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.care_record_reads
    ADD CONSTRAINT care_record_reads_care_record_id_foreign FOREIGN KEY (care_record_id) REFERENCES public.care_records(id) ON DELETE CASCADE;


--
-- Name: care_record_reads care_record_reads_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.care_record_reads
    ADD CONSTRAINT care_record_reads_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: care_record_reads care_record_reads_user_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.care_record_reads
    ADD CONSTRAINT care_record_reads_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: care_records care_records_appointment_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.care_records
    ADD CONSTRAINT care_records_appointment_id_fkey FOREIGN KEY (appointment_id) REFERENCES public.appointments(id) ON DELETE SET NULL;


--
-- Name: care_records care_records_branch_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.care_records
    ADD CONSTRAINT care_records_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES public.branches(id) ON DELETE SET NULL;


--
-- Name: care_records care_records_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.care_records
    ADD CONSTRAINT care_records_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: care_records care_records_customer_dependent_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.care_records
    ADD CONSTRAINT care_records_customer_dependent_id_fkey FOREIGN KEY (customer_dependent_id) REFERENCES public.customer_dependents(id) ON DELETE SET NULL;


--
-- Name: care_records care_records_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.care_records
    ADD CONSTRAINT care_records_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE CASCADE;


--
-- Name: care_records care_records_professional_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.care_records
    ADD CONSTRAINT care_records_professional_id_fkey FOREIGN KEY (professional_id) REFERENCES public.professionals(id) ON DELETE SET NULL;


--
-- Name: care_records care_records_record_template_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.care_records
    ADD CONSTRAINT care_records_record_template_id_fkey FOREIGN KEY (record_template_id) REFERENCES public.record_templates(id) ON DELETE SET NULL;


--
-- Name: care_records care_records_signed_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.care_records
    ADD CONSTRAINT care_records_signed_by_fkey FOREIGN KEY (signed_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: care_records care_records_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.care_records
    ADD CONSTRAINT care_records_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: cash_movements cash_movements_cash_session_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cash_movements
    ADD CONSTRAINT cash_movements_cash_session_id_fkey FOREIGN KEY (cash_session_id) REFERENCES public.cash_sessions(id) ON DELETE CASCADE;


--
-- Name: cash_movements cash_movements_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cash_movements
    ADD CONSTRAINT cash_movements_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: cash_movements cash_movements_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cash_movements
    ADD CONSTRAINT cash_movements_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id);


--
-- Name: cash_registers cash_registers_branch_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cash_registers
    ADD CONSTRAINT cash_registers_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES public.branches(id) ON DELETE CASCADE;


--
-- Name: cash_registers cash_registers_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cash_registers
    ADD CONSTRAINT cash_registers_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: cash_sessions cash_sessions_branch_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cash_sessions
    ADD CONSTRAINT cash_sessions_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES public.branches(id);


--
-- Name: cash_sessions cash_sessions_cash_register_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cash_sessions
    ADD CONSTRAINT cash_sessions_cash_register_id_fkey FOREIGN KEY (cash_register_id) REFERENCES public.cash_registers(id);


--
-- Name: cash_sessions cash_sessions_closed_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cash_sessions
    ADD CONSTRAINT cash_sessions_closed_by_fkey FOREIGN KEY (closed_by) REFERENCES public.users(id);


--
-- Name: cash_sessions cash_sessions_currency_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cash_sessions
    ADD CONSTRAINT cash_sessions_currency_fkey FOREIGN KEY (currency) REFERENCES public.currencies(code);


--
-- Name: cash_sessions cash_sessions_opened_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cash_sessions
    ADD CONSTRAINT cash_sessions_opened_by_fkey FOREIGN KEY (opened_by) REFERENCES public.users(id);


--
-- Name: cash_sessions cash_sessions_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cash_sessions
    ADD CONSTRAINT cash_sessions_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: class_enrollments class_enrollments_class_session_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.class_enrollments
    ADD CONSTRAINT class_enrollments_class_session_id_fkey FOREIGN KEY (class_session_id) REFERENCES public.class_sessions(id) ON DELETE CASCADE;


--
-- Name: class_enrollments class_enrollments_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.class_enrollments
    ADD CONSTRAINT class_enrollments_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: class_enrollments class_enrollments_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.class_enrollments
    ADD CONSTRAINT class_enrollments_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE CASCADE;


--
-- Name: class_enrollments class_enrollments_customer_package_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.class_enrollments
    ADD CONSTRAINT class_enrollments_customer_package_id_fkey FOREIGN KEY (customer_package_id) REFERENCES public.customer_packages(id) ON DELETE SET NULL;


--
-- Name: class_enrollments class_enrollments_sale_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.class_enrollments
    ADD CONSTRAINT class_enrollments_sale_id_fkey FOREIGN KEY (sale_id) REFERENCES public.sales(id) ON DELETE SET NULL;


--
-- Name: class_enrollments class_enrollments_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.class_enrollments
    ADD CONSTRAINT class_enrollments_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: class_sessions class_sessions_branch_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.class_sessions
    ADD CONSTRAINT class_sessions_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES public.branches(id) ON DELETE CASCADE;


--
-- Name: class_sessions class_sessions_cancelled_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.class_sessions
    ADD CONSTRAINT class_sessions_cancelled_by_fkey FOREIGN KEY (cancelled_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: class_sessions class_sessions_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.class_sessions
    ADD CONSTRAINT class_sessions_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: class_sessions class_sessions_professional_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.class_sessions
    ADD CONSTRAINT class_sessions_professional_id_fkey FOREIGN KEY (professional_id) REFERENCES public.professionals(id) ON DELETE CASCADE;


--
-- Name: class_sessions class_sessions_room_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.class_sessions
    ADD CONSTRAINT class_sessions_room_id_fkey FOREIGN KEY (room_id) REFERENCES public.rooms(id) ON DELETE SET NULL;


--
-- Name: class_sessions class_sessions_service_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.class_sessions
    ADD CONSTRAINT class_sessions_service_id_fkey FOREIGN KEY (service_id) REFERENCES public.services(id) ON DELETE CASCADE;


--
-- Name: class_sessions class_sessions_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.class_sessions
    ADD CONSTRAINT class_sessions_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: commission_entries commission_entries_professional_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.commission_entries
    ADD CONSTRAINT commission_entries_professional_id_foreign FOREIGN KEY (professional_id) REFERENCES public.professionals(id) ON DELETE RESTRICT;


--
-- Name: commission_entries commission_entries_sale_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.commission_entries
    ADD CONSTRAINT commission_entries_sale_id_foreign FOREIGN KEY (sale_id) REFERENCES public.sales(id) ON DELETE SET NULL;


--
-- Name: commission_entries commission_entries_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.commission_entries
    ADD CONSTRAINT commission_entries_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: commission_rules commission_rules_category_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.commission_rules
    ADD CONSTRAINT commission_rules_category_id_foreign FOREIGN KEY (category_id) REFERENCES public.service_categories(id) ON DELETE CASCADE;


--
-- Name: commission_rules commission_rules_professional_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.commission_rules
    ADD CONSTRAINT commission_rules_professional_id_foreign FOREIGN KEY (professional_id) REFERENCES public.professionals(id) ON DELETE CASCADE;


--
-- Name: commission_rules commission_rules_service_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.commission_rules
    ADD CONSTRAINT commission_rules_service_id_foreign FOREIGN KEY (service_id) REFERENCES public.services(id) ON DELETE CASCADE;


--
-- Name: commission_rules commission_rules_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.commission_rules
    ADD CONSTRAINT commission_rules_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: companies companies_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.companies
    ADD CONSTRAINT companies_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id);


--
-- Name: complaints complaints_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.complaints
    ADD CONSTRAINT complaints_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: coupon_redemptions coupon_redemptions_coupon_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.coupon_redemptions
    ADD CONSTRAINT coupon_redemptions_coupon_id_fkey FOREIGN KEY (coupon_id) REFERENCES public.coupons(id) ON DELETE CASCADE;


--
-- Name: coupon_redemptions coupon_redemptions_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.coupon_redemptions
    ADD CONSTRAINT coupon_redemptions_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE SET NULL;


--
-- Name: coupon_redemptions coupon_redemptions_sale_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.coupon_redemptions
    ADD CONSTRAINT coupon_redemptions_sale_id_fkey FOREIGN KEY (sale_id) REFERENCES public.sales(id) ON DELETE SET NULL;


--
-- Name: coupon_redemptions coupon_redemptions_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.coupon_redemptions
    ADD CONSTRAINT coupon_redemptions_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: coupons coupons_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.coupons
    ADD CONSTRAINT coupons_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: currency_change_rows currency_change_rows_currency_change_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.currency_change_rows
    ADD CONSTRAINT currency_change_rows_currency_change_id_foreign FOREIGN KEY (currency_change_id) REFERENCES public.currency_changes(id) ON DELETE CASCADE;


--
-- Name: currency_change_rows currency_change_rows_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.currency_change_rows
    ADD CONSTRAINT currency_change_rows_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: currency_changes currency_changes_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.currency_changes
    ADD CONSTRAINT currency_changes_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: currency_changes currency_changes_from_currency_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.currency_changes
    ADD CONSTRAINT currency_changes_from_currency_fkey FOREIGN KEY (from_currency) REFERENCES public.currencies(code);


--
-- Name: currency_changes currency_changes_reverted_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.currency_changes
    ADD CONSTRAINT currency_changes_reverted_by_foreign FOREIGN KEY (reverted_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: currency_changes currency_changes_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.currency_changes
    ADD CONSTRAINT currency_changes_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: currency_changes currency_changes_to_currency_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.currency_changes
    ADD CONSTRAINT currency_changes_to_currency_fkey FOREIGN KEY (to_currency) REFERENCES public.currencies(code);


--
-- Name: customer_consent_events customer_consent_events_customer_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_consent_events
    ADD CONSTRAINT customer_consent_events_customer_id_foreign FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE CASCADE;


--
-- Name: customer_consent_events customer_consent_events_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_consent_events
    ADD CONSTRAINT customer_consent_events_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: customer_consent_events customer_consent_events_user_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_consent_events
    ADD CONSTRAINT customer_consent_events_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: customer_consents customer_consents_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_consents
    ADD CONSTRAINT customer_consents_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE CASCADE;


--
-- Name: customer_consents customer_consents_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_consents
    ADD CONSTRAINT customer_consents_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: customer_dependents customer_dependents_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_dependents
    ADD CONSTRAINT customer_dependents_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE CASCADE;


--
-- Name: customer_dependents customer_dependents_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_dependents
    ADD CONSTRAINT customer_dependents_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: customer_messages customer_messages_appointment_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_messages
    ADD CONSTRAINT customer_messages_appointment_id_fkey FOREIGN KEY (appointment_id) REFERENCES public.appointments(id) ON DELETE SET NULL;


--
-- Name: customer_messages customer_messages_automation_rule_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_messages
    ADD CONSTRAINT customer_messages_automation_rule_id_fkey FOREIGN KEY (automation_rule_id) REFERENCES public.automation_rules(id) ON DELETE SET NULL;


--
-- Name: customer_messages customer_messages_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_messages
    ADD CONSTRAINT customer_messages_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE SET NULL;


--
-- Name: customer_messages customer_messages_marketing_campaign_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_messages
    ADD CONSTRAINT customer_messages_marketing_campaign_id_fkey FOREIGN KEY (marketing_campaign_id) REFERENCES public.marketing_campaigns(id) ON DELETE SET NULL;


--
-- Name: customer_messages customer_messages_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_messages
    ADD CONSTRAINT customer_messages_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: customer_notes customer_notes_author_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_notes
    ADD CONSTRAINT customer_notes_author_id_foreign FOREIGN KEY (author_id) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: customer_notes customer_notes_customer_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_notes
    ADD CONSTRAINT customer_notes_customer_id_foreign FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE CASCADE;


--
-- Name: customer_notes customer_notes_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_notes
    ADD CONSTRAINT customer_notes_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: customer_package_events customer_package_events_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_package_events
    ADD CONSTRAINT customer_package_events_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: customer_package_events customer_package_events_customer_package_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_package_events
    ADD CONSTRAINT customer_package_events_customer_package_id_fkey FOREIGN KEY (customer_package_id) REFERENCES public.customer_packages(id) ON DELETE CASCADE;


--
-- Name: customer_package_events customer_package_events_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_package_events
    ADD CONSTRAINT customer_package_events_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: customer_package_items customer_package_items_customer_package_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_package_items
    ADD CONSTRAINT customer_package_items_customer_package_id_fkey FOREIGN KEY (customer_package_id) REFERENCES public.customer_packages(id) ON DELETE CASCADE;


--
-- Name: customer_package_items customer_package_items_service_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_package_items
    ADD CONSTRAINT customer_package_items_service_id_fkey FOREIGN KEY (service_id) REFERENCES public.services(id);


--
-- Name: customer_package_items customer_package_items_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_package_items
    ADD CONSTRAINT customer_package_items_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: customer_packages customer_packages_branch_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_packages
    ADD CONSTRAINT customer_packages_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES public.branches(id) ON DELETE SET NULL;


--
-- Name: customer_packages customer_packages_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_packages
    ADD CONSTRAINT customer_packages_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: customer_packages customer_packages_currency_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_packages
    ADD CONSTRAINT customer_packages_currency_fkey FOREIGN KEY (currency) REFERENCES public.currencies(code);


--
-- Name: customer_packages customer_packages_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_packages
    ADD CONSTRAINT customer_packages_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE CASCADE;


--
-- Name: customer_packages customer_packages_package_plan_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_packages
    ADD CONSTRAINT customer_packages_package_plan_id_fkey FOREIGN KEY (package_plan_id) REFERENCES public.package_plans(id) ON DELETE SET NULL;


--
-- Name: customer_packages customer_packages_professional_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_packages
    ADD CONSTRAINT customer_packages_professional_id_fkey FOREIGN KEY (professional_id) REFERENCES public.professionals(id) ON DELETE SET NULL;


--
-- Name: customer_packages customer_packages_quote_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_packages
    ADD CONSTRAINT customer_packages_quote_id_foreign FOREIGN KEY (quote_id) REFERENCES public.quotes(id) ON DELETE SET NULL;


--
-- Name: customer_packages customer_packages_sale_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_packages
    ADD CONSTRAINT customer_packages_sale_id_fkey FOREIGN KEY (sale_id) REFERENCES public.sales(id) ON DELETE SET NULL;


--
-- Name: customer_packages customer_packages_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_packages
    ADD CONSTRAINT customer_packages_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: customer_referrals customer_referrals_referred_customer_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_referrals
    ADD CONSTRAINT customer_referrals_referred_customer_id_foreign FOREIGN KEY (referred_customer_id) REFERENCES public.customers(id) ON DELETE CASCADE;


--
-- Name: customer_referrals customer_referrals_referrer_customer_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_referrals
    ADD CONSTRAINT customer_referrals_referrer_customer_id_foreign FOREIGN KEY (referrer_customer_id) REFERENCES public.customers(id) ON DELETE CASCADE;


--
-- Name: customer_referrals customer_referrals_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_referrals
    ADD CONSTRAINT customer_referrals_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: customer_stage_changes customer_stage_changes_changed_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_stage_changes
    ADD CONSTRAINT customer_stage_changes_changed_by_fkey FOREIGN KEY (changed_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: customer_stage_changes customer_stage_changes_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_stage_changes
    ADD CONSTRAINT customer_stage_changes_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE CASCADE;


--
-- Name: customer_stage_changes customer_stage_changes_from_stage_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_stage_changes
    ADD CONSTRAINT customer_stage_changes_from_stage_id_fkey FOREIGN KEY (from_stage_id) REFERENCES public.pipeline_stages(id) ON DELETE SET NULL;


--
-- Name: customer_stage_changes customer_stage_changes_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_stage_changes
    ADD CONSTRAINT customer_stage_changes_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: customer_stage_changes customer_stage_changes_to_stage_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_stage_changes
    ADD CONSTRAINT customer_stage_changes_to_stage_id_fkey FOREIGN KEY (to_stage_id) REFERENCES public.pipeline_stages(id) ON DELETE SET NULL;


--
-- Name: customer_tag_assignments customer_tag_assignments_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_tag_assignments
    ADD CONSTRAINT customer_tag_assignments_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE CASCADE;


--
-- Name: customer_tag_assignments customer_tag_assignments_customer_tag_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_tag_assignments
    ADD CONSTRAINT customer_tag_assignments_customer_tag_id_fkey FOREIGN KEY (customer_tag_id) REFERENCES public.customer_tags(id) ON DELETE CASCADE;


--
-- Name: customer_tag_assignments customer_tag_assignments_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_tag_assignments
    ADD CONSTRAINT customer_tag_assignments_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: customer_tags customer_tags_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customer_tags
    ADD CONSTRAINT customer_tags_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: customers customers_home_branch_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customers
    ADD CONSTRAINT customers_home_branch_id_foreign FOREIGN KEY (home_branch_id) REFERENCES public.branches(id) ON DELETE SET NULL;


--
-- Name: customers customers_manager_user_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customers
    ADD CONSTRAINT customers_manager_user_id_fkey FOREIGN KEY (manager_user_id) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: customers customers_pipeline_stage_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customers
    ADD CONSTRAINT customers_pipeline_stage_id_fkey FOREIGN KEY (pipeline_stage_id) REFERENCES public.pipeline_stages(id) ON DELETE SET NULL;


--
-- Name: customers customers_preferred_professional_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customers
    ADD CONSTRAINT customers_preferred_professional_id_foreign FOREIGN KEY (preferred_professional_id) REFERENCES public.professionals(id) ON DELETE SET NULL;


--
-- Name: customers customers_status_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customers
    ADD CONSTRAINT customers_status_id_fkey FOREIGN KEY (status_id) REFERENCES public.statuses(id);


--
-- Name: customers customers_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customers
    ADD CONSTRAINT customers_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: customers customers_type_document_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.customers
    ADD CONSTRAINT customers_type_document_id_fkey FOREIGN KEY (type_document_id) REFERENCES public.type_documents(id) ON DELETE SET NULL;


--
-- Name: data_erasures data_erasures_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.data_erasures
    ADD CONSTRAINT data_erasures_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: data_exports data_exports_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.data_exports
    ADD CONSTRAINT data_exports_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: data_import_keys data_import_keys_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.data_import_keys
    ADD CONSTRAINT data_import_keys_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: data_imports data_imports_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.data_imports
    ADD CONSTRAINT data_imports_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: email_suppressions email_suppressions_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.email_suppressions
    ADD CONSTRAINT email_suppressions_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: exchange_rates exchange_rates_created_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.exchange_rates
    ADD CONSTRAINT exchange_rates_created_by_foreign FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: exchange_rates exchange_rates_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.exchange_rates
    ADD CONSTRAINT exchange_rates_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: appointments fk_appointments_customer_dependent; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointments
    ADD CONSTRAINT fk_appointments_customer_dependent FOREIGN KEY (customer_dependent_id) REFERENCES public.customer_dependents(id) ON DELETE SET NULL;


--
-- Name: payment_links fk_payment_links_customer_dependent; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_links
    ADD CONSTRAINT fk_payment_links_customer_dependent FOREIGN KEY (customer_dependent_id) REFERENCES public.customer_dependents(id) ON DELETE SET NULL;


--
-- Name: gift_card_transactions gift_card_transactions_gift_card_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.gift_card_transactions
    ADD CONSTRAINT gift_card_transactions_gift_card_id_fkey FOREIGN KEY (gift_card_id) REFERENCES public.gift_cards(id) ON DELETE CASCADE;


--
-- Name: gift_card_transactions gift_card_transactions_sale_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.gift_card_transactions
    ADD CONSTRAINT gift_card_transactions_sale_id_fkey FOREIGN KEY (sale_id) REFERENCES public.sales(id) ON DELETE SET NULL;


--
-- Name: gift_card_transactions gift_card_transactions_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.gift_card_transactions
    ADD CONSTRAINT gift_card_transactions_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: gift_cards gift_cards_purchaser_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.gift_cards
    ADD CONSTRAINT gift_cards_purchaser_customer_id_fkey FOREIGN KEY (purchaser_customer_id) REFERENCES public.customers(id) ON DELETE SET NULL;


--
-- Name: gift_cards gift_cards_recipient_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.gift_cards
    ADD CONSTRAINT gift_cards_recipient_customer_id_fkey FOREIGN KEY (recipient_customer_id) REFERENCES public.customers(id) ON DELETE SET NULL;


--
-- Name: gift_cards gift_cards_sale_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.gift_cards
    ADD CONSTRAINT gift_cards_sale_id_fkey FOREIGN KEY (sale_id) REFERENCES public.sales(id) ON DELETE SET NULL;


--
-- Name: gift_cards gift_cards_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.gift_cards
    ADD CONSTRAINT gift_cards_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: holidays holidays_branch_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.holidays
    ADD CONSTRAINT holidays_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES public.branches(id) ON DELETE CASCADE;


--
-- Name: holidays holidays_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.holidays
    ADD CONSTRAINT holidays_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: holidays holidays_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.holidays
    ADD CONSTRAINT holidays_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: idempotency_keys idempotency_keys_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.idempotency_keys
    ADD CONSTRAINT idempotency_keys_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: integration_logs integration_logs_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.integration_logs
    ADD CONSTRAINT integration_logs_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: inventory_movements inventory_movements_actor_user_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.inventory_movements
    ADD CONSTRAINT inventory_movements_actor_user_id_fkey FOREIGN KEY (actor_user_id) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: inventory_movements inventory_movements_product_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.inventory_movements
    ADD CONSTRAINT inventory_movements_product_id_fkey FOREIGN KEY (product_id) REFERENCES public.products(id);


--
-- Name: inventory_movements inventory_movements_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.inventory_movements
    ADD CONSTRAINT inventory_movements_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: inventory_movements inventory_movements_warehouse_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.inventory_movements
    ADD CONSTRAINT inventory_movements_warehouse_id_fkey FOREIGN KEY (warehouse_id) REFERENCES public.warehouses(id);


--
-- Name: invoice_series invoice_series_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.invoice_series
    ADD CONSTRAINT invoice_series_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: invoices invoices_branch_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.invoices
    ADD CONSTRAINT invoices_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES public.branches(id);


--
-- Name: invoices invoices_currency_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.invoices
    ADD CONSTRAINT invoices_currency_fkey FOREIGN KEY (currency) REFERENCES public.currencies(code);


--
-- Name: invoices invoices_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.invoices
    ADD CONSTRAINT invoices_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE SET NULL;


--
-- Name: invoices invoices_issued_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.invoices
    ADD CONSTRAINT invoices_issued_by_fkey FOREIGN KEY (issued_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: invoices invoices_reference_invoice_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.invoices
    ADD CONSTRAINT invoices_reference_invoice_id_fkey FOREIGN KEY (reference_invoice_id) REFERENCES public.invoices(id) ON DELETE SET NULL;


--
-- Name: invoices invoices_sale_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.invoices
    ADD CONSTRAINT invoices_sale_id_fkey FOREIGN KEY (sale_id) REFERENCES public.sales(id);


--
-- Name: invoices invoices_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.invoices
    ADD CONSTRAINT invoices_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: link_page_visits link_page_visits_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.link_page_visits
    ADD CONSTRAINT link_page_visits_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: loyalty_transactions loyalty_transactions_actor_user_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.loyalty_transactions
    ADD CONSTRAINT loyalty_transactions_actor_user_id_fkey FOREIGN KEY (actor_user_id) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: loyalty_transactions loyalty_transactions_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.loyalty_transactions
    ADD CONSTRAINT loyalty_transactions_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE CASCADE;


--
-- Name: loyalty_transactions loyalty_transactions_sale_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.loyalty_transactions
    ADD CONSTRAINT loyalty_transactions_sale_id_fkey FOREIGN KEY (sale_id) REFERENCES public.sales(id) ON DELETE SET NULL;


--
-- Name: loyalty_transactions loyalty_transactions_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.loyalty_transactions
    ADD CONSTRAINT loyalty_transactions_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: marketing_campaign_recipients marketing_campaign_recipients_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketing_campaign_recipients
    ADD CONSTRAINT marketing_campaign_recipients_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE CASCADE;


--
-- Name: marketing_campaign_recipients marketing_campaign_recipients_marketing_campaign_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketing_campaign_recipients
    ADD CONSTRAINT marketing_campaign_recipients_marketing_campaign_id_fkey FOREIGN KEY (marketing_campaign_id) REFERENCES public.marketing_campaigns(id) ON DELETE CASCADE;


--
-- Name: marketing_campaign_recipients marketing_campaign_recipients_message_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketing_campaign_recipients
    ADD CONSTRAINT marketing_campaign_recipients_message_id_fkey FOREIGN KEY (message_id) REFERENCES public.messages(id) ON DELETE SET NULL;


--
-- Name: marketing_campaign_recipients marketing_campaign_recipients_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketing_campaign_recipients
    ADD CONSTRAINT marketing_campaign_recipients_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: marketing_campaigns marketing_campaigns_coupon_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketing_campaigns
    ADD CONSTRAINT marketing_campaigns_coupon_id_fkey FOREIGN KEY (coupon_id) REFERENCES public.coupons(id) ON DELETE SET NULL;


--
-- Name: marketing_campaigns marketing_campaigns_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketing_campaigns
    ADD CONSTRAINT marketing_campaigns_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: marketing_campaigns marketing_campaigns_marketing_template_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketing_campaigns
    ADD CONSTRAINT marketing_campaigns_marketing_template_id_fkey FOREIGN KEY (marketing_template_id) REFERENCES public.marketing_templates(id) ON DELETE SET NULL;


--
-- Name: marketing_campaigns marketing_campaigns_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketing_campaigns
    ADD CONSTRAINT marketing_campaigns_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: marketing_templates marketing_templates_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketing_templates
    ADD CONSTRAINT marketing_templates_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: marketplace_locations marketplace_locations_listing_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketplace_locations
    ADD CONSTRAINT marketplace_locations_listing_id_foreign FOREIGN KEY (listing_id) REFERENCES public.marketplace_listings(id) ON DELETE CASCADE;


--
-- Name: marketplace_photos marketplace_photos_listing_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketplace_photos
    ADD CONSTRAINT marketplace_photos_listing_id_foreign FOREIGN KEY (listing_id) REFERENCES public.marketplace_listings(id) ON DELETE CASCADE;


--
-- Name: marketplace_reviews marketplace_reviews_listing_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketplace_reviews
    ADD CONSTRAINT marketplace_reviews_listing_id_foreign FOREIGN KEY (listing_id) REFERENCES public.marketplace_listings(id) ON DELETE CASCADE;


--
-- Name: marketplace_services marketplace_services_listing_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.marketplace_services
    ADD CONSTRAINT marketplace_services_listing_id_foreign FOREIGN KEY (listing_id) REFERENCES public.marketplace_listings(id) ON DELETE CASCADE;


--
-- Name: membership_events membership_events_membership_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.membership_events
    ADD CONSTRAINT membership_events_membership_id_foreign FOREIGN KEY (membership_id) REFERENCES public.memberships(id) ON DELETE CASCADE;


--
-- Name: membership_events membership_events_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.membership_events
    ADD CONSTRAINT membership_events_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: membership_plan_items membership_plan_items_membership_plan_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.membership_plan_items
    ADD CONSTRAINT membership_plan_items_membership_plan_id_foreign FOREIGN KEY (membership_plan_id) REFERENCES public.membership_plans(id) ON DELETE CASCADE;


--
-- Name: membership_plan_items membership_plan_items_service_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.membership_plan_items
    ADD CONSTRAINT membership_plan_items_service_id_foreign FOREIGN KEY (service_id) REFERENCES public.services(id) ON DELETE CASCADE;


--
-- Name: membership_plan_items membership_plan_items_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.membership_plan_items
    ADD CONSTRAINT membership_plan_items_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: membership_plans membership_plans_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.membership_plans
    ADD CONSTRAINT membership_plans_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: membership_usages membership_usages_membership_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.membership_usages
    ADD CONSTRAINT membership_usages_membership_id_foreign FOREIGN KEY (membership_id) REFERENCES public.memberships(id) ON DELETE CASCADE;


--
-- Name: membership_usages membership_usages_sale_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.membership_usages
    ADD CONSTRAINT membership_usages_sale_id_foreign FOREIGN KEY (sale_id) REFERENCES public.sales(id) ON DELETE CASCADE;


--
-- Name: membership_usages membership_usages_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.membership_usages
    ADD CONSTRAINT membership_usages_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: memberships memberships_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.memberships
    ADD CONSTRAINT memberships_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE CASCADE;


--
-- Name: memberships memberships_membership_plan_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.memberships
    ADD CONSTRAINT memberships_membership_plan_id_fkey FOREIGN KEY (membership_plan_id) REFERENCES public.membership_plans(id);


--
-- Name: memberships memberships_sale_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.memberships
    ADD CONSTRAINT memberships_sale_id_fkey FOREIGN KEY (sale_id) REFERENCES public.sales(id) ON DELETE SET NULL;


--
-- Name: memberships memberships_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.memberships
    ADD CONSTRAINT memberships_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: message_settings message_settings_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.message_settings
    ADD CONSTRAINT message_settings_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: message_settings message_settings_updated_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.message_settings
    ADD CONSTRAINT message_settings_updated_by_fkey FOREIGN KEY (updated_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: messages messages_branch_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.messages
    ADD CONSTRAINT messages_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES public.branches(id) ON DELETE SET NULL;


--
-- Name: messages messages_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.messages
    ADD CONSTRAINT messages_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: messages messages_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.messages
    ADD CONSTRAINT messages_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE SET NULL;


--
-- Name: messages messages_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.messages
    ADD CONSTRAINT messages_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: package_plan_items package_plan_items_package_plan_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.package_plan_items
    ADD CONSTRAINT package_plan_items_package_plan_id_fkey FOREIGN KEY (package_plan_id) REFERENCES public.package_plans(id) ON DELETE CASCADE;


--
-- Name: package_plan_items package_plan_items_service_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.package_plan_items
    ADD CONSTRAINT package_plan_items_service_id_fkey FOREIGN KEY (service_id) REFERENCES public.services(id);


--
-- Name: package_plan_items package_plan_items_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.package_plan_items
    ADD CONSTRAINT package_plan_items_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: package_plans package_plans_currency_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.package_plans
    ADD CONSTRAINT package_plans_currency_fkey FOREIGN KEY (currency) REFERENCES public.currencies(code);


--
-- Name: package_plans package_plans_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.package_plans
    ADD CONSTRAINT package_plans_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: package_usages package_usages_appointment_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.package_usages
    ADD CONSTRAINT package_usages_appointment_id_fkey FOREIGN KEY (appointment_id) REFERENCES public.appointments(id) ON DELETE SET NULL;


--
-- Name: package_usages package_usages_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.package_usages
    ADD CONSTRAINT package_usages_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: package_usages package_usages_customer_package_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.package_usages
    ADD CONSTRAINT package_usages_customer_package_id_fkey FOREIGN KEY (customer_package_id) REFERENCES public.customer_packages(id) ON DELETE CASCADE;


--
-- Name: package_usages package_usages_professional_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.package_usages
    ADD CONSTRAINT package_usages_professional_id_fkey FOREIGN KEY (professional_id) REFERENCES public.professionals(id) ON DELETE SET NULL;


--
-- Name: package_usages package_usages_service_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.package_usages
    ADD CONSTRAINT package_usages_service_id_fkey FOREIGN KEY (service_id) REFERENCES public.services(id);


--
-- Name: package_usages package_usages_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.package_usages
    ADD CONSTRAINT package_usages_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: payment_events payment_events_payment_link_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_events
    ADD CONSTRAINT payment_events_payment_link_id_fkey FOREIGN KEY (payment_link_id) REFERENCES public.payment_links(id) ON DELETE SET NULL;


--
-- Name: payment_events payment_events_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_events
    ADD CONSTRAINT payment_events_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: payment_links payment_links_appointment_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_links
    ADD CONSTRAINT payment_links_appointment_id_fkey FOREIGN KEY (appointment_id) REFERENCES public.appointments(id) ON DELETE SET NULL;


--
-- Name: payment_links payment_links_branch_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_links
    ADD CONSTRAINT payment_links_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES public.branches(id) ON DELETE SET NULL;


--
-- Name: payment_links payment_links_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_links
    ADD CONSTRAINT payment_links_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: payment_links payment_links_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_links
    ADD CONSTRAINT payment_links_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE SET NULL;


--
-- Name: payment_links payment_links_payment_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_links
    ADD CONSTRAINT payment_links_payment_id_fkey FOREIGN KEY (payment_id) REFERENCES public.payments(id) ON DELETE SET NULL;


--
-- Name: payment_links payment_links_professional_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_links
    ADD CONSTRAINT payment_links_professional_id_fkey FOREIGN KEY (professional_id) REFERENCES public.professionals(id) ON DELETE SET NULL;


--
-- Name: payment_links payment_links_sale_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_links
    ADD CONSTRAINT payment_links_sale_id_fkey FOREIGN KEY (sale_id) REFERENCES public.sales(id) ON DELETE CASCADE;


--
-- Name: payment_links payment_links_service_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_links
    ADD CONSTRAINT payment_links_service_id_fkey FOREIGN KEY (service_id) REFERENCES public.services(id) ON DELETE SET NULL;


--
-- Name: payment_links payment_links_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_links
    ADD CONSTRAINT payment_links_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: payment_qr_codes payment_qr_codes_branch_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_qr_codes
    ADD CONSTRAINT payment_qr_codes_branch_id_foreign FOREIGN KEY (branch_id) REFERENCES public.branches(id) ON DELETE CASCADE;


--
-- Name: payment_qr_codes payment_qr_codes_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_qr_codes
    ADD CONSTRAINT payment_qr_codes_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: payment_qr_codes payment_qr_codes_updated_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_qr_codes
    ADD CONSTRAINT payment_qr_codes_updated_by_fkey FOREIGN KEY (updated_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: payment_vouchers payment_vouchers_payment_link_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_vouchers
    ADD CONSTRAINT payment_vouchers_payment_link_id_foreign FOREIGN KEY (payment_link_id) REFERENCES public.payment_links(id) ON DELETE CASCADE;


--
-- Name: payment_vouchers payment_vouchers_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_vouchers
    ADD CONSTRAINT payment_vouchers_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: payment_webhooks payment_webhooks_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payment_webhooks
    ADD CONSTRAINT payment_webhooks_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: payments payments_appointment_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payments
    ADD CONSTRAINT payments_appointment_id_fkey FOREIGN KEY (appointment_id) REFERENCES public.appointments(id) ON DELETE SET NULL;


--
-- Name: payments payments_branch_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payments
    ADD CONSTRAINT payments_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES public.branches(id);


--
-- Name: payments payments_cash_session_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payments
    ADD CONSTRAINT payments_cash_session_id_fkey FOREIGN KEY (cash_session_id) REFERENCES public.cash_sessions(id) ON DELETE SET NULL;


--
-- Name: payments payments_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payments
    ADD CONSTRAINT payments_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: payments payments_currency_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payments
    ADD CONSTRAINT payments_currency_fkey FOREIGN KEY (currency) REFERENCES public.currencies(code);


--
-- Name: payments payments_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payments
    ADD CONSTRAINT payments_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE SET NULL;


--
-- Name: payments payments_reconciled_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payments
    ADD CONSTRAINT payments_reconciled_by_foreign FOREIGN KEY (reconciled_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: payments payments_sale_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payments
    ADD CONSTRAINT payments_sale_id_fkey FOREIGN KEY (sale_id) REFERENCES public.sales(id);


--
-- Name: payments payments_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.payments
    ADD CONSTRAINT payments_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id);


--
-- Name: pipeline_stages pipeline_stages_pipeline_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.pipeline_stages
    ADD CONSTRAINT pipeline_stages_pipeline_id_fkey FOREIGN KEY (pipeline_id) REFERENCES public.pipelines(id) ON DELETE CASCADE;


--
-- Name: pipelines pipelines_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.pipelines
    ADD CONSTRAINT pipelines_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: plan_payments plan_payments_subscription_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.plan_payments
    ADD CONSTRAINT plan_payments_subscription_id_foreign FOREIGN KEY (subscription_id) REFERENCES public.subscriptions(id) ON DELETE CASCADE;


--
-- Name: plan_payments plan_payments_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.plan_payments
    ADD CONSTRAINT plan_payments_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: product_brands product_brands_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.product_brands
    ADD CONSTRAINT product_brands_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: product_categories product_categories_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.product_categories
    ADD CONSTRAINT product_categories_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: products products_brand_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.products
    ADD CONSTRAINT products_brand_id_fkey FOREIGN KEY (brand_id) REFERENCES public.product_brands(id) ON DELETE SET NULL;


--
-- Name: products products_category_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.products
    ADD CONSTRAINT products_category_id_fkey FOREIGN KEY (category_id) REFERENCES public.product_categories(id) ON DELETE SET NULL;


--
-- Name: products products_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.products
    ADD CONSTRAINT products_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: products products_unit_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.products
    ADD CONSTRAINT products_unit_id_fkey FOREIGN KEY (unit_id) REFERENCES public.units(id) ON DELETE SET NULL;


--
-- Name: professional_schedules professional_schedules_branch_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.professional_schedules
    ADD CONSTRAINT professional_schedules_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES public.branches(id);


--
-- Name: professional_schedules professional_schedules_professional_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.professional_schedules
    ADD CONSTRAINT professional_schedules_professional_id_fkey FOREIGN KEY (professional_id) REFERENCES public.professionals(id);


--
-- Name: professional_schedules professional_schedules_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.professional_schedules
    ADD CONSTRAINT professional_schedules_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id);


--
-- Name: professional_specialties professional_specialties_professional_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.professional_specialties
    ADD CONSTRAINT professional_specialties_professional_id_fkey FOREIGN KEY (professional_id) REFERENCES public.professionals(id) ON DELETE CASCADE;


--
-- Name: professional_specialties professional_specialties_specialty_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.professional_specialties
    ADD CONSTRAINT professional_specialties_specialty_id_fkey FOREIGN KEY (specialty_id) REFERENCES public.specialties(id) ON DELETE CASCADE;


--
-- Name: professional_specialties professional_specialties_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.professional_specialties
    ADD CONSTRAINT professional_specialties_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: professionals professionals_status_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.professionals
    ADD CONSTRAINT professionals_status_id_fkey FOREIGN KEY (status_id) REFERENCES public.statuses(id);


--
-- Name: professionals professionals_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.professionals
    ADD CONSTRAINT professionals_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: professionals professionals_type_document_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.professionals
    ADD CONSTRAINT professionals_type_document_id_fkey FOREIGN KEY (type_document_id) REFERENCES public.type_documents(id);


--
-- Name: professionals professionals_user_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.professionals
    ADD CONSTRAINT professionals_user_id_fkey FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: purchase_order_items purchase_order_items_product_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.purchase_order_items
    ADD CONSTRAINT purchase_order_items_product_id_fkey FOREIGN KEY (product_id) REFERENCES public.products(id);


--
-- Name: purchase_order_items purchase_order_items_purchase_order_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.purchase_order_items
    ADD CONSTRAINT purchase_order_items_purchase_order_id_fkey FOREIGN KEY (purchase_order_id) REFERENCES public.purchase_orders(id) ON DELETE CASCADE;


--
-- Name: purchase_order_items purchase_order_items_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.purchase_order_items
    ADD CONSTRAINT purchase_order_items_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: purchase_orders purchase_orders_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.purchase_orders
    ADD CONSTRAINT purchase_orders_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: purchase_orders purchase_orders_supplier_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.purchase_orders
    ADD CONSTRAINT purchase_orders_supplier_id_fkey FOREIGN KEY (supplier_id) REFERENCES public.suppliers(id);


--
-- Name: purchase_orders purchase_orders_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.purchase_orders
    ADD CONSTRAINT purchase_orders_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: purchase_orders purchase_orders_warehouse_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.purchase_orders
    ADD CONSTRAINT purchase_orders_warehouse_id_fkey FOREIGN KEY (warehouse_id) REFERENCES public.warehouses(id);


--
-- Name: quote_installments quote_installments_payment_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.quote_installments
    ADD CONSTRAINT quote_installments_payment_id_fkey FOREIGN KEY (payment_id) REFERENCES public.payments(id) ON DELETE SET NULL;


--
-- Name: quote_installments quote_installments_quote_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.quote_installments
    ADD CONSTRAINT quote_installments_quote_id_fkey FOREIGN KEY (quote_id) REFERENCES public.quotes(id) ON DELETE CASCADE;


--
-- Name: quote_installments quote_installments_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.quote_installments
    ADD CONSTRAINT quote_installments_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: quote_items quote_items_quote_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.quote_items
    ADD CONSTRAINT quote_items_quote_id_fkey FOREIGN KEY (quote_id) REFERENCES public.quotes(id) ON DELETE CASCADE;


--
-- Name: quote_items quote_items_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.quote_items
    ADD CONSTRAINT quote_items_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: quote_status_history quote_status_history_actor_user_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.quote_status_history
    ADD CONSTRAINT quote_status_history_actor_user_id_fkey FOREIGN KEY (actor_user_id) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: quote_status_history quote_status_history_quote_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.quote_status_history
    ADD CONSTRAINT quote_status_history_quote_id_fkey FOREIGN KEY (quote_id) REFERENCES public.quotes(id) ON DELETE CASCADE;


--
-- Name: quote_status_history quote_status_history_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.quote_status_history
    ADD CONSTRAINT quote_status_history_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: quotes quotes_branch_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.quotes
    ADD CONSTRAINT quotes_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES public.branches(id) ON DELETE SET NULL;


--
-- Name: quotes quotes_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.quotes
    ADD CONSTRAINT quotes_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: quotes quotes_customer_dependent_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.quotes
    ADD CONSTRAINT quotes_customer_dependent_id_fkey FOREIGN KEY (customer_dependent_id) REFERENCES public.customer_dependents(id) ON DELETE SET NULL;


--
-- Name: quotes quotes_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.quotes
    ADD CONSTRAINT quotes_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE CASCADE;


--
-- Name: quotes quotes_professional_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.quotes
    ADD CONSTRAINT quotes_professional_id_fkey FOREIGN KEY (professional_id) REFERENCES public.professionals(id) ON DELETE SET NULL;


--
-- Name: quotes quotes_sale_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.quotes
    ADD CONSTRAINT quotes_sale_id_fkey FOREIGN KEY (sale_id) REFERENCES public.sales(id) ON DELETE SET NULL;


--
-- Name: quotes quotes_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.quotes
    ADD CONSTRAINT quotes_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: recalls recalls_appointment_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recalls
    ADD CONSTRAINT recalls_appointment_id_fkey FOREIGN KEY (appointment_id) REFERENCES public.appointments(id) ON DELETE SET NULL;


--
-- Name: recalls recalls_care_record_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recalls
    ADD CONSTRAINT recalls_care_record_id_fkey FOREIGN KEY (care_record_id) REFERENCES public.care_records(id) ON DELETE SET NULL;


--
-- Name: recalls recalls_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recalls
    ADD CONSTRAINT recalls_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: recalls recalls_customer_dependent_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recalls
    ADD CONSTRAINT recalls_customer_dependent_id_fkey FOREIGN KEY (customer_dependent_id) REFERENCES public.customer_dependents(id) ON DELETE SET NULL;


--
-- Name: recalls recalls_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recalls
    ADD CONSTRAINT recalls_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE CASCADE;


--
-- Name: recalls recalls_professional_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recalls
    ADD CONSTRAINT recalls_professional_id_fkey FOREIGN KEY (professional_id) REFERENCES public.professionals(id) ON DELETE SET NULL;


--
-- Name: recalls recalls_service_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recalls
    ADD CONSTRAINT recalls_service_id_fkey FOREIGN KEY (service_id) REFERENCES public.services(id) ON DELETE SET NULL;


--
-- Name: recalls recalls_source_appointment_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recalls
    ADD CONSTRAINT recalls_source_appointment_id_fkey FOREIGN KEY (source_appointment_id) REFERENCES public.appointments(id) ON DELETE SET NULL;


--
-- Name: recalls recalls_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recalls
    ADD CONSTRAINT recalls_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: record_template_services record_template_services_record_template_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.record_template_services
    ADD CONSTRAINT record_template_services_record_template_id_fkey FOREIGN KEY (record_template_id) REFERENCES public.record_templates(id) ON DELETE CASCADE;


--
-- Name: record_template_services record_template_services_service_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.record_template_services
    ADD CONSTRAINT record_template_services_service_id_fkey FOREIGN KEY (service_id) REFERENCES public.services(id) ON DELETE CASCADE;


--
-- Name: record_template_services record_template_services_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.record_template_services
    ADD CONSTRAINT record_template_services_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: record_templates record_templates_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.record_templates
    ADD CONSTRAINT record_templates_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: refund_requests refund_requests_sale_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.refund_requests
    ADD CONSTRAINT refund_requests_sale_id_foreign FOREIGN KEY (sale_id) REFERENCES public.sales(id) ON DELETE CASCADE;


--
-- Name: refund_requests refund_requests_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.refund_requests
    ADD CONSTRAINT refund_requests_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: role_permissions role_permissions_permission_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.role_permissions
    ADD CONSTRAINT role_permissions_permission_id_fkey FOREIGN KEY (permission_id) REFERENCES public.permissions(id) ON DELETE CASCADE;


--
-- Name: role_permissions role_permissions_role_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.role_permissions
    ADD CONSTRAINT role_permissions_role_id_fkey FOREIGN KEY (role_id) REFERENCES public.roles(id) ON DELETE CASCADE;


--
-- Name: roles roles_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.roles
    ADD CONSTRAINT roles_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: room_blocks room_blocks_created_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.room_blocks
    ADD CONSTRAINT room_blocks_created_by_foreign FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: room_blocks room_blocks_room_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.room_blocks
    ADD CONSTRAINT room_blocks_room_id_foreign FOREIGN KEY (room_id) REFERENCES public.rooms(id) ON DELETE CASCADE;


--
-- Name: room_blocks room_blocks_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.room_blocks
    ADD CONSTRAINT room_blocks_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: rooms rooms_branch_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.rooms
    ADD CONSTRAINT rooms_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES public.branches(id) ON DELETE CASCADE;


--
-- Name: rooms rooms_parent_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.rooms
    ADD CONSTRAINT rooms_parent_id_fkey FOREIGN KEY (parent_id) REFERENCES public.rooms(id) ON DELETE SET NULL;


--
-- Name: rooms rooms_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.rooms
    ADD CONSTRAINT rooms_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: saas_announcement_dismissals saas_announcement_dismissals_announcement_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_announcement_dismissals
    ADD CONSTRAINT saas_announcement_dismissals_announcement_id_foreign FOREIGN KEY (announcement_id) REFERENCES public.saas_announcements(id) ON DELETE CASCADE;


--
-- Name: saas_announcement_dismissals saas_announcement_dismissals_user_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_announcement_dismissals
    ADD CONSTRAINT saas_announcement_dismissals_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: saas_cancellations saas_cancellations_subscription_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_cancellations
    ADD CONSTRAINT saas_cancellations_subscription_id_foreign FOREIGN KEY (subscription_id) REFERENCES public.subscriptions(id) ON DELETE CASCADE;


--
-- Name: saas_cancellations saas_cancellations_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_cancellations
    ADD CONSTRAINT saas_cancellations_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: saas_coupon_redemptions saas_coupon_redemptions_coupon_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_coupon_redemptions
    ADD CONSTRAINT saas_coupon_redemptions_coupon_id_foreign FOREIGN KEY (coupon_id) REFERENCES public.saas_coupons(id) ON DELETE RESTRICT;


--
-- Name: saas_coupon_redemptions saas_coupon_redemptions_subscription_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_coupon_redemptions
    ADD CONSTRAINT saas_coupon_redemptions_subscription_id_foreign FOREIGN KEY (subscription_id) REFERENCES public.subscriptions(id) ON DELETE CASCADE;


--
-- Name: saas_coupon_redemptions saas_coupon_redemptions_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_coupon_redemptions
    ADD CONSTRAINT saas_coupon_redemptions_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: saas_dunning_attempts saas_dunning_attempts_subscription_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_dunning_attempts
    ADD CONSTRAINT saas_dunning_attempts_subscription_id_foreign FOREIGN KEY (subscription_id) REFERENCES public.subscriptions(id) ON DELETE CASCADE;


--
-- Name: saas_dunning_attempts saas_dunning_attempts_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_dunning_attempts
    ADD CONSTRAINT saas_dunning_attempts_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: saas_events saas_events_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_events
    ADD CONSTRAINT saas_events_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: saas_payment_methods saas_payment_methods_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_payment_methods
    ADD CONSTRAINT saas_payment_methods_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: saas_referrals saas_referrals_referred_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_referrals
    ADD CONSTRAINT saas_referrals_referred_tenant_id_foreign FOREIGN KEY (referred_tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: saas_referrals saas_referrals_referrer_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_referrals
    ADD CONSTRAINT saas_referrals_referrer_tenant_id_foreign FOREIGN KEY (referrer_tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: saas_support_messages saas_support_messages_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_support_messages
    ADD CONSTRAINT saas_support_messages_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: saas_support_messages saas_support_messages_ticket_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_support_messages
    ADD CONSTRAINT saas_support_messages_ticket_id_foreign FOREIGN KEY (ticket_id) REFERENCES public.saas_support_tickets(id) ON DELETE CASCADE;


--
-- Name: saas_support_sessions saas_support_sessions_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_support_sessions
    ADD CONSTRAINT saas_support_sessions_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: saas_support_tickets saas_support_tickets_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.saas_support_tickets
    ADD CONSTRAINT saas_support_tickets_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: sale_items sale_items_appointment_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sale_items
    ADD CONSTRAINT sale_items_appointment_id_fkey FOREIGN KEY (appointment_id) REFERENCES public.appointments(id) ON DELETE SET NULL;


--
-- Name: sale_items sale_items_professional_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sale_items
    ADD CONSTRAINT sale_items_professional_id_fkey FOREIGN KEY (professional_id) REFERENCES public.professionals(id) ON DELETE SET NULL;


--
-- Name: sale_items sale_items_sale_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sale_items
    ADD CONSTRAINT sale_items_sale_id_fkey FOREIGN KEY (sale_id) REFERENCES public.sales(id) ON DELETE CASCADE;


--
-- Name: sale_items sale_items_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sale_items
    ADD CONSTRAINT sale_items_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id);


--
-- Name: sale_refunds sale_refunds_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sale_refunds
    ADD CONSTRAINT sale_refunds_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: sale_refunds sale_refunds_invoice_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sale_refunds
    ADD CONSTRAINT sale_refunds_invoice_id_fkey FOREIGN KEY (invoice_id) REFERENCES public.invoices(id) ON DELETE SET NULL;


--
-- Name: sale_refunds sale_refunds_payment_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sale_refunds
    ADD CONSTRAINT sale_refunds_payment_id_fkey FOREIGN KEY (payment_id) REFERENCES public.payments(id) ON DELETE SET NULL;


--
-- Name: sale_refunds sale_refunds_sale_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sale_refunds
    ADD CONSTRAINT sale_refunds_sale_id_fkey FOREIGN KEY (sale_id) REFERENCES public.sales(id);


--
-- Name: sale_refunds sale_refunds_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sale_refunds
    ADD CONSTRAINT sale_refunds_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: sales sales_appointment_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sales
    ADD CONSTRAINT sales_appointment_id_fkey FOREIGN KEY (appointment_id) REFERENCES public.appointments(id);


--
-- Name: sales sales_branch_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sales
    ADD CONSTRAINT sales_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES public.branches(id);


--
-- Name: sales sales_converted_from_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sales
    ADD CONSTRAINT sales_converted_from_fkey FOREIGN KEY (converted_from) REFERENCES public.currencies(code);


--
-- Name: sales sales_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sales
    ADD CONSTRAINT sales_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: sales sales_currency_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sales
    ADD CONSTRAINT sales_currency_fkey FOREIGN KEY (currency) REFERENCES public.currencies(code);


--
-- Name: sales sales_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sales
    ADD CONSTRAINT sales_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id);


--
-- Name: sales sales_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sales
    ADD CONSTRAINT sales_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id);


--
-- Name: sales sales_tip_professional_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sales
    ADD CONSTRAINT sales_tip_professional_id_foreign FOREIGN KEY (tip_professional_id) REFERENCES public.professionals(id) ON DELETE SET NULL;


--
-- Name: sample_records sample_records_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sample_records
    ADD CONSTRAINT sample_records_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: service_branch_prices service_branch_prices_branch_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_branch_prices
    ADD CONSTRAINT service_branch_prices_branch_id_foreign FOREIGN KEY (branch_id) REFERENCES public.branches(id) ON DELETE CASCADE;


--
-- Name: service_branch_prices service_branch_prices_service_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_branch_prices
    ADD CONSTRAINT service_branch_prices_service_id_foreign FOREIGN KEY (service_id) REFERENCES public.services(id) ON DELETE CASCADE;


--
-- Name: service_branch_prices service_branch_prices_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_branch_prices
    ADD CONSTRAINT service_branch_prices_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: service_branches service_branches_branch_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_branches
    ADD CONSTRAINT service_branches_branch_id_foreign FOREIGN KEY (branch_id) REFERENCES public.branches(id) ON DELETE CASCADE;


--
-- Name: service_branches service_branches_service_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_branches
    ADD CONSTRAINT service_branches_service_id_foreign FOREIGN KEY (service_id) REFERENCES public.services(id) ON DELETE CASCADE;


--
-- Name: service_categories service_categories_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_categories
    ADD CONSTRAINT service_categories_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id);


--
-- Name: service_professionals service_professionals_professional_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_professionals
    ADD CONSTRAINT service_professionals_professional_id_fkey FOREIGN KEY (professional_id) REFERENCES public.professionals(id);


--
-- Name: service_professionals service_professionals_service_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_professionals
    ADD CONSTRAINT service_professionals_service_id_fkey FOREIGN KEY (service_id) REFERENCES public.services(id);


--
-- Name: service_professionals service_professionals_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_professionals
    ADD CONSTRAINT service_professionals_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id);


--
-- Name: service_rooms service_rooms_room_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_rooms
    ADD CONSTRAINT service_rooms_room_id_foreign FOREIGN KEY (room_id) REFERENCES public.rooms(id) ON DELETE CASCADE;


--
-- Name: service_rooms service_rooms_service_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_rooms
    ADD CONSTRAINT service_rooms_service_id_foreign FOREIGN KEY (service_id) REFERENCES public.services(id) ON DELETE CASCADE;


--
-- Name: service_rooms service_rooms_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_rooms
    ADD CONSTRAINT service_rooms_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: service_supplies service_supplies_product_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_supplies
    ADD CONSTRAINT service_supplies_product_id_fkey FOREIGN KEY (product_id) REFERENCES public.products(id) ON DELETE CASCADE;


--
-- Name: service_supplies service_supplies_service_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_supplies
    ADD CONSTRAINT service_supplies_service_id_fkey FOREIGN KEY (service_id) REFERENCES public.services(id) ON DELETE CASCADE;


--
-- Name: service_supplies service_supplies_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_supplies
    ADD CONSTRAINT service_supplies_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: services services_category_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.services
    ADD CONSTRAINT services_category_id_fkey FOREIGN KEY (category_id) REFERENCES public.service_categories(id);


--
-- Name: services services_recall_service_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.services
    ADD CONSTRAINT services_recall_service_id_fkey FOREIGN KEY (recall_service_id) REFERENCES public.services(id) ON DELETE SET NULL;


--
-- Name: services services_status_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.services
    ADD CONSTRAINT services_status_id_fkey FOREIGN KEY (status_id) REFERENCES public.statuses(id);


--
-- Name: services services_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.services
    ADD CONSTRAINT services_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id);


--
-- Name: slot_holds slot_holds_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.slot_holds
    ADD CONSTRAINT slot_holds_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: specialties specialties_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.specialties
    ADD CONSTRAINT specialties_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: statuses statuses_module_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.statuses
    ADD CONSTRAINT statuses_module_id_fkey FOREIGN KEY (module_id) REFERENCES public.status_modules(id) ON DELETE CASCADE;


--
-- Name: statuses statuses_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.statuses
    ADD CONSTRAINT statuses_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: stock_balances stock_balances_product_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.stock_balances
    ADD CONSTRAINT stock_balances_product_id_fkey FOREIGN KEY (product_id) REFERENCES public.products(id) ON DELETE CASCADE;


--
-- Name: stock_balances stock_balances_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.stock_balances
    ADD CONSTRAINT stock_balances_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: stock_balances stock_balances_warehouse_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.stock_balances
    ADD CONSTRAINT stock_balances_warehouse_id_fkey FOREIGN KEY (warehouse_id) REFERENCES public.warehouses(id) ON DELETE CASCADE;


--
-- Name: stock_transfer_items stock_transfer_items_product_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.stock_transfer_items
    ADD CONSTRAINT stock_transfer_items_product_id_fkey FOREIGN KEY (product_id) REFERENCES public.products(id);


--
-- Name: stock_transfer_items stock_transfer_items_stock_transfer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.stock_transfer_items
    ADD CONSTRAINT stock_transfer_items_stock_transfer_id_fkey FOREIGN KEY (stock_transfer_id) REFERENCES public.stock_transfers(id) ON DELETE CASCADE;


--
-- Name: stock_transfer_items stock_transfer_items_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.stock_transfer_items
    ADD CONSTRAINT stock_transfer_items_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: stock_transfers stock_transfers_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.stock_transfers
    ADD CONSTRAINT stock_transfers_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: stock_transfers stock_transfers_from_warehouse_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.stock_transfers
    ADD CONSTRAINT stock_transfers_from_warehouse_id_fkey FOREIGN KEY (from_warehouse_id) REFERENCES public.warehouses(id);


--
-- Name: stock_transfers stock_transfers_received_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.stock_transfers
    ADD CONSTRAINT stock_transfers_received_by_fkey FOREIGN KEY (received_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: stock_transfers stock_transfers_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.stock_transfers
    ADD CONSTRAINT stock_transfers_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: stock_transfers stock_transfers_to_warehouse_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.stock_transfers
    ADD CONSTRAINT stock_transfers_to_warehouse_id_fkey FOREIGN KEY (to_warehouse_id) REFERENCES public.warehouses(id);


--
-- Name: subscription_invoices subscription_invoices_status_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.subscription_invoices
    ADD CONSTRAINT subscription_invoices_status_id_fkey FOREIGN KEY (status_id) REFERENCES public.statuses(id);


--
-- Name: subscription_invoices subscription_invoices_subscription_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.subscription_invoices
    ADD CONSTRAINT subscription_invoices_subscription_id_fkey FOREIGN KEY (subscription_id) REFERENCES public.subscriptions(id) ON DELETE CASCADE;


--
-- Name: subscription_invoices subscription_invoices_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.subscription_invoices
    ADD CONSTRAINT subscription_invoices_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: subscriptions subscriptions_plan_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.subscriptions
    ADD CONSTRAINT subscriptions_plan_id_fkey FOREIGN KEY (plan_id) REFERENCES public.saas_plans(id);


--
-- Name: subscriptions subscriptions_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.subscriptions
    ADD CONSTRAINT subscriptions_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: suppliers suppliers_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.suppliers
    ADD CONSTRAINT suppliers_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: suppliers suppliers_type_document_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.suppliers
    ADD CONSTRAINT suppliers_type_document_id_fkey FOREIGN KEY (type_document_id) REFERENCES public.type_documents(id) ON DELETE SET NULL;


--
-- Name: surveys surveys_appointment_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.surveys
    ADD CONSTRAINT surveys_appointment_id_fkey FOREIGN KEY (appointment_id) REFERENCES public.appointments(id) ON DELETE CASCADE;


--
-- Name: surveys surveys_branch_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.surveys
    ADD CONSTRAINT surveys_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES public.branches(id) ON DELETE SET NULL;


--
-- Name: surveys surveys_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.surveys
    ADD CONSTRAINT surveys_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE CASCADE;


--
-- Name: surveys surveys_follow_up_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.surveys
    ADD CONSTRAINT surveys_follow_up_by_fkey FOREIGN KEY (follow_up_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: surveys surveys_hidden_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.surveys
    ADD CONSTRAINT surveys_hidden_by_fkey FOREIGN KEY (hidden_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: surveys surveys_professional_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.surveys
    ADD CONSTRAINT surveys_professional_id_fkey FOREIGN KEY (professional_id) REFERENCES public.professionals(id) ON DELETE SET NULL;


--
-- Name: surveys surveys_published_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.surveys
    ADD CONSTRAINT surveys_published_by_fkey FOREIGN KEY (published_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: surveys surveys_replied_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.surveys
    ADD CONSTRAINT surveys_replied_by_fkey FOREIGN KEY (replied_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: surveys surveys_service_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.surveys
    ADD CONSTRAINT surveys_service_id_fkey FOREIGN KEY (service_id) REFERENCES public.services(id) ON DELETE SET NULL;


--
-- Name: surveys surveys_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.surveys
    ADD CONSTRAINT surveys_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: tenant_addons tenant_addons_addon_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tenant_addons
    ADD CONSTRAINT tenant_addons_addon_id_foreign FOREIGN KEY (addon_id) REFERENCES public.saas_addons(id) ON DELETE RESTRICT;


--
-- Name: tenant_addons tenant_addons_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tenant_addons
    ADD CONSTRAINT tenant_addons_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: tenant_contacts tenant_contacts_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tenant_contacts
    ADD CONSTRAINT tenant_contacts_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: tenant_contacts tenant_contacts_user_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tenant_contacts
    ADD CONSTRAINT tenant_contacts_user_id_fkey FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: tenant_integrations tenant_integrations_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tenant_integrations
    ADD CONSTRAINT tenant_integrations_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: tenant_sequences tenant_sequences_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tenant_sequences
    ADD CONSTRAINT tenant_sequences_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: tenant_settings tenant_settings_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tenant_settings
    ADD CONSTRAINT tenant_settings_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: tenants tenants_business_type_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tenants
    ADD CONSTRAINT tenants_business_type_id_fkey FOREIGN KEY (business_type_id) REFERENCES public.business_types(id) ON DELETE SET NULL;


--
-- Name: units units_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.units
    ADD CONSTRAINT units_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: user_notifications user_notifications_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_notifications
    ADD CONSTRAINT user_notifications_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: user_notifications user_notifications_user_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_notifications
    ADD CONSTRAINT user_notifications_user_id_fkey FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: user_permissions user_permissions_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_permissions
    ADD CONSTRAINT user_permissions_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: user_permissions user_permissions_permission_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_permissions
    ADD CONSTRAINT user_permissions_permission_id_fkey FOREIGN KEY (permission_id) REFERENCES public.permissions(id) ON DELETE CASCADE;


--
-- Name: user_permissions user_permissions_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_permissions
    ADD CONSTRAINT user_permissions_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: user_permissions user_permissions_user_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_permissions
    ADD CONSTRAINT user_permissions_user_id_fkey FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: user_roles user_roles_role_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_roles
    ADD CONSTRAINT user_roles_role_id_fkey FOREIGN KEY (role_id) REFERENCES public.roles(id) ON DELETE CASCADE;


--
-- Name: user_roles user_roles_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_roles
    ADD CONSTRAINT user_roles_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: user_roles user_roles_user_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_roles
    ADD CONSTRAINT user_roles_user_id_fkey FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: users users_branch_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.users
    ADD CONSTRAINT users_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES public.branches(id) ON DELETE SET NULL;


--
-- Name: users users_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.users
    ADD CONSTRAINT users_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: waitlist_entries waitlist_entries_appointment_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.waitlist_entries
    ADD CONSTRAINT waitlist_entries_appointment_id_fkey FOREIGN KEY (appointment_id) REFERENCES public.appointments(id) ON DELETE SET NULL;


--
-- Name: waitlist_entries waitlist_entries_branch_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.waitlist_entries
    ADD CONSTRAINT waitlist_entries_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES public.branches(id) ON DELETE CASCADE;


--
-- Name: waitlist_entries waitlist_entries_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.waitlist_entries
    ADD CONSTRAINT waitlist_entries_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: waitlist_entries waitlist_entries_customer_dependent_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.waitlist_entries
    ADD CONSTRAINT waitlist_entries_customer_dependent_id_fkey FOREIGN KEY (customer_dependent_id) REFERENCES public.customer_dependents(id) ON DELETE SET NULL;


--
-- Name: waitlist_entries waitlist_entries_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.waitlist_entries
    ADD CONSTRAINT waitlist_entries_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE CASCADE;


--
-- Name: waitlist_entries waitlist_entries_professional_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.waitlist_entries
    ADD CONSTRAINT waitlist_entries_professional_id_fkey FOREIGN KEY (professional_id) REFERENCES public.professionals(id) ON DELETE SET NULL;


--
-- Name: waitlist_entries waitlist_entries_service_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.waitlist_entries
    ADD CONSTRAINT waitlist_entries_service_id_fkey FOREIGN KEY (service_id) REFERENCES public.services(id) ON DELETE CASCADE;


--
-- Name: waitlist_entries waitlist_entries_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.waitlist_entries
    ADD CONSTRAINT waitlist_entries_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: waitlist_offers waitlist_offers_appointment_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.waitlist_offers
    ADD CONSTRAINT waitlist_offers_appointment_id_fkey FOREIGN KEY (appointment_id) REFERENCES public.appointments(id) ON DELETE CASCADE;


--
-- Name: waitlist_offers waitlist_offers_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.waitlist_offers
    ADD CONSTRAINT waitlist_offers_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: waitlist_offers waitlist_offers_waitlist_entry_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.waitlist_offers
    ADD CONSTRAINT waitlist_offers_waitlist_entry_id_fkey FOREIGN KEY (waitlist_entry_id) REFERENCES public.waitlist_entries(id) ON DELETE CASCADE;


--
-- Name: walkin_entries walkin_entries_appointment_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.walkin_entries
    ADD CONSTRAINT walkin_entries_appointment_id_fkey FOREIGN KEY (appointment_id) REFERENCES public.appointments(id) ON DELETE SET NULL;


--
-- Name: walkin_entries walkin_entries_branch_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.walkin_entries
    ADD CONSTRAINT walkin_entries_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES public.branches(id) ON DELETE CASCADE;


--
-- Name: walkin_entries walkin_entries_created_by_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.walkin_entries
    ADD CONSTRAINT walkin_entries_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: walkin_entries walkin_entries_customer_dependent_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.walkin_entries
    ADD CONSTRAINT walkin_entries_customer_dependent_id_fkey FOREIGN KEY (customer_dependent_id) REFERENCES public.customer_dependents(id) ON DELETE SET NULL;


--
-- Name: walkin_entries walkin_entries_customer_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.walkin_entries
    ADD CONSTRAINT walkin_entries_customer_id_fkey FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE CASCADE;


--
-- Name: walkin_entries walkin_entries_professional_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.walkin_entries
    ADD CONSTRAINT walkin_entries_professional_id_fkey FOREIGN KEY (professional_id) REFERENCES public.professionals(id) ON DELETE SET NULL;


--
-- Name: walkin_entries walkin_entries_service_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.walkin_entries
    ADD CONSTRAINT walkin_entries_service_id_fkey FOREIGN KEY (service_id) REFERENCES public.services(id) ON DELETE CASCADE;


--
-- Name: walkin_entries walkin_entries_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.walkin_entries
    ADD CONSTRAINT walkin_entries_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: warehouses warehouses_branch_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.warehouses
    ADD CONSTRAINT warehouses_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES public.branches(id) ON DELETE SET NULL;


--
-- Name: warehouses warehouses_tenant_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.warehouses
    ADD CONSTRAINT warehouses_tenant_id_fkey FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: web_lead_events web_lead_events_lead_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.web_lead_events
    ADD CONSTRAINT web_lead_events_lead_id_foreign FOREIGN KEY (lead_id) REFERENCES public.web_leads(id) ON DELETE CASCADE;


--
-- Name: web_leads web_leads_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.web_leads
    ADD CONSTRAINT web_leads_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE SET NULL;


--
-- Name: webhook_deliveries webhook_deliveries_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.webhook_deliveries
    ADD CONSTRAINT webhook_deliveries_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: webhook_deliveries webhook_deliveries_webhook_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.webhook_deliveries
    ADD CONSTRAINT webhook_deliveries_webhook_id_foreign FOREIGN KEY (webhook_id) REFERENCES public.webhook_endpoints(id) ON DELETE CASCADE;


--
-- Name: webhook_endpoints webhook_endpoints_created_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.webhook_endpoints
    ADD CONSTRAINT webhook_endpoints_created_by_foreign FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: webhook_endpoints webhook_endpoints_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.webhook_endpoints
    ADD CONSTRAINT webhook_endpoints_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: whatsapp_conversations whatsapp_conversations_customer_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.whatsapp_conversations
    ADD CONSTRAINT whatsapp_conversations_customer_id_foreign FOREIGN KEY (customer_id) REFERENCES public.customers(id) ON DELETE SET NULL;


--
-- Name: whatsapp_conversations whatsapp_conversations_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.whatsapp_conversations
    ADD CONSTRAINT whatsapp_conversations_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: whatsapp_messages whatsapp_messages_conversation_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.whatsapp_messages
    ADD CONSTRAINT whatsapp_messages_conversation_id_foreign FOREIGN KEY (conversation_id) REFERENCES public.whatsapp_conversations(id) ON DELETE CASCADE;


--
-- Name: whatsapp_messages whatsapp_messages_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.whatsapp_messages
    ADD CONSTRAINT whatsapp_messages_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: whatsapp_templates whatsapp_templates_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.whatsapp_templates
    ADD CONSTRAINT whatsapp_templates_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: api_keys; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.api_keys ENABLE ROW LEVEL SECURITY;

--
-- Name: appointment_series; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.appointment_series ENABLE ROW LEVEL SECURITY;

--
-- Name: appointment_status_history; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.appointment_status_history ENABLE ROW LEVEL SECURITY;

--
-- Name: appointments; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.appointments ENABLE ROW LEVEL SECURITY;

--
-- Name: assistant_logs; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.assistant_logs ENABLE ROW LEVEL SECURITY;

--
-- Name: audit_events; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.audit_events ENABLE ROW LEVEL SECURITY;

--
-- Name: automation_logs; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.automation_logs ENABLE ROW LEVEL SECURITY;

--
-- Name: automation_rules; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.automation_rules ENABLE ROW LEVEL SECURITY;

--
-- Name: availability_blocks; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.availability_blocks ENABLE ROW LEVEL SECURITY;

--
-- Name: backups; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.backups ENABLE ROW LEVEL SECURITY;

--
-- Name: blog_posts; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.blog_posts ENABLE ROW LEVEL SECURITY;

--
-- Name: branch_hours; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.branch_hours ENABLE ROW LEVEL SECURITY;

--
-- Name: branches; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.branches ENABLE ROW LEVEL SECURITY;

--
-- Name: calendar_feeds; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.calendar_feeds ENABLE ROW LEVEL SECURITY;

--
-- Name: care_record_addenda; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.care_record_addenda ENABLE ROW LEVEL SECURITY;

--
-- Name: care_record_files; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.care_record_files ENABLE ROW LEVEL SECURITY;

--
-- Name: care_record_reads; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.care_record_reads ENABLE ROW LEVEL SECURITY;

--
-- Name: care_records; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.care_records ENABLE ROW LEVEL SECURITY;

--
-- Name: cash_movements; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.cash_movements ENABLE ROW LEVEL SECURITY;

--
-- Name: cash_registers; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.cash_registers ENABLE ROW LEVEL SECURITY;

--
-- Name: cash_sessions; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.cash_sessions ENABLE ROW LEVEL SECURITY;

--
-- Name: class_enrollments; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.class_enrollments ENABLE ROW LEVEL SECURITY;

--
-- Name: class_sessions; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.class_sessions ENABLE ROW LEVEL SECURITY;

--
-- Name: commission_entries; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.commission_entries ENABLE ROW LEVEL SECURITY;

--
-- Name: commission_rules; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.commission_rules ENABLE ROW LEVEL SECURITY;

--
-- Name: companies; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.companies ENABLE ROW LEVEL SECURITY;

--
-- Name: complaints; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.complaints ENABLE ROW LEVEL SECURITY;

--
-- Name: coupon_redemptions; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.coupon_redemptions ENABLE ROW LEVEL SECURITY;

--
-- Name: coupons; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.coupons ENABLE ROW LEVEL SECURITY;

--
-- Name: currency_change_rows; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.currency_change_rows ENABLE ROW LEVEL SECURITY;

--
-- Name: currency_changes; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.currency_changes ENABLE ROW LEVEL SECURITY;

--
-- Name: customer_consent_events; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.customer_consent_events ENABLE ROW LEVEL SECURITY;

--
-- Name: customer_consents; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.customer_consents ENABLE ROW LEVEL SECURITY;

--
-- Name: customer_dependents; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.customer_dependents ENABLE ROW LEVEL SECURITY;

--
-- Name: customer_messages; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.customer_messages ENABLE ROW LEVEL SECURITY;

--
-- Name: customer_notes; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.customer_notes ENABLE ROW LEVEL SECURITY;

--
-- Name: customer_package_events; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.customer_package_events ENABLE ROW LEVEL SECURITY;

--
-- Name: customer_package_items; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.customer_package_items ENABLE ROW LEVEL SECURITY;

--
-- Name: customer_packages; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.customer_packages ENABLE ROW LEVEL SECURITY;

--
-- Name: customer_referrals; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.customer_referrals ENABLE ROW LEVEL SECURITY;

--
-- Name: customer_stage_changes; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.customer_stage_changes ENABLE ROW LEVEL SECURITY;

--
-- Name: customer_tag_assignments; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.customer_tag_assignments ENABLE ROW LEVEL SECURITY;

--
-- Name: customer_tags; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.customer_tags ENABLE ROW LEVEL SECURITY;

--
-- Name: customers; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.customers ENABLE ROW LEVEL SECURITY;

--
-- Name: data_erasures; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.data_erasures ENABLE ROW LEVEL SECURITY;

--
-- Name: data_exports; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.data_exports ENABLE ROW LEVEL SECURITY;

--
-- Name: data_import_keys; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.data_import_keys ENABLE ROW LEVEL SECURITY;

--
-- Name: data_imports; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.data_imports ENABLE ROW LEVEL SECURITY;

--
-- Name: email_suppressions; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.email_suppressions ENABLE ROW LEVEL SECURITY;

--
-- Name: error_logs; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.error_logs ENABLE ROW LEVEL SECURITY;

--
-- Name: exchange_rates; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.exchange_rates ENABLE ROW LEVEL SECURITY;

--
-- Name: gift_card_transactions; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.gift_card_transactions ENABLE ROW LEVEL SECURITY;

--
-- Name: gift_cards; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.gift_cards ENABLE ROW LEVEL SECURITY;

--
-- Name: holidays; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.holidays ENABLE ROW LEVEL SECURITY;

--
-- Name: idempotency_keys; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.idempotency_keys ENABLE ROW LEVEL SECURITY;

--
-- Name: integration_logs; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.integration_logs ENABLE ROW LEVEL SECURITY;

--
-- Name: inventory_movements; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.inventory_movements ENABLE ROW LEVEL SECURITY;

--
-- Name: invoice_series; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.invoice_series ENABLE ROW LEVEL SECURITY;

--
-- Name: invoices; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.invoices ENABLE ROW LEVEL SECURITY;

--
-- Name: link_page_visits; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.link_page_visits ENABLE ROW LEVEL SECURITY;

--
-- Name: loyalty_transactions; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.loyalty_transactions ENABLE ROW LEVEL SECURITY;

--
-- Name: marketing_campaign_recipients; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.marketing_campaign_recipients ENABLE ROW LEVEL SECURITY;

--
-- Name: marketing_campaigns; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.marketing_campaigns ENABLE ROW LEVEL SECURITY;

--
-- Name: marketing_templates; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.marketing_templates ENABLE ROW LEVEL SECURITY;

--
-- Name: membership_events; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.membership_events ENABLE ROW LEVEL SECURITY;

--
-- Name: membership_plan_items; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.membership_plan_items ENABLE ROW LEVEL SECURITY;

--
-- Name: membership_plans; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.membership_plans ENABLE ROW LEVEL SECURITY;

--
-- Name: membership_usages; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.membership_usages ENABLE ROW LEVEL SECURITY;

--
-- Name: memberships; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.memberships ENABLE ROW LEVEL SECURITY;

--
-- Name: message_settings; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.message_settings ENABLE ROW LEVEL SECURITY;

--
-- Name: messages; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.messages ENABLE ROW LEVEL SECURITY;

--
-- Name: package_plan_items; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.package_plan_items ENABLE ROW LEVEL SECURITY;

--
-- Name: package_plans; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.package_plans ENABLE ROW LEVEL SECURITY;

--
-- Name: package_usages; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.package_usages ENABLE ROW LEVEL SECURITY;

--
-- Name: payment_events; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.payment_events ENABLE ROW LEVEL SECURITY;

--
-- Name: payment_links; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.payment_links ENABLE ROW LEVEL SECURITY;

--
-- Name: payment_qr_codes; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.payment_qr_codes ENABLE ROW LEVEL SECURITY;

--
-- Name: payment_vouchers; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.payment_vouchers ENABLE ROW LEVEL SECURITY;

--
-- Name: payment_webhooks; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.payment_webhooks ENABLE ROW LEVEL SECURITY;

--
-- Name: payments; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.payments ENABLE ROW LEVEL SECURITY;

--
-- Name: pipelines; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.pipelines ENABLE ROW LEVEL SECURITY;

--
-- Name: plan_payments; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.plan_payments ENABLE ROW LEVEL SECURITY;

--
-- Name: platform_audit_logs; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.platform_audit_logs ENABLE ROW LEVEL SECURITY;

--
-- Name: product_brands; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.product_brands ENABLE ROW LEVEL SECURITY;

--
-- Name: product_categories; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.product_categories ENABLE ROW LEVEL SECURITY;

--
-- Name: products; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.products ENABLE ROW LEVEL SECURITY;

--
-- Name: professional_schedules; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.professional_schedules ENABLE ROW LEVEL SECURITY;

--
-- Name: professional_specialties; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.professional_specialties ENABLE ROW LEVEL SECURITY;

--
-- Name: professionals; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.professionals ENABLE ROW LEVEL SECURITY;

--
-- Name: purchase_order_items; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.purchase_order_items ENABLE ROW LEVEL SECURITY;

--
-- Name: purchase_orders; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.purchase_orders ENABLE ROW LEVEL SECURITY;

--
-- Name: quote_installments; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.quote_installments ENABLE ROW LEVEL SECURITY;

--
-- Name: quote_items; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.quote_items ENABLE ROW LEVEL SECURITY;

--
-- Name: quote_status_history; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.quote_status_history ENABLE ROW LEVEL SECURITY;

--
-- Name: quotes; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.quotes ENABLE ROW LEVEL SECURITY;

--
-- Name: recalls; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.recalls ENABLE ROW LEVEL SECURITY;

--
-- Name: record_template_services; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.record_template_services ENABLE ROW LEVEL SECURITY;

--
-- Name: record_templates; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.record_templates ENABLE ROW LEVEL SECURITY;

--
-- Name: refund_requests; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.refund_requests ENABLE ROW LEVEL SECURITY;

--
-- Name: roles; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.roles ENABLE ROW LEVEL SECURITY;

--
-- Name: room_blocks; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.room_blocks ENABLE ROW LEVEL SECURITY;

--
-- Name: rooms; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.rooms ENABLE ROW LEVEL SECURITY;

--
-- Name: saas_cancellations; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.saas_cancellations ENABLE ROW LEVEL SECURITY;

--
-- Name: saas_coupon_redemptions; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.saas_coupon_redemptions ENABLE ROW LEVEL SECURITY;

--
-- Name: saas_dunning_attempts; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.saas_dunning_attempts ENABLE ROW LEVEL SECURITY;

--
-- Name: saas_events; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.saas_events ENABLE ROW LEVEL SECURITY;

--
-- Name: saas_payment_methods; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.saas_payment_methods ENABLE ROW LEVEL SECURITY;

--
-- Name: saas_support_messages; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.saas_support_messages ENABLE ROW LEVEL SECURITY;

--
-- Name: saas_support_sessions; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.saas_support_sessions ENABLE ROW LEVEL SECURITY;

--
-- Name: saas_support_tickets; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.saas_support_tickets ENABLE ROW LEVEL SECURITY;

--
-- Name: sale_items; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.sale_items ENABLE ROW LEVEL SECURITY;

--
-- Name: sale_refunds; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.sale_refunds ENABLE ROW LEVEL SECURITY;

--
-- Name: sales; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.sales ENABLE ROW LEVEL SECURITY;

--
-- Name: sample_records; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.sample_records ENABLE ROW LEVEL SECURITY;

--
-- Name: service_branch_prices; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.service_branch_prices ENABLE ROW LEVEL SECURITY;

--
-- Name: service_branches; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.service_branches ENABLE ROW LEVEL SECURITY;

--
-- Name: service_categories; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.service_categories ENABLE ROW LEVEL SECURITY;

--
-- Name: service_professionals; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.service_professionals ENABLE ROW LEVEL SECURITY;

--
-- Name: service_rooms; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.service_rooms ENABLE ROW LEVEL SECURITY;

--
-- Name: service_supplies; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.service_supplies ENABLE ROW LEVEL SECURITY;

--
-- Name: services; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.services ENABLE ROW LEVEL SECURITY;

--
-- Name: slot_holds; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.slot_holds ENABLE ROW LEVEL SECURITY;

--
-- Name: specialties; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.specialties ENABLE ROW LEVEL SECURITY;

--
-- Name: statuses; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.statuses ENABLE ROW LEVEL SECURITY;

--
-- Name: stock_balances; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.stock_balances ENABLE ROW LEVEL SECURITY;

--
-- Name: stock_transfer_items; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.stock_transfer_items ENABLE ROW LEVEL SECURITY;

--
-- Name: stock_transfers; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.stock_transfers ENABLE ROW LEVEL SECURITY;

--
-- Name: subscription_invoices; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.subscription_invoices ENABLE ROW LEVEL SECURITY;

--
-- Name: subscriptions; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.subscriptions ENABLE ROW LEVEL SECURITY;

--
-- Name: suppliers; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.suppliers ENABLE ROW LEVEL SECURITY;

--
-- Name: surveys; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.surveys ENABLE ROW LEVEL SECURITY;

--
-- Name: tenant_addons; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.tenant_addons ENABLE ROW LEVEL SECURITY;

--
-- Name: tenant_contacts; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.tenant_contacts ENABLE ROW LEVEL SECURITY;

--
-- Name: tenant_integrations; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.tenant_integrations ENABLE ROW LEVEL SECURITY;

--
-- Name: api_keys tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.api_keys USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: appointment_series tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.appointment_series USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: appointment_status_history tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.appointment_status_history USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: appointments tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.appointments USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: assistant_logs tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.assistant_logs USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: audit_events tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.audit_events USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: automation_logs tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.automation_logs USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: automation_rules tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.automation_rules USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: availability_blocks tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.availability_blocks USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: backups tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.backups USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: blog_posts tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.blog_posts USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: branch_hours tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.branch_hours USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: branches tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.branches USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: calendar_feeds tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.calendar_feeds USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: care_record_addenda tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.care_record_addenda USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: care_record_files tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.care_record_files USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: care_record_reads tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.care_record_reads USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: care_records tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.care_records USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: cash_movements tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.cash_movements USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: cash_registers tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.cash_registers USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: cash_sessions tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.cash_sessions USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: class_enrollments tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.class_enrollments USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: class_sessions tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.class_sessions USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: commission_entries tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.commission_entries USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: commission_rules tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.commission_rules USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: companies tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.companies USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: complaints tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.complaints USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: coupon_redemptions tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.coupon_redemptions USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: coupons tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.coupons USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: currency_change_rows tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.currency_change_rows USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: currency_changes tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.currency_changes USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: customer_consent_events tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.customer_consent_events USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: customer_consents tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.customer_consents USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: customer_dependents tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.customer_dependents USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: customer_messages tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.customer_messages USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: customer_notes tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.customer_notes USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: customer_package_events tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.customer_package_events USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: customer_package_items tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.customer_package_items USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: customer_packages tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.customer_packages USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: customer_referrals tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.customer_referrals USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: customer_stage_changes tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.customer_stage_changes USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: customer_tag_assignments tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.customer_tag_assignments USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: customer_tags tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.customer_tags USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: customers tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.customers USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: data_erasures tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.data_erasures USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: data_exports tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.data_exports USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: data_import_keys tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.data_import_keys USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: data_imports tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.data_imports USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: email_suppressions tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.email_suppressions USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: error_logs tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.error_logs USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: exchange_rates tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.exchange_rates USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: gift_card_transactions tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.gift_card_transactions USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: gift_cards tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.gift_cards USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: holidays tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.holidays USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: idempotency_keys tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.idempotency_keys USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: integration_logs tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.integration_logs USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: inventory_movements tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.inventory_movements USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: invoice_series tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.invoice_series USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: invoices tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.invoices USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: link_page_visits tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.link_page_visits USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: loyalty_transactions tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.loyalty_transactions USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: marketing_campaign_recipients tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.marketing_campaign_recipients USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: marketing_campaigns tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.marketing_campaigns USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: marketing_templates tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.marketing_templates USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: membership_events tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.membership_events USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: membership_plan_items tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.membership_plan_items USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: membership_plans tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.membership_plans USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: membership_usages tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.membership_usages USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: memberships tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.memberships USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: message_settings tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.message_settings USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: messages tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.messages USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: package_plan_items tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.package_plan_items USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: package_plans tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.package_plans USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: package_usages tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.package_usages USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: payment_events tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.payment_events USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: payment_links tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.payment_links USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: payment_qr_codes tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.payment_qr_codes USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: payment_vouchers tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.payment_vouchers USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: payment_webhooks tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.payment_webhooks USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: payments tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.payments USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: pipelines tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.pipelines USING ((public.app_rls_bypass() OR (tenant_id IS NULL) OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: plan_payments tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.plan_payments USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: platform_audit_logs tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.platform_audit_logs USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: product_brands tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.product_brands USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: product_categories tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.product_categories USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: products tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.products USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: professional_schedules tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.professional_schedules USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: professional_specialties tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.professional_specialties USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: professionals tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.professionals USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: purchase_order_items tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.purchase_order_items USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: purchase_orders tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.purchase_orders USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: quote_installments tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.quote_installments USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: quote_items tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.quote_items USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: quote_status_history tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.quote_status_history USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: quotes tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.quotes USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: recalls tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.recalls USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: record_template_services tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.record_template_services USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: record_templates tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.record_templates USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: refund_requests tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.refund_requests USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: roles tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.roles USING ((public.app_rls_bypass() OR (tenant_id IS NULL) OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: room_blocks tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.room_blocks USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: rooms tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.rooms USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: saas_cancellations tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.saas_cancellations USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: saas_coupon_redemptions tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.saas_coupon_redemptions USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: saas_dunning_attempts tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.saas_dunning_attempts USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: saas_events tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.saas_events USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: saas_payment_methods tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.saas_payment_methods USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: saas_support_messages tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.saas_support_messages USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: saas_support_sessions tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.saas_support_sessions USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: saas_support_tickets tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.saas_support_tickets USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: sale_items tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.sale_items USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: sale_refunds tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.sale_refunds USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: sales tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.sales USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: sample_records tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.sample_records USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: service_branch_prices tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.service_branch_prices USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: service_branches tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.service_branches USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: service_categories tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.service_categories USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: service_professionals tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.service_professionals USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: service_rooms tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.service_rooms USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: service_supplies tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.service_supplies USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: services tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.services USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: slot_holds tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.slot_holds USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: specialties tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.specialties USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: statuses tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.statuses USING ((public.app_rls_bypass() OR (tenant_id IS NULL) OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: stock_balances tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.stock_balances USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: stock_transfer_items tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.stock_transfer_items USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: stock_transfers tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.stock_transfers USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: subscription_invoices tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.subscription_invoices USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: subscriptions tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.subscriptions USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: suppliers tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.suppliers USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: surveys tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.surveys USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: tenant_addons tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.tenant_addons USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: tenant_contacts tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.tenant_contacts USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: tenant_integrations tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.tenant_integrations USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: tenant_sequences tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.tenant_sequences USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: tenant_settings tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.tenant_settings USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: units tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.units USING ((public.app_rls_bypass() OR (tenant_id IS NULL) OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: user_notifications tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.user_notifications USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: user_permissions tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.user_permissions USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: user_roles tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.user_roles USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: users tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.users USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: waitlist_entries tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.waitlist_entries USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: waitlist_offers tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.waitlist_offers USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: walkin_entries tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.walkin_entries USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: warehouses tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.warehouses USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: web_leads tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.web_leads USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: webhook_deliveries tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.webhook_deliveries USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: webhook_endpoints tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.webhook_endpoints USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: whatsapp_conversations tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.whatsapp_conversations USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: whatsapp_messages tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.whatsapp_messages USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: whatsapp_templates tenant_isolation; Type: POLICY; Schema: public; Owner: -
--

CREATE POLICY tenant_isolation ON public.whatsapp_templates USING ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id()))) WITH CHECK ((public.app_rls_bypass() OR (tenant_id = public.app_tenant_id())));


--
-- Name: tenant_sequences; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.tenant_sequences ENABLE ROW LEVEL SECURITY;

--
-- Name: tenant_settings; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.tenant_settings ENABLE ROW LEVEL SECURITY;

--
-- Name: units; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.units ENABLE ROW LEVEL SECURITY;

--
-- Name: user_notifications; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.user_notifications ENABLE ROW LEVEL SECURITY;

--
-- Name: user_permissions; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.user_permissions ENABLE ROW LEVEL SECURITY;

--
-- Name: user_roles; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.user_roles ENABLE ROW LEVEL SECURITY;

--
-- Name: users; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.users ENABLE ROW LEVEL SECURITY;

--
-- Name: waitlist_entries; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.waitlist_entries ENABLE ROW LEVEL SECURITY;

--
-- Name: waitlist_offers; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.waitlist_offers ENABLE ROW LEVEL SECURITY;

--
-- Name: walkin_entries; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.walkin_entries ENABLE ROW LEVEL SECURITY;

--
-- Name: warehouses; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.warehouses ENABLE ROW LEVEL SECURITY;

--
-- Name: web_leads; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.web_leads ENABLE ROW LEVEL SECURITY;

--
-- Name: webhook_deliveries; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.webhook_deliveries ENABLE ROW LEVEL SECURITY;

--
-- Name: webhook_endpoints; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.webhook_endpoints ENABLE ROW LEVEL SECURITY;

--
-- Name: whatsapp_conversations; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.whatsapp_conversations ENABLE ROW LEVEL SECURITY;

--
-- Name: whatsapp_messages; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.whatsapp_messages ENABLE ROW LEVEL SECURITY;

--
-- Name: whatsapp_templates; Type: ROW SECURITY; Schema: public; Owner: -
--

ALTER TABLE public.whatsapp_templates ENABLE ROW LEVEL SECURITY;

--
-- PostgreSQL database dump complete
--

\unrestrict ikcep1hh6fJdNFKpz0Nc6aD67fNVdCDogHiTr6pWbetN7Q6JqSiyO36d9Z8Q31p

--
-- PostgreSQL database dump
--

\restrict L0kU60LfWh5HqVcwPTQcw1GSgZj3HZ3J1JqL0IyTltWwkN1055vjiGDbd5133ht

-- Dumped from database version 17.11
-- Dumped by pg_dump version 17.11

SET statement_timeout = 0;
SET lock_timeout = 0;
SET idle_in_transaction_session_timeout = 0;
SET client_encoding = 'UTF8';
SET standard_conforming_strings = on;
SELECT pg_catalog.set_config('search_path', '', false);
SET check_function_bodies = false;
SET xmloption = content;
SET client_min_messages = warning;
SET row_security = off;

--
-- Data for Name: migrations; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.migrations (id, migration, batch) FROM stdin;
1	0001_01_01_000000_esquema_inicial	1
2	0001_01_01_000001_datos_esenciales	1
3	2026_10_21_000000_campanas	1
4	2026_10_22_000000_servicios_sin_estado	2
5	2026_10_22_000001_permiso_exportar	2
6	2026_10_22_000002_usuarios_ultimo_ingreso_y_permisos	2
7	2026_10_22_000003_separar_horarios_y_pagos	2
8	2026_10_22_000004_tablero_de_clientes	2
9	2026_10_22_000005_campanas_sin_plantillas	2
10	2026_10_22_000006_modulo_api_y_webhooks	2
11	2026_10_22_000007_modulos_como_el_menu	2
12	2026_10_25_000001_modulo_inventario	2
13	2026_10_25_000002_modulo_fidelizacion	2
14	2026_10_25_000003_modulo_presupuestos	2
15	2026_10_27_000001_stock_desde_la_primera_entrada	2
16	2026_10_27_000002_modulos_con_inventario_y_marketing	2
17	2026_10_27_000003_planes_de_tratamiento	2
18	2026_10_27_000004_marca_de_la_empresa	2
19	2026_10_28_000001_rubro_apaga_al_empezar	2
20	2026_10_28_000002_auditoria	2
21	2026_10_29_000001_modulo_cola_sin_cita	2
22	2026_10_31_000001_cola_sin_cita_permisos_de_roles	2
23	2026_11_01_000001_tablero_automatico	2
24	2026_11_01_000002_automatizaciones	2
25	2026_11_01_000003_reportes	2
26	2026_11_02_000001_paquetes_en_linea	2
27	2026_11_02_000002_mis_numeros	2
28	2026_11_02_000003_candado_citas_cruzadas	2
29	2026_11_02_000004_turnos_de_caja_propios	2
30	2026_11_02_000005_servicios_por_sede	2
31	2026_11_03_000001_cobro_de_planes	2
32	2026_11_03_000002_seguridad_de_ingreso	2
33	2026_11_03_000003_cambio_obligatorio_de_contrasena	2
34	2026_11_03_000004_invitaciones_por_correo	2
35	2026_11_03_000005_pago_del_plan_por_transferencia	2
36	2026_11_04_000001_comisiones	2
37	2026_11_04_000002_reglas_de_comision_claras	2
38	2026_11_10_000001_culqi_y_morosidad	2
39	2026_11_13_000001_meta_del_profesional	2
40	2026_11_13_000002_comprobantes_de_clientes	2
41	2026_11_13_000003_baja_de_empresas	2
42	2026_11_16_000001_libro_de_reclamaciones	2
43	2026_11_16_000002_reserva_publica	2
44	2026_11_16_000003_anular_comprobantes	2
45	2026_11_16_000004_unir_y_anonimizar_clientes	2
46	2026_11_18_000001_membresias	2
47	2026_11_18_000002_membresias_historial	2
48	2026_11_18_000010_whatsapp_y_asistente	2
49	2026_11_18_000011_permiso_responder_whatsapp	2
50	2026_11_18_000020_permisos_por_accion_de_la_cita	2
51	2026_11_18_000021_turnos_de_la_lista_de_espera	2
52	2026_11_18_000030_ventas_revision_y_aprobaciones	2
53	2026_11_18_000040_clientes_datos_y_celular	2
54	2026_11_18_000041_clientes_notas_etiquetas_y_permisos	2
55	2026_11_19_000001_facturacion_electronica	2
56	2026_11_19_000010_campanas_por_whatsapp	2
57	2026_11_19_000020_clases_grupales	2
58	2026_11_19_000030_api_y_webhooks	2
59	2026_11_19_000031_permisos_de_api_y_webhooks	2
60	2026_11_19_000040_operacion_de_la_plataforma	2
61	2026_11_19_000050_aislamiento_en_la_base	2
62	2026_11_19_000051_claves_de_idempotencia	2
63	2026_11_19_000060_sitio_web_comercial	2
64	2026_11_19_000070_auditoria_inalterable	2
65	2026_11_19_000090_privacidad_de_fichas	2
66	2026_11_24_000101_citas_recurrentes_y_catalogo	2
67	2026_11_24_000102_rubros_que_faltaban_del_kit	2
68	2026_11_24_000201_ventas_comprobantes_y_fichas	2
69	2026_11_24_000301_suscripcion_y_operacion_saas	2
70	2026_11_24_000401_encuestas_resenas_y_canales	2
71	2026_11_24_000601_integraciones_por_detras	2
72	2026_11_25_000101_salas_al_agendar_y_vigencias_de_horario	2
73	2026_11_25_000201_alerta_del_dependiente	2
74	2026_11_25_000301_complementos_bitacora_y_retencion	2
75	2026_11_25_000401_reportes_en_cola_y_conversion_con_adelanto	2
76	2026_11_25_000501_borrado_de_empresas_con_plazo	2
77	2026_11_25_000701_comisiones_no_se_borran_con_el_profesional	2
78	2026_11_25_000801_productos_que_vuelven_en_devolucion_parcial	2
79	2026_11_25_001101_bloqueos_de_salas_y_equipos	2
80	2026_11_25_001201_catalogo_equipo_y_cola	2
81	2026_11_25_001301_clientes_fichas_y_presupuestos	2
82	2026_11_25_001401_fidelizacion_y_ventas_tanda_4	2
83	2026_11_25_001501_suscripcion_novedades_y_plantillas	2
84	2026_11_25_001601_enlace_visitas_blog_y_registro	2
85	2026_11_25_001701_integraciones_listas_con_claves	2
86	2026_11_25_001801_comision_por_categoria	2
87	2026_11_25_001901_adelanto_como_saldo_a_favor	2
88	2026_12_01_000101_roles_marketing_y_almacen	2
89	2026_12_01_000201_pago_confirmado_por_aviso	2
90	2026_12_01_000202_recepcionista_ia_y_encuestas_como_modulos	2
91	2026_12_01_000301_extensiones_y_slug_sin_mayusculas	2
92	2026_12_01_000302_colas_de_trabajo	2
93	2026_12_01_000401_versiones_de_plantilla_de_rubro	2
94	2026_12_01_000402_compras_estado_enviada_como_el_kit	2
95	2026_12_01_000601_ayuda_por_rol	2
96	2026_12_01_000602_migracion_de_datos	2
97	2026_12_01_000701_sms_y_rebotes_de_correo	2
98	2026_12_01_000801_automatizaciones_por_whatsapp	2
99	2026_12_01_000802_clics_en_campanas	2
100	2026_12_01_000803_paquete_sin_saldo	2
101	2026_12_02_000301_rebotes_de_la_plataforma_y_complemento_por_pagar	2
102	2026_12_02_000401_igv_por_servicio_y_producto	2
103	2026_12_02_000501_igv_de_paquetes_y_membresias	2
104	2026_12_02_000601_auditoria_sin_datos_personales	2
105	2026_12_02_000801_encuestas_e_ia_segun_el_plan	2
106	2026_12_02_000901_roles_de_fabrica_como_el_kit	2
107	2026_12_02_001001_como_nos_conocio_el_cliente	2
108	2026_12_02_002201_complemento_quitado_por_venir_en_el_plan	2
109	2026_12_02_002301_aperturas_en_campanas	2
110	2026_12_08_000100_respaldos	2
111	2026_12_11_000601_horarios_apartados	3
112	2026_12_11_000701_anular_y_devolver_por_separado	3
113	2026_12_11_000702_membresia_pausa_con_regreso	3
114	2026_12_11_000801_soporte_entra_con_permiso	3
115	2026_12_11_000802_tope_de_sms_por_plan	3
116	2026_12_11_000901_sede_principal	3
117	2026_12_11_0011_01_version_de_plantilla_en_la_ficha	3
118	2026_12_11_0011_02_tipo_de_sala_o_equipo	3
119	2026_12_11_0013_01_codigo_de_producto_eliminado_libre	3
120	2026_12_11_0014_01_codigo_de_cliente_unico	3
121	2026_12_11_0014_02_permisos_conocidos_por_rol	3
122	2026_12_11_001601_quitar_tabla_medical_records	3
123	2026_12_11_002001_blog_de_las_empresas	3
124	2026_12_11_0031_01_bloqueos_que_se_repiten	3
125	2026_12_11_0031_02_feriado_de_medio_dia	3
126	2026_12_11_0031_03_candado_con_tiempos_de_preparacion	3
127	2026_12_11_0033_01_correo_confirmado_y_bloqueo_por_equipo	3
128	2026_12_11_0034_01_fichas_compartidas_en_el_portal	3
129	2026_12_11_0034_02_lista_de_espera_por_dias	3
130	2026_12_11_0035_01_deshacer_cambios_de_moneda	3
131	2026_12_11_0035_02_qr_de_pago_por_sede	3
132	2026_12_11_0035_03_conciliar_pagos_y_comision	3
133	2026_12_11_0036_01_cupones_por_cliente_y_propina_del_profesional	3
134	2026_12_11_0037_01_avisos_por_persona_y_varias_sedes	3
135	2026_12_11_0037_02_correo_en_la_bandeja	3
136	2026_12_11_0038_01_foto_del_profesional	3
137	2026_12_11_0038_02_catalogo_de_modulos_completo	3
138	2026_12_11_0041_01_tema_por_cuenta	3
139	2026_12_11_0041_02_tipo_de_cambio_del_dia	3
140	2026_12_11_0042_01_firma_del_cliente_en_la_ficha	3
141	2026_12_11_0042_02_fecha_de_cierre_del_control	3
142	2026_12_15_0050_01_nombre_citaspro360	3
143	2026_12_15_0051_01_grupos_de_rubros_y_adiestramiento	3
144	2026_12_15_0060_01_marketplace	3
145	2026_12_15_0061_01_foto_en_la_resena	3
\.


--
-- Name: migrations_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.migrations_id_seq', 145, true);


--
-- PostgreSQL database dump complete
--

\unrestrict L0kU60LfWh5HqVcwPTQcw1GSgZj3HZ3J1JqL0IyTltWwkN1055vjiGDbd5133ht

