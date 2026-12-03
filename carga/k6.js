import http from 'k6/http';
import { check, fail } from 'k6';
import { Counter, Trend } from 'k6/metrics';

const BASE = (__ENV.BASE_URL || 'http://localhost:3061').replace(/\/+$/, '');
const API = (__ENV.BASE_API_URL || `${BASE}/api`).replace(/\/+$/, '');
const SLUG = __ENV.SLUG || 'bella-aura';
const EMAIL = __ENV.CARGA_EMAIL || '';
const PASSWORD = __ENV.CARGA_PASSWORD || '';
const RATE_PUBLIC = Number(__ENV.RATE_PUBLIC || 1);
const RATE_STAFF = Number(__ENV.RATE_STAFF || 5);
const RATE_SALES = Number(__ENV.RATE_SALES || 1);
const DURATION = __ENV.DURATION || '1m';

const limitados = new Counter('respuestas_429');
const enlaces = new Trend('pagina_enlaces', true);

export const options = {
  scenarios: {
    reserva_publica: { executor: 'constant-arrival-rate', exec: 'reservaPublica', rate: RATE_PUBLIC, timeUnit: '1s', duration: DURATION, preAllocatedVUs: 5, maxVUs: 20 },
    pagina_enlaces: { executor: 'constant-arrival-rate', exec: 'paginaEnlaces', rate: RATE_PUBLIC, timeUnit: '1s', duration: DURATION, preAllocatedVUs: 5, maxVUs: 20 },
    ...(EMAIL ? {
      agenda: { executor: 'constant-arrival-rate', exec: 'agenda', rate: RATE_STAFF, timeUnit: '1s', duration: DURATION, preAllocatedVUs: 10, maxVUs: 40 },
      cobro: { executor: 'constant-arrival-rate', exec: 'cobro', rate: RATE_SALES, timeUnit: '1s', duration: DURATION, preAllocatedVUs: 5, maxVUs: 20 },
    } : {}),
  },
  thresholds: {
    'http_req_duration{escenario:reserva_publica}': ['p(95)<800'],
    'http_req_duration{escenario:agenda}': ['p(95)<800'],
    'http_req_duration{escenario:cobro}': ['p(95)<1500'],
    'http_req_duration{escenario:pagina_enlaces}': ['p(95)<1000'],
    'checks': ['rate>0.98'],
  },
};

const json = { headers: { Accept: 'application/json', 'Content-Type': 'application/json' } };

function day(offset) {
  const d = new Date(Date.now() + offset * 86400000);
  return d.toISOString().slice(0, 10);
}

function ok(res, label) {
  if (res.status === 429) {
    limitados.add(1);
    return true;
  }
  return check(res, { [label]: (r) => r.status >= 200 && r.status < 300 });
}

export function setup() {
  const page = http.get(`${API}/public/booking/${SLUG}`, json);
  if (page.status !== 200) fail(`La página pública de ${SLUG} no responde (${page.status}).`);
  const info = page.json();
  const catalog = http.get(`${API}/public/booking/${SLUG}/catalog`, json).json();
  const services = (catalog.services || catalog.items || []).filter((s) => s.id);
  const branch = (info.branches || [])[0];
  const out = { serviceId: services.length ? services[0].id : null, branchId: branch ? branch.id : null, token: null };

  if (EMAIL) {
    const login = http.post(`${API}/login`, JSON.stringify({ email: EMAIL, password: PASSWORD }), json);
    if (login.status !== 200) fail('No se pudo entrar con la cuenta de carga.');
    out.token = login.json('access_token');
    const auth = { headers: { ...json.headers, Authorization: `Bearer ${out.token}` } };
    const cash = http.get(`${API}/cash`, auth).json();
    const register = (cash.registers || []).find((r) => r.status === 'active' && (!out.branchId || r.branch_id === out.branchId)) || (cash.registers || [])[0];
    if (register && !register.session) http.post(`${API}/cash/registers/${register.id}/open`, JSON.stringify({ opening_amount: 100 }), auth);
    if (register) out.branchId = register.branch_id;
  }

  return out;
}

export function reservaPublica(data) {
  const res = http.get(`${API}/public/booking/${SLUG}/availability?service_id=${data.serviceId}&branch_id=${data.branchId}&date=${day(1 + Math.floor(Math.random() * 6))}`, { ...json, tags: { escenario: 'reserva_publica' } });
  ok(res, 'disponibilidad pública');
}

export function paginaEnlaces() {
  const res = http.get(`${BASE}/enlace/${SLUG}`, { tags: { escenario: 'pagina_enlaces' } });
  enlaces.add(res.timings.duration);
  ok(res, 'página de enlaces');
}

export function agenda(data) {
  const auth = { headers: { ...json.headers, Authorization: `Bearer ${data.token}` }, tags: { escenario: 'agenda' } };
  const res = http.get(`${API}/appointments?from=${day(0)}&to=${day(6)}&branch_id=${data.branchId}`, auth);
  ok(res, 'agenda de la semana');
}

export function cobro(data) {
  const auth = { headers: { ...json.headers, Authorization: `Bearer ${data.token}` }, tags: { escenario: 'cobro' } };
  const sale = http.post(`${API}/pos/sales`, JSON.stringify({ branch_id: data.branchId, items: [{ type: 'service', id: data.serviceId }] }), auth);
  if (!ok(sale, 'venta creada') || sale.status !== 201) return;
  const s = sale.json('sale');
  const paid = http.post(`${API}/sales/${s.id}/pay`, JSON.stringify({ method: 'cash', amount: s.total, received: s.total }), auth);
  ok(paid, 'venta cobrada');
}
