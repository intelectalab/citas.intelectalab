const BASE = (process.env.BASE_URL || 'http://localhost:3061').replace(/\/+$/, '');
const API = (process.env.BASE_API_URL || `${BASE}/api`).replace(/\/+$/, '');
const SLUG = process.env.SLUG || 'bella-aura';
const EMAIL = process.env.CARGA_EMAIL || '';
const PASSWORD = process.env.CARGA_PASSWORD || '';
const SECONDS = Number(process.env.SEGUNDOS || 20);
const CONCURRENCY = Number(process.env.CONCURRENCIA || 4);

const json = { Accept: 'application/json', 'Content-Type': 'application/json' };
const day = (offset) => new Date(Date.now() + offset * 86400000).toISOString().slice(0, 10);

async function call(url, options = {}) {
  const start = performance.now();
  const res = await fetch(url, options);
  const body = await res.text();
  return { status: res.status, ms: performance.now() - start, body };
}

async function setup() {
  const page = JSON.parse((await call(`${API}/public/booking/${SLUG}`, { headers: json })).body);
  const catalog = JSON.parse((await call(`${API}/public/booking/${SLUG}/catalog`, { headers: json })).body);
  const services = (catalog.services || catalog.items || []).filter((s) => s.id);
  const out = { serviceId: services[0]?.id, branchId: page.branches?.[0]?.id, token: null };

  if (EMAIL) {
    const login = await call(`${API}/login`, { method: 'POST', headers: json, body: JSON.stringify({ email: EMAIL, password: PASSWORD }) });
    if (login.status !== 200) throw new Error(`No se pudo entrar con la cuenta de carga (${login.status}).`);
    out.token = JSON.parse(login.body).access_token;
    const auth = { ...json, Authorization: `Bearer ${out.token}` };
    const cash = JSON.parse((await call(`${API}/cash`, { headers: auth })).body);
    const register = (cash.registers || []).find((r) => r.status === 'active') || (cash.registers || [])[0];
    if (register && !register.session) await call(`${API}/cash/registers/${register.id}/open`, { method: 'POST', headers: auth, body: JSON.stringify({ opening_amount: 100 }) });
    if (register) out.branchId = register.branch_id;
    const prices = JSON.parse((await call(`${API}/services?per_page=50`, { headers: auth })).body);
    const list = prices.data || prices.services || prices || [];
    const priced = Array.isArray(list) ? list.find((s) => Number(s.price) > 0 && s.kind !== 'group') : null;
    if (priced) out.saleServiceId = priced.id;
  }

  return out;
}

const scenarios = {
  reserva_publica: (d) => call(`${API}/public/booking/${SLUG}/availability?service_id=${d.serviceId}&branch_id=${d.branchId}&date=${day(1 + Math.floor(Math.random() * 6))}`, { headers: json }),
  pagina_enlaces: () => call(`${BASE}/enlace/${SLUG}`),
  agenda: (d) => call(`${API}/appointments?from=${day(0)}&to=${day(6)}&branch_id=${d.branchId}`, { headers: { ...json, Authorization: `Bearer ${d.token}` } }),
  cobro: async (d) => {
    const auth = { ...json, Authorization: `Bearer ${d.token}` };
    const sale = await call(`${API}/pos/sales`, { method: 'POST', headers: auth, body: JSON.stringify({ branch_id: d.branchId, items: [{ type: 'service', id: d.saleServiceId || d.serviceId }] }) });
    if (sale.status !== 201) return sale;
    const s = JSON.parse(sale.body).sale;
    const paid = await call(`${API}/sales/${s.id}/pay`, { method: 'POST', headers: auth, body: JSON.stringify({ method: 'cash', amount: s.total, received: s.total }) });
    return { status: paid.status, ms: sale.ms + paid.ms, body: paid.body };
  },
};

function pct(sorted, p) {
  return sorted.length ? sorted[Math.min(sorted.length - 1, Math.ceil((p / 100) * sorted.length) - 1)] : 0;
}

async function run(name, fn, data) {
  const times = [];
  let errors = 0;
  let firstError = '';
  const until = Date.now() + SECONDS * 1000;
  const worker = async () => {
    while (Date.now() < until) {
      try {
        const r = await fn(data);
        times.push(r.ms);
        if (r.status >= 400) { errors++; firstError ||= `${r.status} ${r.body.slice(0, 160)}`; }
      } catch (e) {
        errors++;
        firstError ||= String(e.message);
      }
    }
  };
  await Promise.all(Array.from({ length: CONCURRENCY }, worker));
  times.sort((a, b) => a - b);

  return { escenario: name, peticiones: times.length, por_segundo: +(times.length / SECONDS).toFixed(1), p50_ms: Math.round(pct(times, 50)), p95_ms: Math.round(pct(times, 95)), max_ms: Math.round(times.at(-1) || 0), errores: errors, primer_error: firstError || undefined };
}

const data = await setup();
const chosen = (process.env.ESCENARIOS || Object.keys(scenarios).join(',')).split(',').filter((s) => scenarios[s] && (EMAIL || !['agenda', 'cobro'].includes(s)));
const results = [];
for (const name of chosen) results.push(await run(name, scenarios[name], data));
console.table(results);
console.log(JSON.stringify({ fecha: new Date().toISOString(), base: BASE, segundos: SECONDS, concurrencia: CONCURRENCY, resultados: results }));
