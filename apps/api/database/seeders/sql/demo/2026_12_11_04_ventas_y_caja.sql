DO $sales$
DECLARE
  tz constant text := 'America/Lima';
  today date := (now() AT TIME ZONE 'America/Lima')::date;
  t record;
  a record;
  buyer record;
  owner uuid;
  seller uuid;
  has_cash boolean;
  method text;
  register uuid;
  session uuid;
  sale uuid;
  sale_code text;
  pay uuid;
  seq int;
  sale_tax numeric;
  received numeric;
  day date;
  k int;
BEGIN
  FOR t IN SELECT id FROM tenants WHERE status = 'active' ORDER BY created_at, id LOOP
    has_cash := NOT EXISTS (SELECT 1 FROM cash_sessions WHERE tenant_id = t.id);
    SELECT id INTO owner FROM users WHERE tenant_id = t.id AND is_owner ORDER BY created_at LIMIT 1;
    CONTINUE WHEN owner IS NULL;

    SELECT u.id INTO seller
      FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id
      WHERE u.tenant_id = t.id AND r.slug IN ('reception', 'cashier') AND u.status = 'active'
      ORDER BY r.slug DESC, u.created_at LIMIT 1;
    seller := coalesce(seller, owner);
    k := 0;

    FOR a IN
      SELECT ap.*, s.name AS service_name
      FROM appointments ap
      JOIN services s ON s.id = ap.service_id
      WHERE ap.tenant_id = t.id AND ap.status = 'completed' AND ap.created_by IS NULL
        AND ap.customer_package_id IS NULL AND ap.price > 0 AND ap.completed_at IS NOT NULL
        AND NOT EXISTS (SELECT 1 FROM sales x WHERE x.appointment_id = ap.id)
        AND NOT EXISTS (SELECT 1 FROM sale_items x WHERE x.appointment_id = ap.id)
      ORDER BY ap.completed_at
    LOOP
      k := k + 1;
      method := (ARRAY['cash', 'yape', 'card', 'cash', 'plin', 'card', 'cash', 'transfer'])[1 + abs(hashtext(a.id::text)) % 8];
      register := NULL;
      session := NULL;

      IF method = 'cash' THEN
        SELECT id INTO register FROM cash_registers WHERE tenant_id = t.id AND branch_id = a.branch_id AND status = 'active' ORDER BY created_at LIMIT 1;

        IF NOT has_cash OR register IS NULL THEN
          method := 'yape';
        END IF;
      END IF;

      IF method = 'cash' THEN
        day := (a.completed_at AT TIME ZONE tz)::date;
        SELECT id INTO session FROM cash_sessions WHERE cash_register_id = register AND (opened_at AT TIME ZONE tz)::date = day LIMIT 1;

        IF session IS NULL THEN
          INSERT INTO cash_sessions (tenant_id, branch_id, cash_register_id, status, opened_by, closed_by, opening_amount, opened_at, closed_at)
          VALUES (
            t.id, a.branch_id, register, CASE WHEN day = today THEN 'open' ELSE 'closed' END, seller,
            CASE WHEN day = today THEN NULL ELSE seller END, 100,
            (day + time '07:50') AT TIME ZONE tz,
            CASE WHEN day = today THEN NULL ELSE (day + time '20:10') AT TIME ZONE tz END
          )
          RETURNING id INTO session;
        END IF;
      END IF;

      INSERT INTO tenant_sequences (tenant_id, key, next_value) VALUES (t.id, 'sale', 2)
      ON CONFLICT (tenant_id, key) DO UPDATE SET next_value = tenant_sequences.next_value + 1
      RETURNING next_value - 1 INTO seq;

      sale_code := 'V-' || lpad(seq::text, 6, '0');
      sale_tax := round(a.price - a.price / 1.18, 2);

      INSERT INTO sales (tenant_id, branch_id, customer_id, appointment_id, code, status, subtotal, discount, tax, total, paid, balance, tax_rate, prices_include_tax, created_by, paid_at, created_at, updated_at)
      VALUES (t.id, a.branch_id, a.customer_id, a.id, sale_code, 'paid', a.price, 0, sale_tax, a.price, a.price, 0, 18, true, seller, a.completed_at, a.completed_at, a.completed_at)
      RETURNING id INTO sale;

      INSERT INTO sale_items (tenant_id, sale_id, item_type, reference_id, description, quantity, unit_price, discount, total, professional_id, appointment_id, position)
      VALUES (t.id, sale, 'service', a.service_id, a.service_name, 1, a.price, 0, a.price, a.professional_id, a.id, 0);

      received := CASE WHEN method = 'cash' THEN ceil(a.price / 10) * 10 + CASE WHEN k % 3 = 0 THEN 10 ELSE 0 END ELSE a.price END;

      INSERT INTO payments (tenant_id, branch_id, sale_id, appointment_id, customer_id, method, status, amount, change_amount, external_reference, confirmed_at, cash_session_id, created_by, created_at)
      VALUES (
        t.id, a.branch_id, sale, a.id, a.customer_id, method, 'confirmed', a.price, received - a.price,
        CASE WHEN method <> 'cash' THEN 'OP-' || lpad((100000 + abs(hashtext(sale::text)) % 899999)::text, 6, '0') END,
        a.completed_at, session, seller, a.completed_at
      )
      RETURNING id INTO pay;

      IF session IS NOT NULL THEN
        INSERT INTO cash_movements (tenant_id, cash_session_id, type, amount, reference_type, reference_id, description, created_by, created_at)
        VALUES (t.id, session, 'sale', a.price, 'payment', pay, sale_code, seller, a.completed_at);
      END IF;

      INSERT INTO invoice_series (tenant_id, doc_type, serie, next_number) VALUES (t.id, 'boleta', 'B001', 2)
      ON CONFLICT (tenant_id, doc_type, serie) DO UPDATE SET next_number = invoice_series.next_number + 1
      RETURNING next_number - 1 INTO seq;

      SELECT cu.first_name, cu.last_name, cu.document_number, td.name AS doc_type INTO buyer
      FROM customers cu LEFT JOIN type_documents td ON td.id = cu.type_document_id WHERE cu.id = a.customer_id;

      INSERT INTO invoices (tenant_id, branch_id, sale_id, customer_id, doc_type, serie, number, customer_doc_type, customer_doc_number, customer_name, taxable, tax, total, status, provider, simulated, sunat_status, sunat_message, external_id, issued_by, issued_at, created_at)
      VALUES (t.id, a.branch_id, sale, a.customer_id, 'boleta', 'B001', seq, buyer.doc_type, buyer.document_number, trim(buyer.first_name || ' ' || buyer.last_name),
              a.price - sale_tax, sale_tax, a.price, 'issued', 'simulated', true, 'accepted', 'Simulación: el comprobante no se envió a SUNAT.', 'SIM-B001-' || seq, seller, a.completed_at, a.completed_at);
    END LOOP;

    IF NOT has_cash THEN
      CONTINUE;
    END IF;

    INSERT INTO cash_movements (tenant_id, cash_session_id, type, amount, description, created_by, created_at)
    SELECT cs.tenant_id, cs.id, 'expense', 25.00, 'Útiles de limpieza', cs.opened_by, cs.opened_at + interval '3 hours'
    FROM cash_sessions cs
    WHERE cs.tenant_id = t.id AND cs.status = 'closed' AND extract(dow FROM cs.opened_at AT TIME ZONE tz)::int = 1;

    UPDATE cash_sessions AS cs SET
      expected_amount = cs.opening_amount + coalesce(m.net, 0),
      closing_amount = cs.opening_amount + coalesce(m.net, 0) - CASE WHEN m.n = 2 THEN 5 ELSE 0 END,
      difference = CASE WHEN m.n = 2 THEN -5 ELSE 0 END,
      closing_notes = CASE WHEN m.n = 2 THEN 'Faltaron S/ 5: se dio mal un vuelto.' END
    FROM (
      SELECT s.id,
             (SELECT sum(CASE WHEN mv.type IN ('expense', 'withdrawal', 'refund') THEN -mv.amount ELSE mv.amount END) FROM cash_movements mv WHERE mv.cash_session_id = s.id) AS net,
             row_number() OVER (ORDER BY s.opened_at DESC) AS n
      FROM cash_sessions s
      WHERE s.tenant_id = t.id AND s.status = 'closed'
    ) AS m
    WHERE cs.id = m.id;

    IF NOT EXISTS (SELECT 1 FROM cash_sessions WHERE tenant_id = t.id AND status = 'open') THEN
      INSERT INTO cash_sessions (tenant_id, branch_id, cash_register_id, status, opened_by, opening_amount, opened_at)
      SELECT t.id, r.branch_id, r.id, 'open', seller, 100, least(now(), (today + time '07:50') AT TIME ZONE tz)
      FROM cash_registers r JOIN branches b ON b.id = r.branch_id
      WHERE r.tenant_id = t.id AND r.status = 'active' AND b.status = 'active'
      ORDER BY b.name LIMIT 1;
    END IF;
  END LOOP;
END
$sales$;
