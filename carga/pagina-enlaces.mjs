import { createRequire } from 'node:module';

const require = createRequire(new URL('../e2e/package.json', import.meta.url));
const { chromium, devices } = require('@playwright/test');

const BASE = (process.env.BASE_URL || 'http://localhost:3061').replace(/\/+$/, '');
const SLUG = process.env.SLUG || 'bella-aura';
const TIMES = Number(process.env.VECES || 5);
const LIMIT = Number(process.env.LIMITE_MS || 1000);

const browser = await chromium.launch();
const results = [];

for (let i = 0; i < TIMES; i++) {
  const context = await browser.newContext({ ...devices['Pixel 7'] });
  const page = await context.newPage();
  const start = Date.now();
  await page.goto(`${BASE}/enlace/${SLUG}`, { waitUntil: 'commit' });
  await page.locator('[data-link-page] h1').waitFor({ state: 'visible', timeout: 30000 });
  const visible = Date.now() - start;
  const metrics = await page.evaluate(() => new Promise((resolve) => {
    let lcp = 0;
    new PerformanceObserver((list) => { for (const e of list.getEntries()) lcp = e.startTime; }).observe({ type: 'largest-contentful-paint', buffered: true });
    const nav = performance.getEntriesByType('navigation')[0];
    const fcp = performance.getEntriesByName('first-contentful-paint')[0];
    setTimeout(() => resolve({ ttfb: Math.round(nav.responseStart), fcp: Math.round(fcp?.startTime ?? 0), lcp: Math.round(lcp) }), 300);
  }));
  const inHtml = (await (await fetch(`${BASE}/enlace/${SLUG}`)).text()).includes('data-link-page');
  results.push({ vuelta: i + 1, visible_ms: visible, ...metrics, contenido_en_html: inHtml });
  await context.close();
}

await browser.close();
console.table(results);
const tail = results.slice(1);
const worst = Math.max(...tail.map((r) => Math.max(r.visible_ms, r.lcp)));
console.log(JSON.stringify({ base: BASE, limite_ms: LIMIT, peor_sin_la_primera_ms: worst, cumple: worst < LIMIT, resultados: results }));
process.exit(worst < LIMIT ? 0 : 1);
