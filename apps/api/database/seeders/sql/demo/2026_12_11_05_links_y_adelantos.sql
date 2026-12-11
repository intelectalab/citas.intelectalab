DO $links$
DECLARE
  tz constant text := 'America/Lima';
  site text := rtrim(coalesce(nullif(current_setting('app.frontend_url', true), ''), 'http://localhost:3000'), '/');
  t record;
  a record;
  owner uuid;
  sale uuid;
  sale_code text;
  pay uuid;
  seq int;
  amount numeric;
  token text;
  paid timestamptz;
  n int;
BEGIN
  IF to_regclass('public.payment_links') IS NULL THEN
    RETURN;
  END IF;

  FOR t IN SELECT id FROM tenants WHERE status = 'active' ORDER BY created_at, id LOOP
    CONTINUE WHEN EXISTS (SELECT 1 FROM payment_links WHERE tenant_id = t.id);
    SELECT id INTO owner FROM users WHERE tenant_id = t.id AND is_owner ORDER BY created_at LIMIT 1;
    CONTINUE WHEN owner IS NULL;
    n := 0;

    FOR a IN
      SELECT ap.*, s.name AS service_name, s.deposit_value, s.deposit_type, s.requires_deposit
      FROM appointments ap
      JOIN services s ON s.id = ap.service_id
      WHERE ap.tenant_id = t.id AND ap.status = 'confirmed' AND ap.starts_at > now() + interval '1 day'
        AND ap.created_by IS NULL AND ap.price > 0
        AND NOT EXISTS (SELECT 1 FROM sales x WHERE x.appointment_id = ap.id)
        AND NOT EXISTS (SELECT 1 FROM sale_items x WHERE x.appointment_id = ap.id)
      ORDER BY s.requires_deposit DESC, ap.starts_at
      LIMIT 4
    LOOP
      n := n + 1;
      token := lower(substr(md5(random()::text || a.id::text), 1, 20) || substr(md5(a.id::text || clock_timestamp()::text), 1, 20));

      INSERT INTO tenant_sequences (tenant_id, key, next_value) VALUES (t.id, 'sale', 2)
      ON CONFLICT (tenant_id, key) DO UPDATE SET next_value = tenant_sequences.next_value + 1
      RETURNING next_value - 1 INTO seq;
      sale_code := 'V-' || lpad(seq::text, 6, '0');

      IF a.requires_deposit AND n <= 3 THEN
        amount := round(CASE WHEN coalesce(a.deposit_type, 'percent') = 'amount' THEN least(coalesce(a.deposit_value, 0), a.price) ELSE a.price * least(100, coalesce(a.deposit_value, 30)) / 100 END, 2);
        CONTINUE WHEN amount <= 0;
        paid := least(now(), a.created_at + interval '12 minutes');

        UPDATE appointments SET source = 'online', confirmed_at = paid WHERE id = a.id;

        INSERT INTO sales (tenant_id, branch_id, customer_id, appointment_id, code, status, subtotal, discount, tax, total, paid, balance, tax_rate, prices_include_tax, created_at, updated_at)
        VALUES (t.id, a.branch_id, a.customer_id, a.id, sale_code, 'partial', a.price, 0, round(a.price - a.price / 1.18, 2), a.price, amount, a.price - amount, 18, true, paid, paid)
        RETURNING id INTO sale;

        INSERT INTO sale_items (tenant_id, sale_id, item_type, reference_id, description, quantity, unit_price, discount, total, professional_id, appointment_id, position)
        VALUES (t.id, sale, 'service', a.service_id, a.service_name, 1, a.price, 0, a.price, a.professional_id, a.id, 0);

        INSERT INTO payments (tenant_id, branch_id, sale_id, appointment_id, customer_id, method, status, amount, change_amount, external_reference, provider, payment_url, confirmed_at, idempotency_key, created_at)
        VALUES (t.id, a.branch_id, sale, a.id, a.customer_id, 'deposit', 'confirmed', amount, 0, 'SIM-' || upper(substr(token, 1, 10)), 'simulated', site || '/pay/' || token, paid, 'link:' || token, paid)
        RETURNING id INTO pay;

        INSERT INTO payment_links (tenant_id, branch_id, token, purpose, status, amount, description, sale_id, customer_id, service_id, professional_id, customer_dependent_id, starts_at, ends_at, appointment_id, payment_id, provider, expires_at, paid_at, created_at, updated_at)
        VALUES (t.id, a.branch_id, token, 'deposit', 'paid', amount,
                left('Adelanto: ' || a.service_name || ' · ' || to_char(a.starts_at AT TIME ZONE tz, 'DD/MM HH24:MI'), 255),
                sale, a.customer_id, a.service_id, a.professional_id, a.customer_dependent_id, a.starts_at, a.ends_at, a.id, pay, 'simulated',
                paid + interval '1 hour', paid, paid - interval '10 minutes', paid);
      ELSE
        INSERT INTO sales (tenant_id, branch_id, customer_id, appointment_id, code, status, subtotal, discount, tax, total, paid, balance, tax_rate, prices_include_tax, created_by, created_at, updated_at)
        VALUES (t.id, a.branch_id, a.customer_id, a.id, sale_code, 'pending', a.price, 0, round(a.price - a.price / 1.18, 2), a.price, 0, a.price, 18, true, owner, now() - interval '2 days', now() - interval '2 days')
        RETURNING id INTO sale;

        INSERT INTO sale_items (tenant_id, sale_id, item_type, reference_id, description, quantity, unit_price, discount, total, professional_id, appointment_id, position)
        VALUES (t.id, sale, 'service', a.service_id, a.service_name, 1, a.price, 0, a.price, a.professional_id, a.id, 0);

        INSERT INTO payment_links (tenant_id, branch_id, token, purpose, status, amount, description, sale_id, customer_id, provider, expires_at, created_by, created_at, updated_at)
        VALUES (t.id, a.branch_id, token, 'sale', CASE WHEN n % 2 = 0 THEN 'pending' ELSE 'expired' END, a.price,
                left('Venta ' || sale_code || ' · ' || a.service_name, 255), sale, a.customer_id, 'simulated',
                CASE WHEN n % 2 = 0 THEN now() + interval '20 hours' ELSE now() - interval '1 day' END, owner,
                CASE WHEN n % 2 = 0 THEN now() - interval '4 hours' ELSE now() - interval '2 days' END, now() - interval '4 hours');
      END IF;
    END LOOP;
  END LOOP;
END
$links$;
