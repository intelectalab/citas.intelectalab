DO $classes$
DECLARE
  v_tenant constant uuid := 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380aaa';
  v_branch constant uuid := 'b0eebc99-9c0b-4ef8-bb6d-6bb9bd380da1';
  tz constant text := 'America/Lima';
  today date := (now() AT TIME ZONE 'America/Lima')::date;
  owner uuid;
  room uuid;
  plan record;
  series uuid;
  d date;
  starts timestamptz;
  ends timestamptz;
  session uuid;
  people uuid[];
  wanted int;
  i int;
  state text;
  n int := 0;
BEGIN
  IF to_regclass('public.class_enrollments') IS NULL OR NOT EXISTS (SELECT 1 FROM tenants WHERE id = v_tenant) THEN
    RETURN;
  END IF;

  IF EXISTS (SELECT 1 FROM class_sessions WHERE tenant_id = v_tenant) THEN
    RETURN;
  END IF;

  SELECT id INTO owner FROM users WHERE tenant_id = v_tenant ORDER BY is_owner DESC, created_at LIMIT 1;
  SELECT id INTO room FROM rooms WHERE tenant_id = v_tenant AND branch_id = v_branch ORDER BY name LIMIT 1;
  SELECT array_agg(c.id ORDER BY c.code) INTO people FROM customers c WHERE c.tenant_id = v_tenant AND c.deleted_at IS NULL;

  IF people IS NULL THEN
    RETURN;
  END IF;

  FOR plan IN
    SELECT s.id AS service_id, s.name, s.duration_minutes, s.capacity, p.id AS professional_id, v.weekdays, v.at
    FROM (VALUES
      ('Yoga', 'Sebastián Llerena', ARRAY[1, 3, 5], '12:30'::time),
      ('Pilates mat', 'Sebastián Llerena', ARRAY[2, 4], '12:30'::time),
      ('Funcional', 'Sebastián Llerena', ARRAY[6], '12:30'::time),
      ('Stretching', 'Rodrigo Salas', ARRAY[1, 3], '15:00'::time),
      ('Funcional', 'Rodrigo Salas', ARRAY[2, 4], '15:00'::time)
    ) AS v(service, professional, weekdays, at)
    JOIN services s ON s.tenant_id = v_tenant AND s.name = v.service AND s.kind = 'group'
    JOIN professionals p ON p.tenant_id = v_tenant AND p.display_name = v.professional
  LOOP
    series := gen_random_uuid();

    FOR d IN SELECT g::date FROM generate_series(today - 14, today + 14, interval '1 day') AS g LOOP
      CONTINUE WHEN NOT (extract(dow FROM d)::int = ANY (plan.weekdays));
      CONTINUE WHEN EXISTS (SELECT 1 FROM holidays h WHERE h.tenant_id = v_tenant AND h.date = d AND h.closed AND (h.branch_id IS NULL OR h.branch_id = v_branch));

      starts := (d + plan.at) AT TIME ZONE tz;
      ends := starts + make_interval(mins => plan.duration_minutes);

      CONTINUE WHEN EXISTS (
        SELECT 1 FROM appointments a
        WHERE a.professional_id = plan.professional_id AND a.status NOT IN ('cancelled', 'no_show')
          AND a.starts_at < ends AND a.ends_at > starts
      );

      n := n + 1;
      session := gen_random_uuid();

      INSERT INTO class_sessions (id, tenant_id, branch_id, service_id, professional_id, room_id, series_id, title, starts_at, ends_at, capacity, created_by, created_at, updated_at)
      VALUES (session, v_tenant, v_branch, plan.service_id, plan.professional_id, room, series, plan.name, starts, ends, plan.capacity, owner, now() - interval '20 days', now() - interval '20 days');

      wanted := CASE
        WHEN n % 7 = 0 AND starts > now() THEN plan.capacity + 2
        ELSE greatest(2, round(plan.capacity * (0.4 + (n % 5) * 0.12))::int)
      END;

      FOR i IN 1..least(wanted, array_length(people, 1)) LOOP
        state := CASE
          WHEN i > plan.capacity THEN 'waitlist'
          WHEN ends < now() THEN CASE WHEN (i + n) % 8 = 0 THEN 'no_show' ELSE 'attended' END
          ELSE 'enrolled'
        END;

        INSERT INTO class_enrollments (tenant_id, class_session_id, customer_id, status, source, attended_at, created_by, created_at, updated_at)
        VALUES (
          v_tenant, session, people[1 + (i + n * 5) % array_length(people, 1)], state,
          CASE WHEN (i + n) % 3 = 0 THEN 'portal' ELSE 'staff' END,
          CASE WHEN state = 'attended' THEN starts END,
          CASE WHEN (i + n) % 3 = 0 THEN NULL ELSE owner END,
          least(now(), starts - make_interval(days => 1 + (i % 4))), least(now(), starts - make_interval(days => 1 + (i % 4)))
        )
        ON CONFLICT DO NOTHING;
      END LOOP;
    END LOOP;
  END LOOP;
END
$classes$;
