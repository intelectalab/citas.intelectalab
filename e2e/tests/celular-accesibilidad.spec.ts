import { test, expect, type APIRequestContext, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { mkdirSync, writeFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';
import { API, acceptPrivacyIfAsked, apiToken, data, login as signIn, type Who } from './support';

const OUT = process.env.E2E_OUT ? pathToFileURL(`${process.env.E2E_OUT}/`) : new URL('../.cache/', import.meta.url);

async function login(page: Page, who: Who) {
  await page.goto('about:blank');
  for (let attempt = 0; attempt < 3; attempt++) {
    try {
      await signIn(page, who);
      return;
    } catch (error) {
      if (attempt === 2) throw error;
      await page.waitForTimeout(2000);
    }
  }
}

const TENANT_ROUTES = [
  '/home', '/agenda', '/appointments', '/attention-times', '/audit', '/automations', '/blocks', '/branches', '/campaigns', '/cash', '/classes',
  '/commissions', '/commissions/rules', '/companies', '/complaints', '/coupons', '/customers', '/help', '/inventory', '/inventory/kardex',
  '/inventory/purchases', '/inventory/transfers', '/invoices', '/loyalty', '/loyalty/gift-cards', '/loyalty/points', '/memberships', '/messages',
  '/messages/assistant', '/messages/whatsapp', '/news', '/notifications', '/packages', '/payments', '/payments/vouchers', '/personalization', '/pos',
  '/products', '/professionals', '/quotes', '/recalls', '/records', '/records/templates', '/reports', '/rooms', '/sales', '/schedules', '/services',
  '/settings', '/settings/reglas', '/support', '/surveys', '/users', '/waitlist', '/walkin', '/account',
];

const DETAILS: [string, string][] = [
  ['/professionals', '/professionals'], ['/products', '/products'], ['/branches', '/branches'], ['/campaigns', '/campaigns'],
  ['/packages', '/package-plans'], ['/memberships', '/membership-plans'], ['/classes', '/classes'], ['/surveys', '/surveys'], ['/users', '/users'],
];

const PLATFORM_ROUTES = [
  '/admin/tenants', '/admin/announcements', '/admin/audit', '/admin/blog', '/admin/business-types', '/admin/cobros', '/admin/complaints',
  '/admin/configuration', '/admin/contacts', '/admin/errors', '/admin/funnel', '/admin/health', '/admin/help', '/admin/personalization',
  '/admin/plan-coupons', '/admin/plans', '/admin/referrals', '/admin/reports', '/admin/site', '/admin/support',
];

const PUBLIC_ROUTES = ['/', '/login', '/register', '/recuperar', '/precios', '/rubros', '/blog', '/reclamaciones', '/legal/terminos'];

type Row = { who: string; route: string; status: string; scroll: number; sticking: string[]; small: number };

const measure = (page: Page) => page.evaluate(() => {
  const width = window.innerWidth;
  const scroll = Math.max(document.documentElement.scrollWidth, document.body.scrollWidth) - width;
  const describe = (el: Element) => {
    const id = el.id ? `#${el.id}` : '';
    const data = Array.from(el.attributes).find((a) => a.name.startsWith('data-'));
    const cls = typeof el.className === 'string' ? `.${el.className.trim().split(/\s+/).slice(0, 4).join('.')}` : '';
    return `${el.tagName.toLowerCase()}${id}${data ? `[${data.name}]` : ''}${cls} (${Math.round(el.getBoundingClientRect().right)}px)`;
  };
  const clippedOrFixed = (el: Element) => {
    let node: Element | null = el;
    while (node && node !== document.body) {
      const style = getComputedStyle(node);
      if (style.position === 'fixed') return true;
      if (node !== el && ['auto', 'scroll', 'hidden', 'clip'].includes(style.overflowX) && node.getBoundingClientRect().right <= width + 1) return true;
      node = node.parentElement;
    }
    return false;
  };
  const sticking: string[] = [];
  for (const el of Array.from(document.querySelectorAll('body *'))) {
    const rect = el.getBoundingClientRect();
    if (rect.width === 0 || rect.height === 0 || rect.right <= width + 1) continue;
    if (clippedOrFixed(el)) continue;
    if (el.parentElement && sticking.some((s) => s.startsWith(el.parentElement!.tagName.toLowerCase()))) continue;
    sticking.push(describe(el));
    if (sticking.length >= 6) break;
  }
  const small = Array.from(document.querySelectorAll('button, a[href], [role="button"], [role="combobox"], input[type="checkbox"], input[type="radio"]'))
    .filter((el) => {
      const rect = el.getBoundingClientRect();
      return rect.width > 0 && rect.height > 0 && (rect.width < 24 || rect.height < 24);
    }).length;
  return { scroll, sticking, small };
});

async function sweep(page: Page, who: string, routes: string[], rows: Row[]) {
  for (const route of routes) {
    let status = 'ok';
    try {
      const response = await page.goto(route, { waitUntil: 'load' });
      if (response && response.status() >= 400) status = `HTTP ${response.status()}`;
      await page.waitForTimeout(1200);
    } catch (error) {
      status = `error: ${(error as Error).message.split('\n')[0]}`;
    }
    const result = await measure(page).catch(() => ({ scroll: -1, sticking: [], small: 0 }));
    rows.push({ who, route, status, ...result });
    mkdirSync(OUT, { recursive: true });
    writeFileSync(new URL('celular-375.json', OUT), JSON.stringify(rows, null, 2));
  }
}

async function firstId(request: APIRequestContext, token: string, path: string): Promise<string | null> {
  const response = await request.get(`${API}${path}`, { headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' } }).catch(() => null);
  if (!response || !response.ok()) return null;
  const body = await response.json().catch(() => null);
  const list = Array.isArray(body) ? body : Array.isArray(body?.data) ? body.data : Array.isArray(body?.data?.data) ? body.data.data : null;
  const id = list?.[0]?.id;
  return id ? String(id) : null;
}

test.describe('Celular a 375 px', () => {
  test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

  test('ninguna pantalla se desborda a lo ancho', async ({ page, request }, info) => {
    test.skip(info.project.name !== 'celular', 'Se corre una sola vez, en el proyecto de celular.');
    test.setTimeout(30 * 60_000);
    const rows: Row[] = [];

    await sweep(page, 'público', PUBLIC_ROUTES, rows);
    await sweep(page, 'público', [`/reservar/${data.tenant.slug}`], rows);

    await login(page, 'owner');
    const token = await apiToken(request, 'owner');
    const details: string[] = [`/customers/${data.customer_id}`];
    for (const [route, path] of DETAILS) {
      const id = await firstId(request, token, path);
      if (id) details.push(`${route}/${id}`);
    }
    await sweep(page, 'empresa', [...TENANT_ROUTES, ...details], rows);

    await page.context().clearCookies();
    await page.evaluate(() => localStorage.clear());
    await login(page, 'customer');
    await acceptPrivacyIfAsked(page, data.customer.first_name);
    await sweep(page, 'cliente', ['/portal'], rows);

    await page.evaluate(() => localStorage.clear());
    await login(page, 'platform');
    await sweep(page, 'plataforma', PLATFORM_ROUTES, rows);

    mkdirSync(OUT, { recursive: true });
    writeFileSync(new URL('celular-375.json', OUT), JSON.stringify(rows, null, 2));
    const overflowing = rows.filter((r) => r.scroll > 1);
    console.log(`Pantallas revisadas: ${rows.length}; con desborde: ${overflowing.length}`);
    for (const r of overflowing) console.log(`  ${r.who} ${r.route}: +${r.scroll}px ${r.sticking.join(' | ')}`);
    expect.soft(overflowing.map((r) => `${r.route} +${r.scroll}px`)).toEqual([]);
  });
});

const MAIN: { who: Who | null; route: () => string; name: string }[] = [
  { who: null, route: () => '/login', name: 'Ingreso' },
  { who: null, route: () => `/reservar/${data.tenant.slug}`, name: 'Reserva pública' },
  { who: 'owner', route: () => '/agenda', name: 'Agenda' },
  { who: 'owner', route: () => '/pos', name: 'Punto de venta' },
  { who: 'owner', route: () => '/customers', name: 'Clientes' },
  { who: 'owner', route: () => `/customers/${data.customer_id}`, name: 'Ficha del cliente' },
  { who: 'customer', route: () => '/portal', name: 'Portal del cliente' },
];

async function scan(page: Page, screen: string, route: string) {
  const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();

  return {
    screen,
    route,
    violations: result.violations.map((v) => ({ id: v.id, impact: v.impact, help: v.help, nodes: v.nodes.slice(0, 8).map((n) => `${n.target.join(' ')} :: ${n.html.slice(0, 140)} :: ${(n.failureSummary ?? '').replace(/\s+/g, ' ').slice(0, 160)}`) })),
  };
}

test('Accesibilidad: sin fallas graves en las pantallas principales', async ({ page }, info) => {
  test.setTimeout(10 * 60_000);
  const report: { screen: string; route: string; violations: { id: string; impact: string | null | undefined; help: string; nodes: string[] }[] }[] = [];
  let current: Who | null = null;

  for (const item of MAIN) {
    if (item.who && item.who !== current) {
      await page.evaluate(() => localStorage.clear()).catch(() => {});
      await login(page, item.who);
      current = item.who;
    }
    await page.goto(item.route(), { waitUntil: 'load' });
    await page.waitForLoadState('networkidle').catch(() => {});
    await page.waitForTimeout(1500);

    if (item.who === 'customer' && (await page.locator('[data-privacy-forced]').isVisible())) {
      report.push(await scan(page, 'Política de privacidad del portal', item.route()));
      await acceptPrivacyIfAsked(page, data.customer.first_name);
      await page.waitForTimeout(1500);
    }

    report.push(await scan(page, item.name, item.route()));
  }

  mkdirSync(OUT, { recursive: true });
  writeFileSync(new URL(`axe-${info.project.name}.json`, OUT), JSON.stringify(report, null, 2));
  const serious = report.flatMap((r) => r.violations.filter((v) => v.impact === 'critical' || v.impact === 'serious').map((v) => `${r.screen}: ${v.id} (${v.nodes.length})`));
  for (const r of report) console.log(`${r.screen}: ${r.violations.map((v) => `${v.id}[${v.impact}]`).join(', ') || 'sin fallas'}`);
  expect.soft(serious).toEqual([]);
});
