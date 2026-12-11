BEGIN;
SET client_encoding = 'UTF8';

INSERT INTO record_templates (tenant_id, name, description, fields, consent_text, require_consent, is_default)
SELECT t.id, 'Toma de muestra', 'Datos de la muestra que se toma en el laboratorio o a domicilio',
  '[
    {"key": "fasting", "label": "Vino en ayunas", "type": "boolean", "required": false},
    {"key": "sample", "label": "Muestra tomada", "type": "select", "options": ["Sangre", "Orina", "Heces", "Hisopado"], "required": true},
    {"key": "place", "label": "Lugar de la toma", "type": "select", "options": ["En la sede", "A domicilio"], "required": false},
    {"key": "notes", "label": "Observaciones", "type": "textarea", "required": false},
    {"key": "next_control", "label": "Próximo control", "type": "next_control", "required": false}
  ]'::jsonb,
  'Autorizo la toma de muestra y el uso de mis datos para el análisis.', true,
  NOT EXISTS (SELECT 1 FROM record_templates x WHERE x.tenant_id = t.id AND x.is_default)
FROM tenants t
WHERE t.id = 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a55'
  AND NOT EXISTS (SELECT 1 FROM record_templates x WHERE x.tenant_id = t.id)
ON CONFLICT (tenant_id, name) DO NOTHING;

INSERT INTO record_template_services (tenant_id, record_template_id, service_id)
SELECT s.tenant_id, rt.id, s.id
FROM services s
JOIN record_templates rt ON rt.tenant_id = s.tenant_id AND rt.name = 'Toma de muestra'
WHERE s.tenant_id = 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a55'
  AND s.kind = 'individual'
  AND NOT EXISTS (SELECT 1 FROM record_template_services x WHERE x.service_id = s.id)
ON CONFLICT DO NOTHING;

CREATE TEMP TABLE demo_service_care (tenant_id uuid, name text, uses_record boolean, recall_label text, recall_days int, recall_service text) ON COMMIT DROP;
INSERT INTO demo_service_care VALUES
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11', 'Electrocardiograma', true, 'Control cardiológico', 180, NULL),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11', 'Curación de heridas', true, 'Siguiente curación', 3, 'Curación de heridas'),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11', 'Inyectable y control de signos', true, NULL, NULL, NULL),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11', 'Chequeo preventivo anual', true, 'Chequeo anual', 365, 'Chequeo preventivo anual'),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a22', 'Fluorización', true, 'Fluorización de refuerzo', 180, 'Fluorización'),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a22', 'Sellantes (por pieza)', true, NULL, NULL, NULL),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a22', 'Primera visita del niño', true, 'Control odontopediátrico', 180, NULL),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a22', 'Corona de porcelana', true, 'Control de la corona', 30, NULL),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a33', 'Terapia familiar', true, NULL, NULL, NULL),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a33', 'Orientación vocacional', true, NULL, NULL, NULL),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a33', 'Evaluación psicológica', true, 'Entrega de informe', 14, 'Entrega de informe psicológico'),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a33', 'Entrega de informe psicológico', true, NULL, NULL, NULL),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a44', 'Evaluación postural', true, 'Reevaluación postural', 30, 'Evaluación postural'),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a44', 'Masaje descontracturante', true, NULL, NULL, NULL),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a44', 'Punción seca', true, NULL, NULL, NULL),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a44', 'Drenaje linfático', true, NULL, NULL, NULL),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a55', 'Glucosa en ayunas', false, 'Control de glucosa', 90, 'Glucosa en ayunas'),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a55', 'Perfil lipídico', false, 'Control de colesterol', 180, 'Perfil lipídico'),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a66', 'Nebulización', true, NULL, NULL, NULL),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a66', 'Ecografía abdominal', true, NULL, NULL, NULL),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a66', 'Control de enfermería', true, NULL, NULL, NULL),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a66', 'Control de presión y glucosa', true, 'Control de presión y glucosa', 30, 'Control de presión y glucosa'),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a77', 'Uñas acrílicas', false, 'Relleno de uñas', 21, 'Uñas acrílicas'),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a88', 'Diseño y líneas', true, NULL, NULL, NULL),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a88', 'Tinte de barba', false, 'Retoque de tinte', 30, 'Tinte de barba'),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a99', 'Hidratación profunda', true, NULL, NULL, NULL),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a99', 'Microdermoabrasión', true, 'Siguiente sesión', 21, 'Microdermoabrasión'),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a99', 'Masaje reductor', true, NULL, NULL, NULL),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a99', 'Cavitación', true, 'Siguiente sesión', 7, 'Cavitación'),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380aaa', 'Plan de entrenamiento', true, 'Reevaluación física', 30, NULL),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380aaa', 'Asesoría nutricional', true, 'Control nutricional', 30, 'Asesoría nutricional'),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380abb', 'Consulta de urgencia', true, 'Control después de la urgencia', 7, NULL),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380abb', 'Colocación de microchip', true, NULL, NULL, NULL),
  ('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380abb', 'Profilaxis dental', true, 'Profilaxis dental anual', 365, 'Profilaxis dental');

INSERT INTO record_template_services (tenant_id, record_template_id, service_id)
SELECT s.tenant_id, rt.id, s.id
FROM demo_service_care v
JOIN services s ON s.tenant_id = v.tenant_id AND s.name = v.name
JOIN LATERAL (
  SELECT r.id FROM record_templates r
  WHERE r.tenant_id = s.tenant_id AND r.status = 'active'
  ORDER BY r.is_default DESC, r.created_at LIMIT 1
) AS rt ON true
WHERE v.uses_record
  AND NOT EXISTS (SELECT 1 FROM record_template_services x WHERE x.service_id = s.id)
ON CONFLICT DO NOTHING;

UPDATE services AS s SET recall_label = v.recall_label, recall_days = v.recall_days,
       recall_service_id = (SELECT r.id FROM services r WHERE r.tenant_id = s.tenant_id AND r.name = v.recall_service LIMIT 1)
FROM demo_service_care v
WHERE s.tenant_id = v.tenant_id AND s.name = v.name
  AND v.recall_label IS NOT NULL
  AND s.recall_label IS NULL;

INSERT INTO waitlist_entries (tenant_id, branch_id, customer_id, service_id, professional_id, date_from, date_to, time_from, time_to, notes, priority, created_at)
SELECT w.tenant_id, w.branch_id, w.customer_id, w.service_id,
       CASE WHEN w.n = 2 THEN w.professional_id END,
       current_date, CASE WHEN w.n = 1 THEN current_date + 10 END,
       CASE WHEN w.n = 1 THEN '08:00'::time END, CASE WHEN w.n = 1 THEN '12:00'::time END,
       CASE WHEN w.n = 1 THEN 'Solo puede en las mañanas.' ELSE 'Prefiere a su profesional de siempre.' END,
       CASE WHEN w.n = 1 THEN 1 ELSE 0 END,
       now() - make_interval(days => (w.n * 2)::int)
FROM (
  SELECT t.id AS tenant_id, b.id AS branch_id, c.id AS customer_id, sv.id AS service_id, ps.professional_id, c.n
  FROM tenants t
  JOIN LATERAL (
    SELECT bb.id FROM branches bb
    WHERE bb.tenant_id = t.id AND bb.status = 'active' AND EXISTS (SELECT 1 FROM professional_schedules s WHERE s.branch_id = bb.id)
    ORDER BY bb.name LIMIT 1
  ) AS b ON true
  JOIN LATERAL (
    SELECT cu.id, row_number() OVER (ORDER BY cu.code) AS n
    FROM customers cu WHERE cu.tenant_id = t.id AND cu.deleted_at IS NULL AND cu.email LIKE '%@example.com'
    ORDER BY cu.code OFFSET 4 LIMIT 2
  ) AS c ON true
  JOIN LATERAL (
    SELECT s.id FROM services s WHERE s.tenant_id = t.id AND s.kind = 'individual' ORDER BY s.name OFFSET c.n - 1 LIMIT 1
  ) AS sv ON true
  JOIN LATERAL (
    SELECT s.professional_id FROM professional_schedules s WHERE s.branch_id = b.id ORDER BY s.professional_id LIMIT 1
  ) AS ps ON true
  WHERE t.status = 'active'
    AND NOT EXISTS (SELECT 1 FROM waitlist_entries x WHERE x.tenant_id = t.id)
) AS w;

INSERT INTO recalls (tenant_id, customer_id, customer_dependent_id, service_id, professional_id, source_appointment_id, label, due_date, status, notes)
SELECT r.tenant_id, r.customer_id, r.customer_dependent_id, coalesce(r.recall_service_id, r.service_id), r.professional_id, r.appointment_id,
       coalesce(r.recall_label, 'Control de ' || lower(r.service_name)),
       current_date + (ARRAY[-5, 4, 30])[r.n],
       'pending',
       CASE WHEN r.n = 1 THEN 'Se le escribió y aún no responde.' END
FROM (
  SELECT t.id AS tenant_id, a.customer_id, a.customer_dependent_id, a.service_id, a.professional_id, a.id AS appointment_id,
         s.name AS service_name, s.recall_label, s.recall_service_id,
         row_number() OVER (PARTITION BY t.id ORDER BY (s.recall_label IS NULL), a.starts_at DESC) AS n
  FROM tenants t
  JOIN LATERAL (
    SELECT DISTINCT ON (x.customer_id) x.*
    FROM appointments x
    WHERE x.tenant_id = t.id AND x.status = 'completed'
    ORDER BY x.customer_id, x.starts_at DESC
  ) AS a ON true
  JOIN services s ON s.id = a.service_id
  WHERE t.status = 'active'
    AND NOT EXISTS (SELECT 1 FROM recalls x WHERE x.tenant_id = t.id)
) AS r
WHERE r.n <= 3;

INSERT INTO care_records (
  tenant_id, branch_id, record_template_id, template_snapshot, template_name, consent_text, require_consent,
  customer_id, customer_dependent_id, appointment_id, professional_id, data, consent_accepted, consent_accepted_at,
  is_private, status, signed_at, signed_by, locked_at, created_by, created_at, updated_at
)
SELECT a.tenant_id, a.branch_id, rt.id, rt.fields, rt.name, rt.consent_text, rt.require_consent,
       a.customer_id, a.customer_dependent_id, a.id, a.professional_id,
       coalesce((
         SELECT jsonb_object_agg(f.item->>'key', f.value)
         FROM (
           SELECT e.item, CASE
             WHEN e.item->>'type' IN ('text', 'textarea') THEN to_jsonb(CASE
               WHEN e.item->>'key' ~* '(reason|motivo|complaint)' THEN (ARRAY['Control de rutina', 'Molestia leve desde hace unos días', 'Seguimiento del tratamiento', 'Revisión preventiva'])[1 + hh.h % 4]
               WHEN e.item->>'key' ~* '(diag|dx|assess|impres)' THEN (ARRAY['Sin hallazgos de importancia', 'Evolución favorable', 'Cuadro leve, en control'])[1 + hh.h % 3]
               WHEN e.item->>'key' ~* '(treat|tx|plan|indic|recom)' THEN (ARRAY['Indicaciones generales y control en un mes', 'Continuar con lo indicado', 'Reposo relativo e hidratación'])[1 + hh.h % 3]
               WHEN e.item->>'key' ~* '(hist|antec|background)' THEN (ARRAY['Sin antecedentes de importancia', 'Niega alergias', 'Tratamiento previo sin complicaciones'])[1 + hh.h % 3]
               WHEN e.item->>'type' = 'text' THEN (ARRAY['Normal', 'Dentro de lo esperado', 'Sin cambios'])[1 + hh.h % 3]
               ELSE (ARRAY['Sin novedades.', 'Evolución favorable.', 'Se explicó el procedimiento y no hubo molestias.', 'Se dieron indicaciones para la casa.'])[1 + hh.h % 4]
             END)
             WHEN e.item->>'type' = 'select' AND jsonb_array_length(coalesce(e.item->'options', '[]'::jsonb)) > 0
               THEN e.item->'options'->(hh.h % jsonb_array_length(e.item->'options'))
             WHEN e.item->>'type' = 'multiselect' AND jsonb_array_length(coalesce(e.item->'options', '[]'::jsonb)) > 0
               THEN jsonb_build_array(e.item->'options'->(hh.h % jsonb_array_length(e.item->'options')))
             WHEN e.item->>'type' = 'boolean' THEN to_jsonb(hh.h % 4 = 0)
             WHEN e.item->>'type' = 'scale' THEN to_jsonb(3 + hh.h % 6)
             WHEN e.item->>'type' = 'date' THEN to_jsonb(to_char(a.starts_at AT TIME ZONE 'America/Lima', 'YYYY-MM-DD'))
           END AS value
           FROM jsonb_array_elements(coalesce(rt.fields, '[]'::jsonb)) AS e(item)
           CROSS JOIN LATERAL (SELECT abs(hashtext(a.id::text || coalesce(e.item->>'key', ''))) AS h) AS hh
         ) AS f
         WHERE f.value IS NOT NULL
       ), '{}'::jsonb),
       rt.require_consent, CASE WHEN rt.require_consent THEN a.completed_at END,
       coalesce(rt.is_confidential, false), 'signed', a.completed_at, p.user_id, a.completed_at + interval '24 hours', p.user_id,
       a.completed_at, a.completed_at
FROM appointments a
JOIN tenants t ON t.id = a.tenant_id
LEFT JOIN tenant_settings ts ON ts.tenant_id = t.id
JOIN services s ON s.id = a.service_id
JOIN professionals p ON p.id = a.professional_id
JOIN LATERAL (
  SELECT r.* FROM record_template_services x JOIN record_templates r ON r.id = x.record_template_id
  WHERE x.service_id = a.service_id AND r.status = 'active'
  ORDER BY r.is_default DESC, r.created_at LIMIT 1
) AS rt ON true
WHERE a.status = 'completed'
  AND a.completed_at IS NOT NULL
  AND a.created_by IS NULL
  AND (
    coalesce(
      (ts.rules->>'records.require_on_complete')::boolean,
      (t.business_profile->'default_rules'->>'records.require_on_complete')::boolean,
      false
    )
    OR s.requires_record
  )
ON CONFLICT DO NOTHING;

COMMIT;
