import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const { get, post, put, del, state } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), del: vi.fn(), state: { path: '/home', admin: true } }));
vi.mock('@/lib/axios', () => ({ api: { get, post, put, delete: del }, default: { get, post, put, delete: del } }));
vi.mock('next/navigation', () => ({ useRouter: () => ({ replace: vi.fn(), push: vi.fn() }), usePathname: () => state.path, useSearchParams: () => new URLSearchParams(), useParams: () => ({ id: 't1' }) }));
vi.mock('@/hooks/useAuth', () => ({
  useAuth: () => ({
    user: { id: 'u1', first_name: 'Ana', last_name: 'Ruiz', role_name: null, roles: [], is_saas_admin: state.admin, is_saas_support: !state.admin, tenant: null, platform_pending: { transfers: 1 } },
    can: () => true, hasModule: () => true, hasFeature: () => true, loading: false, refetchUser: vi.fn(),
  }),
}));

import PlatformHome from '@/features/platform/home/PlatformHome';
import Sidebar from '@/app/components/layout/Sidebar';
import TenantsTable from '@/features/tenants/components/TenantsTable';
import CourtesyDrawer from '@/features/tenants/components/CourtesyDrawer';
import StandingCard from '@/features/tenants/components/StandingCard';
import PlanAddons from '@/features/billing/components/PlanAddons';
import PlatformMarginPanel, { mergeTenants } from '@/features/wallet/components/PlatformMarginPanel';
import ConsoleReports from '@/features/platform/reports/ConsoleReports';

const q = (selector: string) => document.querySelector(selector) as HTMLElement;
const all = (selector: string) => [...document.querySelectorAll(selector)] as HTMLElement[];

const queue = (total: number, items: object[] = []) => ({ total, items });
const card = (id: string, extra: object = {}) => ({ id, name: `Negocio ${id}`, business_type: 'Barbería', plan: 'Esencial', monthly: '149.00', currency: 'PEN', reason: 'Entra y agenda con normalidad', tone: 'ok', photo: null, ...extra });
const home = {
  now: '2026-12-27T10:00', currency: 'PEN', headline: 'Tienes 2 conversaciones sin responder y 1 pago vencido.',
  revenue: { monthly: '1500.00', yearly: '18000.00', others: [], paying: 9, months: [{ month: '2026-10', value: '900.00' }, { month: '2026-11', value: '1200.00' }, { month: '2026-12', value: '1500.00' }] },
  counts: { trial: 2, due: 1, due_amount: '59.00', closing: 3, closing_amount: '450.00', email_margin: '110.07' },
  reviews: 1,
  reply: queue(2, [{ id: 'c1', kind: 'conversation', title: 'Luis Rojas', detail: 'WhatsApp: Hola', photo: null, href: '/admin/inbox/c1', since: null }]),
  sell: queue(0),
  recover: queue(1, [{ id: 't1', kind: 'collect', title: 'Uñas Coral', detail: 'Plan Individual vencido hace 3 días', photo: null, href: '/admin/tenants/t1' }]),
  funnel: [{ step: 'visits', label: 'Visitaron la web', count: 200, percent: null }, { step: 'leads', label: 'Dejaron sus datos', count: 20, percent: 10 }, { step: 'trials', label: 'Empezaron la prueba', count: 5, percent: 25 }, { step: 'paid', label: 'Pagaron', count: 1, percent: 20 }],
  tenants: { limit: 24, totals: { all: 30, risk: 1, owes: 0, trial: 1 }, items: { all: [card('a'), card('b', { reason: 'No entra hace 17 días', tone: 'risk' })], risk: [card('b', { reason: 'No entra hace 17 días', tone: 'risk' })], owes: [], trial: [card('c')] } },
};
const draft = { id: 't1', name: 'Uñas Coral', kind: 'collect', owner: 'Rosa Lazo', email: 'rosa@ejemplo.test', phone: '999888777', dial: '51999888777', reason: 'Tiene un pago vencido', link: 'https://ejemplo.test/companies?tab=plan', text: 'Hola, Rosa. Falta pagar tu plan.' };

const money = { sent: 0, charged: '0', cost: '0', margin_net: '0', included: 0, included_cost: '0' };
const margin = {
  ...money, sent: 1850, charged: '37.0000', cost: '7.4000', margin_net: '23.9559', included: 100, included_cost: '0.4000',
  from: '2026-12-01', to: '2026-12-27', currency: 'PEN', tax_rate: 18, enabled: true, liability: '50.00',
  by_tenant: [{ ...money, id: 't1', name: 'Clínica Sonríe', sent: 950, charged: '19.0000', cost: '3.8000', margin_net: '12.3017', included: 100, included_cost: '0.4000' }, { ...money, id: 't2', name: 'Pie Sano', sent: 900, charged: '18.0000', cost: '3.6000', margin_net: '11.6542' }],
  by_month: [], whatsapp: { sent: 200, approx_cost: '29.3800', by_tenant: [{ id: 't2', name: 'Pie Sano', sent: 200, marketing: 100, approx_cost: '29.3800' }] },
  addon: { name: 'Campañas y automatizaciones', price: '39.00', currency: 'PEN', monthly: '39.00', joined: 1, left: 0, min_inactive: 50, items: [], offer: [{ id: 't9', name: 'Tinta Norte', inactive: 80 }] },
};

const choice = [{ value: 'x', label: 'Equis' }];
const options = {
  groups: [{ value: 'month', label: 'Por mes', title: 'Mes', time: true }, { value: 'plan', label: 'Por plan', title: 'Plan', time: false }],
  metrics: [{ key: 'revenue', label: 'Ingresos', type: 'money', better: 'up', hint: '' }, { key: 'payments', label: 'Pagos', type: 'count', better: 'up', hint: '' }],
  periods: [{ value: '365', label: 'Últimos 12 meses' }, { value: 'custom', label: 'Otras fechas' }],
  presets: [{ key: 'by_month', label: 'Ingresos por mes', group: 'month', metrics: ['revenue', 'payments'], period: '365' }, { key: 'by_plan', label: 'Ingresos por plan', group: 'plan', metrics: ['revenue', 'payments'], period: '365' }],
  filters: { plan: choice, business_type: choice, channel: choice, payment: choice }, currency: 'PEN',
};
const answer = (query: Record<string, unknown>) => ({
  query, rows: [{ key: '2026-12', label: 'Diciembre 2026', values: { revenue: '300.00', payments: '2' } }], totals: { revenue: '300.00', payments: '2' }, previous: { revenue: '150.00', payments: '1' },
  count: 1, page: 1, per_page: 50, chart: [{ key: '2026-12', label: 'Diciembre 2026', value: '300.00' }], missing: {}, range: { from: '2026-01-01', to: '2026-12-27', prev_from: '2025-01-01', prev_to: '2025-12-27' }, currency: 'PEN',
});

const standing = (extra: object = {}) => ({ id: 't1', status: 'active', state_label: 'Al día', reason: 'Entra y agenda con normalidad', tone: 'ok' as const, score: 0, risk: false, owes: false, trial: false, signals: [], ...extra });
const listed = (id: string, name: string, extra: object) => ({ id, name, slug: id, status: 'active', timezone: 'America/Lima', created_at: '2026-01-01T00:00:00Z', business_type: { name: 'Barbería', short_name: 'Barbería' }, subscription: { status: 'active', plan: { name: 'Esencial' } }, billing_state: null, mrr: 149, active_users: 1, appointments_30d: 4, trial_ends_on: null, users: [], standing: standing({ id, ...extra }) });

beforeEach(() => {
  Object.assign(state, { path: '/home', admin: true });
  window.localStorage.clear();
  put.mockReset(); del.mockReset().mockResolvedValue({ data: {} });
  post.mockReset().mockImplementation((url: string, body: Record<string, unknown>) => Promise.resolve({ data: url === '/admin/reports/query' ? answer(body) : url.endsWith('/rows') ? { count: 1, total: '300.00', page: 1, more: false, items: [{ id: 'p1', tenant_id: 't1', tenant: 'Clínica Sonríe', concept: 'Plan', method: 'Tarjeta', amount: '300.00', paid_at: '2026-12-05T10:00:00Z' }] } : { id: 's1', name: body.name, shared: false, mine: true, by: null, definition: body.definition, schedule: null } }));
  get.mockReset().mockImplementation((url: string) => Promise.resolve({ data: ({
    '/admin/home': home, '/admin/menu': { transfers: 4, leads: 3, inbox: 2 }, '/admin/tenants/t1/contact': draft, '/admin/message-margin': margin,
    '/admin/reports/options': options, '/admin/reports/saved': { items: [] },
    '/tenants': [listed('t1', 'Uñas Coral', { risk: true, tone: 'risk', state_label: 'Al día', reason: 'No entra hace 17 días' }), listed('t2', 'Pie Sano', {})],
  } as Record<string, unknown>)[url] ?? {} }));
});
afterEach(cleanup);

describe('Inicio de la consola', () => {
  it('muestra ingreso, cifras con su lista y negocios; el filtro cambia las tarjetas', async () => {
    render(<PlatformHome admin />);
    await waitFor(() => expect(q('[data-platform-home="ready"]')).toBeTruthy());
    expect(q('[data-revenue-monthly]').textContent).toContain('1,500.00');
    expect(q('[data-summary="due"]').getAttribute('href')).toBe('/admin/cobros?tab=overdue');
    expect(q('[data-summary="margin"]').getAttribute('href')).toBe('/admin/messaging');
    expect(within(q('[data-queue="sell"]')).getByText('Nada pendiente')).toBeTruthy();
    expect(all('[data-card="quick"] a')).toHaveLength(4);
    expect(all('[data-tenant-card]')).toHaveLength(2);
    expect(screen.getByText('Ver todos').getAttribute('href')).toBe('/admin/tenants');
    fireEvent.click(q('[data-tenants-filter="risk"]'));
    expect(all('[data-tenant-card]')).toHaveLength(1);
    fireEvent.click(q('[data-tenants-filter="owes"]'));
    expect(screen.getByText('Ningún negocio está así ahora.')).toBeTruthy();
  });

  it('cobrar abre el texto listo y no envía nada', async () => {
    render(<PlatformHome admin />);
    fireEvent.click(await screen.findByLabelText('Cobrar a Uñas Coral'));
    const text = await screen.findByLabelText('Mensaje') as HTMLTextAreaElement;
    fireEvent.change(text, { target: { value: 'Hola & gracias' } });
    expect(q('[data-write-whatsapp]').getAttribute('href')).toBe(`https://wa.me/51999888777?text=${encodeURIComponent('Hola & gracias')}`);
    expect(post).not.toHaveBeenCalled();
  });

  it('el equipo no ve montos', async () => {
    get.mockImplementation(() => Promise.resolve({ data: { ...home, revenue: null, reviews: null, counts: { ...home.counts, due_amount: null, closing_amount: null, email_margin: null } } }));
    render(<PlatformHome admin={false} />);
    await waitFor(() => expect(q('[data-platform-home="ready"]')).toBeTruthy());
    expect(document.body.textContent).not.toContain('S/');
    expect(all('[data-summary]')).toHaveLength(3);
    expect(all('[data-card="quick"] a')).toHaveLength(1);
  });
});

describe('Menú de la consola', () => {
  const show = () => render(<Sidebar isCollapsed={false} setIsCollapsed={vi.fn()} />);

  it('Vender y Empresas abren solos, los demás cerrados, con sus números', async () => {
    show();
    expect(q('[data-console-line]').textContent).toBe('Consola de la plataforma');
    expect(all('[data-group]').map((item) => [item.dataset.group, item.getAttribute('aria-expanded')])).toEqual([['saas-growth', 'true'], ['saas-tenants', 'true'], ['saas-billing', 'false'], ['saas-content', 'false'], ['saas-system', 'false']]);
    await waitFor(() => expect(q('[data-menu-badge="platform_leads"]').textContent).toContain('3'));
    expect(q('[data-menu-badge="group-saas-billing"]').textContent).toContain('4');
  });

  it('no falta ninguna pantalla de antes', () => {
    show();
    all('[data-group][aria-expanded="false"]').forEach((title) => fireEvent.click(title));
    const links = all('nav a').map((link) => link.getAttribute('href'));
    ['tenants', 'health', 'support', 'complaints', 'marketplace', 'cobros', 'plans', 'messaging', 'plan-coupons', 'business-types', 'reports', 'funnel', 'contacts', 'referrals', 'site', 'blog', 'announcements', 'help', 'platform-users', 'audit', 'respaldos', 'errors', 'queues', 'site/home', 'site/images', 'site/colors']
      .forEach((path) => expect(links).toContain(`/admin/${path}`));
    expect(new Set(links).size).toBe(links.length);
  });
});

describe('Empresas', () => {
  it('la lista dice cómo va cada una y filtra las que están en riesgo', async () => {
    render(<TenantsTable initialFilter="risk" />);
    expect(await screen.findByText('No entra hace 17 días')).toBeTruthy();
    expect(screen.queryByText('Pie Sano')).toBeNull();
    fireEvent.click(screen.getByText('Todas las empresas'));
    expect(await screen.findByText('Pie Sano')).toBeTruthy();
  });

  it('la salud sube cuando hay menos problemas', () => {
    render(<StandingCard className="" standing={standing({ score: 35, tone: 'late', signals: [{ key: 'overdue', label: 'Pago vencido' }] })} />);
    expect(screen.getByText('65 de 100')).toBeTruthy();
    expect(q('[data-tenant-signals]').textContent).toBe('Pago vencido');
  });

  it('dar y quitar una cortesía', async () => {
    const onDone = vi.fn();
    const tenant = { id: 't1', name: 'Uñas Coral' };
    const view = render(<CourtesyDrawer tenant={tenant} module={{ key: 'marketing', name: 'Campañas', until: null }} days={30} onClose={vi.fn()} onDone={onDone} />);
    const days = await screen.findByLabelText('Cuántos días');
    fireEvent.change(days, { target: { value: '45' } });
    expect((q('[data-courtesy-give]') as HTMLButtonElement).disabled).toBe(true);
    fireEvent.change(days, { target: { value: '15' } });
    fireEvent.click(q('[data-courtesy-give]'));
    await waitFor(() => expect(post).toHaveBeenCalledWith('/admin/tenants/t1/courtesy', { module: 'marketing', days: 15, note: null }));
    await waitFor(() => expect(onDone).toHaveBeenCalled());
    view.rerender(<CourtesyDrawer tenant={tenant} module={{ key: 'pos', name: 'Caja', until: '2027-01-10' }} days={30} onClose={vi.fn()} onDone={onDone} />);
    expect(q('[data-courtesy-end]').textContent).toContain('10 de enero');
    fireEvent.click(q('[data-courtesy-remove]'));
    await waitFor(() => expect(del).toHaveBeenCalledWith('/admin/tenants/t1/courtesy/pos'));
  });

  it('el negocio ve su cortesía y hasta cuándo', () => {
    render(<PlanAddons onDone={vi.fn()} info={{ mine: [], available: [], billing_cycle: 'monthly', total: 0, courtesies: [{ module: 'marketing', name: 'Campañas', ends_on: '2027-01-26' }] } as never} />);
    expect(q('[data-addon-courtesy="marketing"]').textContent).toContain('No se cobra');
  });
});

describe('Mensajería y ganancia', () => {
  it('une correos y WhatsApp por negocio sin sumar WhatsApp a la ganancia', async () => {
    const rows = mergeTenants(margin as never);
    expect(rows.map((row) => [row.name, row.whatsapp, row.margin])).toEqual([['Clínica Sonríe', 0, '12.3017'], ['Pie Sano', 200, '11.6542']]);
    render(<PlatformMarginPanel />);
    await waitFor(() => expect(q('[data-margin="margin"]').textContent).toContain('23.96'));
    expect(q('[data-margin="charged"]').textContent).toContain('37.00');
    expect(q('[data-margin-whatsapp]').textContent).toContain('ni es ganancia tuya');
    expect(q('[data-margin-offer]').textContent).toContain('Tinta Norte');
  });
});

describe('Reportes de la consola', () => {
  it('abre uno listo, filtra, muestra los pagos y se guarda', async () => {
    render(<ConsoleReports initialTab="armar" />);
    await waitFor(() => expect(q('[data-builder-total]')?.textContent).toContain('300.00'));
    fireEvent.click(q('[data-preset="by_plan"]'));
    await waitFor(() => expect(post).toHaveBeenLastCalledWith('/admin/reports/query', expect.objectContaining({ group: 'plan', compare: true })));
    fireEvent.click(q('[data-figure="payments"]'));
    await waitFor(() => expect(post).toHaveBeenLastCalledWith('/admin/reports/query', expect.objectContaining({ metric: 'payments' })));
    fireEvent.click(within(q('[data-builder-table]')).getByText('Diciembre 2026'));
    expect((await screen.findByText('Clínica Sonríe')).getAttribute('href')).toBe('/admin/tenants/t1');
    fireEvent.click(q('[data-save-open]'));
    fireEvent.submit(await waitFor(() => q('[data-save-report]')));
    await waitFor(() => expect(q('[data-saved="s1"]')).toBeTruthy());
  });
});
