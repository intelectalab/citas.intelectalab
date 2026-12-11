BEGIN;
SET client_encoding = 'UTF8';

UPDATE customers AS c
SET biological_sex = v.sex,
    district = coalesce(c.district, (ARRAY['Miraflores', 'San Isidro', 'Surco', 'Jesús María', 'Lince', 'San Miguel', 'Los Olivos', 'Barranco', 'San Borja', 'Pueblo Libre'])[1 + abs(hashtext(c.email)) % 10]),
    department = coalesce(c.department, 'Lima')
FROM (VALUES
  ('Juliana', 'F'), ('Marco', 'M'), ('Daniela', 'F'), ('Héctor', 'M'), ('Camila', 'F'), ('Rodrigo', 'M'), ('Natalia', 'F'),
  ('Esteban', 'M'), ('Gloria', 'F'), ('Iván', 'M'), ('Patricia', 'F'), ('Sergio', 'M'), ('Elena', 'F'), ('Raúl', 'M'),
  ('Mónica', 'F'), ('Julio', 'M'), ('Rosa', 'F'), ('Alberto', 'M'), ('Fiorella', 'F'), ('Óscar', 'M'), ('Andrea', 'F'),
  ('Mariana', 'F'), ('Lucero', 'F'), ('Gabriela', 'F'), ('Bruno', 'M'), ('Martín', 'M'), ('Joaquín', 'M'), ('Renzo', 'M'),
  ('Verónica', 'F'), ('Pamela', 'F'), ('Claudia', 'F'), ('Jimena', 'F'), ('Valentina', 'F'), ('Diego', 'M'), ('Lorena', 'F'),
  ('Tomás', 'M'), ('Milagros', 'F'), ('Gustavo', 'M'), ('Karen', 'F'), ('Rafael', 'M')
) AS v(first_name, sex)
WHERE c.first_name = v.first_name
  AND c.email LIKE '%@example.com'
  AND c.biological_sex IS NULL
  AND c.deleted_at IS NULL;

INSERT INTO professional_schedules (tenant_id, professional_id, branch_id, weekday, starts_local, ends_local)
SELECT p.tenant_id, p.id, b.id, 6, '09:00'::time, '13:00'::time
FROM (VALUES
  ('40eebc99-9c0b-4ef8-bb6d-6bb9bd380a01', 'b0eebc99-9c0b-4ef8-bb6d-6bb9bd380c11'),
  ('40eebc99-9c0b-4ef8-bb6d-6bb9bd380b21', 'b0eebc99-9c0b-4ef8-bb6d-6bb9bd380c21')
) AS v(professional_id, branch_id)
JOIN professionals p ON p.id = v.professional_id::uuid
JOIN branches b ON b.id = v.branch_id::uuid AND b.tenant_id = p.tenant_id AND b.status = 'active'
WHERE EXISTS (SELECT 1 FROM branch_hours h WHERE h.branch_id = b.id AND h.weekday = 6 AND h.opens_local <= '09:00' AND h.closes_local >= '13:00')
  AND NOT EXISTS (SELECT 1 FROM professional_schedules s WHERE s.professional_id = p.id AND s.branch_id = b.id)
  AND NOT EXISTS (SELECT 1 FROM professional_schedules s WHERE s.professional_id = p.id AND s.weekday = 6);

UPDATE customers AS c SET home_branch_id = m.branch_id
FROM (
  SELECT DISTINCT ON (a.customer_id) a.customer_id, a.branch_id
  FROM appointments a
  JOIN branches b ON b.id = a.branch_id AND b.status = 'active'
  GROUP BY a.customer_id, a.branch_id
  ORDER BY a.customer_id, count(*) DESC, a.branch_id
) AS m
WHERE m.customer_id = c.id
  AND c.home_branch_id IS NULL
  AND c.email LIKE '%@example.com'
  AND c.deleted_at IS NULL
  AND (SELECT count(*) FROM branches x WHERE x.tenant_id = c.tenant_id AND x.status = 'active') > 1;

COMMIT;
