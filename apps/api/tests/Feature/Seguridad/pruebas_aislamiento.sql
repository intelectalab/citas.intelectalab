-- debe pasar
SET app.bypass = 'off';

-- debe pasar
SET app.tenant_id = '{A}';

-- debe pasar
INSERT INTO appointments (tenant_id, code, customer_id, service_id, professional_id, branch_id, starts_at, ends_at)
VALUES (app_tenant_id(), 'C-1', '{customer}', '{service}', '{professional}', '{branch}', '{day} 10:00-05', '{day} 10:30-05');

-- debe fallar
INSERT INTO appointments (tenant_id, code, customer_id, service_id, professional_id, branch_id, starts_at, ends_at)
VALUES (app_tenant_id(), 'C-2', '{customer}', '{service}', '{professional}', '{branch}', '{day} 10:15-05', '{day} 10:45-05');

-- debe pasar
INSERT INTO appointments (tenant_id, code, customer_id, service_id, professional_id, branch_id, starts_at, ends_at)
VALUES (app_tenant_id(), 'C-3', '{customer}', '{service}', '{professional}', '{branch}', '{day} 10:30-05', '{day} 11:00-05');

-- debe fallar
UPDATE appointments SET status = 'rescheduled' WHERE code = 'C-1' AND tenant_id = '{A}';

-- debe pasar
UPDATE appointments SET status = 'cancelled' WHERE code = 'C-1' AND tenant_id = '{A}';

-- debe pasar
INSERT INTO appointments (tenant_id, code, customer_id, service_id, professional_id, branch_id, starts_at, ends_at)
VALUES (app_tenant_id(), 'C-4', '{customer}', '{service}', '{professional}', '{branch}', '{day} 10:00-05', '{day} 10:30-05');

-- debe pasar
INSERT INTO audit_events (tenant_id, action) VALUES (app_tenant_id(), 'x');

-- debe fallar
UPDATE audit_events SET action = 'y' WHERE tenant_id = '{A}' AND action = 'x';

-- debe contar 3
SELECT count(*) FROM appointments;

-- debe pasar
SET app.tenant_id = '{B}';

-- debe contar 0
SELECT count(*) FROM appointments;

-- debe contar 0
SELECT count(*) FROM customers WHERE tenant_id = '{A}';

-- debe fallar
INSERT INTO customers (tenant_id, code, first_name, last_name) VALUES ('{A}', 'CLI-INTRUSO', 'Intruso', 'Ajeno');

-- debe contar 0
WITH cambiadas AS (UPDATE appointments SET status = 'cancelled' WHERE tenant_id = '{A}' RETURNING 1) SELECT count(*) FROM cambiadas;

-- debe pasar
RESET app.tenant_id;

-- debe contar 0
SELECT count(*) FROM customers;

-- debe contar 0
SELECT count(*) FROM appointments;

-- debe fallar
INSERT INTO customers (tenant_id, code, first_name, last_name) VALUES ('{A}', 'CLI-SINEMPRESA', 'Sin', 'Empresa');
