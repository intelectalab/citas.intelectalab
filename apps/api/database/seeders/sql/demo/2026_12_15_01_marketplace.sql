UPDATE branches b SET latitude = v.lat, longitude = v.lng
FROM (VALUES
    ('Barranco', -12.148920, -77.021410),
    ('Magdalena del Mar', -12.090760, -77.069910),
    ('San Isidro', -12.096140, -77.035210),
    ('Miraflores', -12.121880, -77.029660),
    ('Santiago de Surco', -12.139870, -76.994230),
    ('San Borja', -12.099420, -76.998810),
    ('Jesús María', -12.074930, -77.046970),
    ('La Molina', -12.083110, -76.937010)
) AS v(district, lat, lng)
WHERE b.district = v.district
  AND b.latitude IS NULL
  AND b.tenant_id IN (
    'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a77', 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a88', 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a99',
    'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380aaa', 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11', 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380abb'
  );

UPDATE tenant_settings
SET marketplace = coalesce(marketplace, '{}'::jsonb) || jsonb_build_object('published', true, 'accepted_at', now(), 'terms_version', '2026-12-15', 'show_phone', true)
WHERE tenant_id IN (
    'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a77', 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a88', 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a99',
    'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380aaa', 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11', 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380abb'
  )
  AND coalesce((marketplace->>'published')::boolean, false) = false
  AND marketplace->>'accepted_at' IS NULL;

WITH comentarios(n, score, comment, reply) AS (VALUES
    (0, 10, 'Me atendieron puntual y con mucha paciencia. Volveré.', 'Gracias por venir, te esperamos pronto.'),
    (1, 9, 'Muy buen trato, el local está limpio y ordenado.', NULL),
    (2, 10, 'Excelente servicio, me explicaron todo antes de empezar.', 'Qué bueno que te sentiste en confianza.'),
    (3, 8, 'Todo bien, solo esperé unos minutos más de lo pensado.', 'Gracias por avisarnos, estamos ajustando los horarios.'),
    (4, 9, 'Reservé por internet en un minuto y me confirmaron por WhatsApp.', NULL),
    (5, 6, 'El servicio estuvo bien, pero el ambiente era un poco ruidoso.', 'Lamentamos el ruido, ya cambiamos la música de la sala.'),
    (6, 10, 'Súper recomendado, salí feliz.', NULL),
    (7, 9, 'Precios justos y atención amable.', NULL)
), elegidas AS (
    SELECT a.id, a.tenant_id, a.customer_id, a.professional_id, a.service_id, a.branch_id, a.starts_at,
           row_number() OVER (PARTITION BY a.tenant_id ORDER BY a.starts_at DESC) AS fila
    FROM appointments a
    JOIN customers c ON c.id = a.customer_id
    WHERE a.status = 'completed'
      AND c.email LIKE '%@example.com'
      AND a.tenant_id IN (
        'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a77', 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a88', 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a99',
        'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380aaa', 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11', 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380abb'
      )
)
INSERT INTO surveys (id, tenant_id, appointment_id, customer_id, professional_id, service_id, branch_id, token, status, send_at, sent_at, expires_at,
                     answered_at, score, comment, publish_consent, reply, replied_at, created_at, updated_at)
SELECT gen_random_uuid(), e.tenant_id, e.id, e.customer_id, e.professional_id, e.service_id, e.branch_id, md5(random()::text || e.id::text), 'answered',
       e.starts_at + interval '2 hours', e.starts_at + interval '2 hours', e.starts_at + interval '9 days',
       least(e.starts_at + interval '5 hours', now()), k.score, k.comment, true, k.reply, CASE WHEN k.reply IS NULL THEN NULL ELSE least(e.starts_at + interval '7 hours', now()) END, now(), now()
FROM elegidas e
JOIN comentarios k ON k.n = (e.fila - 1) % 8
WHERE e.fila <= (CASE e.tenant_id WHEN 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a88' THEN 14 WHEN 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a77' THEN 9 WHEN 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380abb' THEN 6 ELSE 4 END)
ON CONFLICT DO NOTHING;

WITH elegidas AS (
    SELECT a.id, row_number() OVER (PARTITION BY a.tenant_id ORDER BY a.starts_at DESC, a.id) AS fila
    FROM appointments a
    WHERE a.channel IS DISTINCT FROM 'marketplace'
      AND a.starts_at >= date_trunc('month', now()) - interval '1 month'
      AND a.starts_at < now()
      AND a.tenant_id IN ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a88', 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a77')
)
UPDATE appointments a
SET channel = 'marketplace', new_customer = ((e.fila / 9) % 3 <> 0), created_at = a.starts_at - interval '2 days'
FROM elegidas e
WHERE a.id = e.id AND e.fila % 9 = 1;
