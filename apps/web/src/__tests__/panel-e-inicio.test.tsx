import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, renderHook, screen, waitFor, within } from '@testing-library/react';

const { get, post, put, push, openNew, openDetail, state } = vi.hoisted(() => ({
  get: vi.fn(), post: vi.fn(), put: vi.fn(), push: vi.fn(), openNew: vi.fn(), openDetail: vi.fn(),
  state: { path: '/home', roles: ['owner'], admin: true, demo: null as { expires_at: null; label: string } | null, denied: [] as string[], granted: null as string[] | null, menu: { messages: 3, comments: 2, vouchers: 0, photo: null as string | null } },
}));

vi.mock('@/lib/axios', () => ({ api: { get, post, put, delete: vi.fn() }, readBranchFocus: () => '' }));
vi.mock('next/navigation', () => ({ useRouter: () => ({ push, replace: vi.fn() }), usePathname: () => state.path, useSearchParams: () => new URLSearchParams(), useParams: () => ({}) }));
vi.mock('@/hooks/usePlatform', async (original) => {
  const real = await original<typeof import('@/hooks/usePlatform')>();
  return { ...real, usePlatform: () => ({ platform: { product_name: 'CitasPro360', look: real.LOOK_DEFAULTS } }) };
});
vi.mock('@/hooks/useAuth', () => ({
  useAuth: () => ({
    user: { id: 'u1', first_name: 'Rosa', last_name: 'Lazo', role_name: 'Dueña', roles: state.roles, is_tenant_admin: state.admin, own_professional: state.roles.includes('professional'), demo: state.demo, is_saas_admin: false, is_saas_support: false, has_active_subscription: true, plan_slug: 'pro', help_enabled: true, tenant: { id: 't1', name: 'Salón Aura', code: 'AURA1', branding: null } },
    can: (perm: string) => (state.granted ? perm.split('|').some((one) => state.granted!.includes(one)) : !state.denied.includes(perm)), hasModule: () => true, hasFeature: () => true, loading: false,
  }),
}));
vi.mock('@/features/appointments/components/useAppointmentPanels', () => ({ useAppointmentPanels: () => ({ openNew, openDetail, openRecord: vi.fn(), panels: null }) }));
vi.mock('@/features/onboarding/OnboardingCard', () => ({ default: () => null }));
vi.mock('@/features/announcements/components/AnnouncementsBar', () => ({ default: () => null }));

import Sidebar from '@/app/components/layout/Sidebar';
import MenuChooser from '@/app/components/layout/MenuChooser';
import { useMenu } from '@/app/components/layout/menu';
import HomePage from '@/features/home';

const visit = (id: string, extra = {}) => ({ id, starts_at: '2026-12-23T12:30', who: `Persona ${id}`, service: 'Corte', professional: 'Ana', branch: 'Centro', status: 'pending', status_name: 'Pendiente', ...extra });
const mate = (id: string, extra = {}) => ({ id, name: `Profesional ${id}`, photo: null, count: 4, occupancy: 31, next: null, state: 'free', until: '12:30', late: false, who: null, service: null, appointment_id: null, give: { date: '2026-12-23', time: '11:30', branch_id: 'b1' }, ...extra });
const home = (extra = {}) => ({
  scope: 'admin', now: '2026-12-23T11:20', headline: 'La próxima en llegar es Luis, a las 12:30.', moment: 'next', photo: null, agenda: true,
  figures: { appointments: 12, collected: 840, commission: null, occupancy: 31 }, team: [mate('a')], upcoming: [visit('v1')],
  pending: [{ key: 'to_confirm', count: 7, href: '/appointments?status=pending' }, { key: 'comments', count: 1, href: '/surveys' }], to_confirm: [visit('c1'), visit('c2'), visit('c3')], tasks: [], can_confirm: true, my_day: null,
  opportunities: ['inactive', 'comments'], progress: true, ...extra,
});
type Idea = { key: string; count: number; cost: string; cost_currency: string; href: string; days: number | null; approximate: boolean; channel: string | null; offer: { name: string; price: string; currency: string; yearly: boolean } | null };
const growth = (extra = {}) => ({
  opportunities: [
    { key: 'inactive', count: 56, cost: '12.40', cost_currency: 'PEN', href: '/campaigns?grupo=inactive&canal=whatsapp', days: 60, approximate: true, channel: 'whatsapp', offer: null },
    { key: 'comments', count: 1, cost: '0.0000', cost_currency: 'PEN', href: '/surveys', days: null, approximate: false, channel: null, offer: null },
  ] as Idea[],
  goal: { month: '2026-12', amount: '12000.00', last_amount: null, sold: '9000.00', can_edit: true }, currency: 'PEN',
  sources: [{ key: 'online', label: 'En línea', count: 3 }, { key: 'staff', label: 'Recepción', count: 1 }],
  week: ['17', '18', '19', '20', '21', '22', '23'].map((day) => ({ day: `2026-12-${day}`, amount: '100.00' })), heat: [], site: null, wallet: { available: '18.06', currency: 'PEN', emails: 903, can_topup: true }, ...extra,
});
const dashboard = {
  scope: 'admin', activity: [{ at: '2026-12-23T10:00', customer_id: 'c1', who: 'Luis Rojas', code: 'C-1', from: 'pending', to: 'confirmed', to_name: 'Confirmada', by_customer: false, by: 'Rosa', service: 'Corte' }],
  month: { attendance: 91, no_show: 2, cancelled: 3, new_customers: 8, new_customers_before: 5, value: 9000, attended: 70, top_services: [{ name: 'Corte', count: 20 }], ticket: 60, sales: 90, other_currencies: [] },
  revenue: [{ day: '2026-12-22', services: 100, others: 20 }], low_stock: [{ id: 'p1', name: 'Shampoo', warehouse: 'Central', quantity: 1, min: 3 }],
  marketing: { campaigns: [], automations: [] }, assistant: null,
};

let homeData: ReturnType<typeof home>;
let growthData: ReturnType<typeof growth>;
const q = (selector: string) => document.querySelector(selector) as HTMLElement;
const all = (selector: string) => [...document.querySelectorAll<HTMLElement>(selector)];

beforeEach(() => {
  [get, post, put, push, openNew, openDetail].forEach((mock) => mock.mockReset());
  window.localStorage.clear();
  Object.assign(state, { path: '/home', roles: ['owner'], admin: true, demo: null, denied: [], granted: null, menu: { messages: 3, comments: 2, vouchers: 0, photo: null } });
  homeData = home();
  growthData = growth();
  get.mockImplementation((url: string) => Promise.resolve({ data: url === '/home' ? homeData : url === '/home/growth' ? growthData : url === '/home/menu' ? state.menu : url === '/dashboard' ? dashboard : {} }));
});

const sidebar = async () => {
  render(<><Sidebar isCollapsed={false} setIsCollapsed={vi.fn()} /><MenuChooser /></>);
  await waitFor(() => expect(q('[data-menu-badge]')).toBeTruthy());
};
const quickLinks = () => all('nav a').filter((link) => !link.closest('[data-menu-section]')).map((link) => link.getAttribute('href'));

const everyLink = () => {
  all('[data-group][aria-expanded="false"]').forEach((title) => fireEvent.click(title));
  return all('nav a').map((link) => link.getAttribute('href')!).sort();
};

const views = (...modules: string[]) => modules.map((module) => `${module}.view`);
const EVERYONE = ['/home', '/support', '/news', '/help'];
const STOCK = ['/products', '/inventory/kardex', '/inventory/transfers', '/inventory/purchases'];
const LOYALTY = ['/memberships', '/packages', '/loyalty/points', '/loyalty/gift-cards'];
const SELLING = ['/pos', '/sales', '/sales/links', '/invoices', '/payments', '/cash', '/coupons'];
const ROLES: Record<string, { perms: string[] | null; opens: string[] }> = {
  owner: {
    perms: null,
    opens: [
      ...EVERYONE, ...STOCK, ...LOYALTY, ...SELLING, '/reports', '/agenda', '/appointments', '/walkin', '/waitlist', '/recalls', '/classes', '/blocks', '/attention-times', '/customers', '/quotes', '/records',
      '/services', '/off-peak', '/professionals', '/schedules', '/rooms', '/payments/vouchers', '/commissions', '/campaigns', '/automations', '/surveys', '/works', '/marketplace', '/posts', '/messages',
      '/branches', '/companies', '/complaints', '/users', '/audit', '/personalization', '/settings', '/settings/reglas', '/settings/respaldos',
    ],
  },
  reception: {
    perms: views('agenda', 'walkin', 'classes', 'waitlist', 'recalls', 'blocks', 'holidays', 'customers', 'services', 'professionals', 'schedules', 'rooms', 'quotes', 'pos', 'products', 'inventory', 'sales', 'payments', 'cash', 'coupons', 'packages', 'memberships', 'loyalty', 'messages', 'surveys', 'marketplace'),
    opens: [
      ...EVERYONE, ...STOCK, ...LOYALTY, ...SELLING, '/agenda', '/appointments', '/walkin', '/waitlist', '/recalls', '/classes', '/blocks', '/customers', '/quotes',
      '/services', '/off-peak', '/professionals', '/schedules', '/rooms', '/surveys', '/works', '/marketplace', '/messages',
    ],
  },
  cashier: {
    perms: [...views('agenda', 'customers', 'quotes', 'pos', 'products', 'inventory', 'sales', 'payments', 'cash', 'coupons', 'packages', 'memberships', 'loyalty', 'messages'), 'payments.review'],
    opens: [...EVERYONE, ...STOCK, ...LOYALTY, ...SELLING, '/agenda', '/appointments', '/customers', '/quotes', '/payments/vouchers', '/messages'],
  },
  professional: {
    perms: [...views('agenda', 'walkin', 'classes', 'recalls', 'blocks', 'holidays', 'attention', 'customers', 'records', 'services', 'rooms', 'quotes', 'commissions'), 'messages.own', 'reports.own'],
    opens: [
      ...EVERYONE, '/reports', '/agenda', '/appointments', '/walkin', '/recalls', '/classes', '/blocks', '/attention-times', '/customers', '/quotes', '/records', '/services', '/off-peak', '/rooms', '/commissions', '/works', '/messages',
    ],
  },
};

describe('menú del negocio', () => {
  it('arriba va lo de uso diario y ninguna opción se pierde: todas siguen en su grupo, sin repetirse', async () => {
    await sidebar();
    const quick = quickLinks();
    expect(quick.length).toBeLessThanOrEqual(9);
    expect(quick).toContain('/agenda');
    expect(all('[data-group]').every((title) => title.getAttribute('aria-expanded') === 'false')).toBe(true);
    all('[data-group]').forEach((title) => fireEvent.click(title));
    const shown = all('nav a').map((link) => link.getAttribute('href'));
    const { result } = renderHook(() => useMenu());
    const everything = [...result.current.groups.flatMap((group) => group.items), ...result.current.footer].map((item) => item.href);
    expect([...shown].sort()).toEqual([...everything].sort());
    expect(shown).not.toContain('/tools');
    expect(q('[data-menu-section="settings"] a[href="/settings"]')).toBeTruthy();
  });

  it.each(Object.entries(ROLES))('%s: el menú tiene todo lo que puede abrir y nada más', async (role, { perms, opens }) => {
    Object.assign(state, { roles: [role], admin: role === 'owner', granted: perms });
    await sidebar();
    expect(everyLink()).toEqual([...opens].sort());
    expect(all('[data-menu-section]').every((section) => section.querySelector('a'))).toBe(true);
  });

  it('el panel de ejemplo no ofrece lo que tiene apagado', async () => {
    state.demo = { expires_at: null, label: 'Negocio de ejemplo' };
    await sidebar();
    expect(everyLink()).toEqual(expect.arrayContaining(['/agenda', '/services', '/packages']));
    ['/off-peak', '/works', '/support'].forEach((href) => expect(everyLink()).not.toContain(href));
  });

  it('cambiar lo de arriba no hace desaparecer ni repetir nada', async () => {
    await sidebar();
    const before = everyLink();
    act(() => { window.dispatchEvent(new Event('menu:choose')); });
    await screen.findByText('Guardar mi menú');
    all('[data-quick][aria-checked="true"]:not([disabled])').forEach((option) => fireEvent.click(q(`[data-quick="${option.dataset.quick}"]`)));
    fireEvent.click(q('[data-quick="/invoices"]'));
    fireEvent.click(q('[data-quick="/settings"]'));
    fireEvent.click(screen.getByText('Guardar mi menú'));
    await waitFor(() => expect(quickLinks()).toEqual(['/home', '/invoices', '/settings']));
    expect(everyLink()).toEqual(before);
  });

  it('lo que se quita de arriba vuelve a su grupo', async () => {
    window.localStorage.setItem('menu.quick.u1', JSON.stringify(['/home', '/customers']));
    await sidebar();
    expect(quickLinks()).toEqual(['/home', '/customers']);
    fireEvent.click(q('[data-group="agenda"]'));
    expect(q('[data-menu-section="agenda"] a[href="/agenda"]')).toBeTruthy();
    fireEvent.click(q('[data-group="clinic-admin"]'));
    expect(q('[data-menu-section="clinic-admin"] a[href="/reports"]')).toBeTruthy();
  });

  it('muestra los pendientes y el grupo cerrado enseña la suma de los suyos', async () => {
    await sidebar();
    expect(q('a[href="/messages"] [data-menu-badge]').textContent).toContain('3');
    const grow = q('[data-menu-section="marketing"]');
    expect(within(grow).getAllByText(/^2/)[0]).toBeTruthy();
  });

  it('el grupo de la pantalla abierta aparece desplegado', async () => {
    state.path = '/surveys';
    await sidebar();
    expect(q('[data-menu-section="marketing"] a[href="/surveys"]')).toBeTruthy();
  });

  it('elegir mi menú se guarda por persona y se puede volver a lo sugerido', async () => {
    await sidebar();
    const before = quickLinks();
    act(() => q('[data-choose-menu]').click());
    const panel = await screen.findByRole('dialog');
    fireEvent.click(within(panel).getByRole('checkbox', { name: /^Agenda/ }));
    fireEvent.click(within(panel).getByText('Guardar mi menú'));
    await waitFor(() => expect(quickLinks()).not.toContain('/agenda'));
    expect(window.localStorage.getItem('menu.quick.u1')).toBeTruthy();
    act(() => q('[data-choose-menu]').click());
    fireEvent.click(await screen.findByText('Volver a lo sugerido'));
    await waitFor(() => expect(quickLinks()).toEqual(before));
  });

  it('no deja marcar más de nueve', async () => {
    await sidebar();
    act(() => q('[data-choose-menu]').click());
    await screen.findByRole('dialog');
    all('[data-quick]').forEach((box) => fireEvent.click(box.getAttribute('aria-checked') === 'false' ? box : document.body));
    expect(all('[data-quick][aria-checked="true"]').length).toBeLessThanOrEqual(9);
  });
});

describe('inicio del negocio', () => {
  it('confirmar una cita baja el número sin recargar la página', async () => {
    post.mockImplementation(() => { homeData = home({ pending: [{ key: 'to_confirm', count: 6, href: '/appointments' }], to_confirm: [visit('c2'), visit('c3'), visit('c4')] }); return Promise.resolve({ data: {} }); });
    render(<HomePage />);
    await waitFor(() => expect(q('[data-pending="to_confirm"]').dataset.count).toBe('7'));
    expect(all('[data-to-confirm]')).toHaveLength(3);
    fireEvent.click(q('[data-confirm="c1"]'));
    await waitFor(() => expect(q('[data-pending="to_confirm"]').dataset.count).toBe('6'));
    expect(post).toHaveBeenCalledWith('/appointments/c1/status', { status: 'confirmed' });
    expect(q('[data-to-confirm="c1"]')).toBeNull();
  });

  it('un bloque sin datos no aparece', async () => {
    homeData = home({ pending: [], to_confirm: [], tasks: [] });
    render(<HomePage />);
    await waitFor(() => expect(q('[data-pending-empty]')).toBeTruthy());
    expect(q('[data-pending]')).toBeNull();
    expect(q('[data-tasks]')).toBeNull();
  });

  it.each([[1, 1, false], [3, 3, false], [12, 6, true]])('con %i profesionales enseña %i y ofrece ver a todos si hay más', async (count, shown, more) => {
    homeData = home({ team: Array.from({ length: count }, (_, i) => mate(String(i))) });
    render(<HomePage />);
    await waitFor(() => expect(all('[data-mate]')).toHaveLength(shown));
    expect(Boolean(q('[data-team-all]'))).toBe(more);
    if (more) {
      fireEvent.click(q('[data-team-all]'));
      expect(all('[data-mate]')).toHaveLength(count);
    }
  });

  it('dar este turno abre la cita con la hora, la sede y la persona', async () => {
    render(<HomePage />);
    await waitFor(() => expect(q('[data-give="a"]')).toBeTruthy());
    fireEvent.click(q('[data-give="a"]'));
    expect(openNew).toHaveBeenCalledWith({ date: '2026-12-23', time: '11:30', branch_id: 'b1', professional_id: 'a' });
  });

  it('las tareas del equipo se ven en Hoy y se marcan como hechas', async () => {
    homeData = home({ tasks: [{ id: 'k1', title: 'Llamar a Rosa', customer: { id: 'p1', name: 'Rosa Quispe' }, assigned_to: null, automation: 'Recuperar', due_at: null, done_at: null, done_by: null, overdue: false, can_edit: true }] });
    put.mockImplementation(() => { homeData = home(); return Promise.resolve({ data: {} }); });
    render(<HomePage />);
    await waitFor(() => expect(screen.getByText('Llamar a Rosa')).toBeTruthy());
    fireEvent.click(q('[data-task-done="k1"]'));
    await waitFor(() => expect(q('[data-tasks]')).toBeNull());
    expect(put).toHaveBeenCalledWith('/tasks/k1', { done: true });
  });

  it('lo que ya mostraba el inicio sigue: actividad y stock en Hoy, campañas en Vender más y números en Cómo voy', async () => {
    render(<HomePage />);
    await waitFor(() => expect(q('[data-card="activity"]').textContent).toContain('Luis Rojas pasó a confirmada'));
    expect(q('[data-card="low-stock"]')).toBeTruthy();
    expect(q('[data-card="month"]')).toBeNull();
    fireEvent.click(q('[data-home-tab="grow"]'));
    await waitFor(() => expect(q('[data-card="marketing"]')).toBeTruthy());
    fireEvent.click(q('[data-home-tab="progress"]'));
    await waitFor(() => expect(q('[data-card="month"]').textContent).toContain('91%'));
    expect(q('[data-card="revenue"]')).toBeTruthy();
  });

  it('quien atiende no tiene pestañas y ve su comisión', async () => {
    homeData = home({ scope: 'own', opportunities: null, progress: false, team: [], upcoming: [], figures: { appointments: 2, collected: null, commission: 36, occupancy: 40 } });
    render(<HomePage />);
    await waitFor(() => expect(q('[data-figure="commission"]')).toBeTruthy());
    expect(q('[data-home-tab]')).toBeNull();
    expect(q('[data-figure="collected"]')).toBeNull();
    expect(q('[data-action="new-sale"]')).toBeNull();
    expect(get).not.toHaveBeenCalledWith('/home/growth');
  });

  it('sin permiso de montos no hay pestaña Cómo voy', async () => {
    homeData = home({ progress: false });
    render(<HomePage />);
    await waitFor(() => expect(q('[data-home-tab="grow"]')).toBeTruthy());
    expect(q('[data-home-tab="progress"]')).toBeNull();
  });

  it('vender más dice el costo, qué cobra Meta y deja ocultar por siete días', async () => {
    const { unmount } = render(<HomePage />);
    await waitFor(() => expect(q('[data-home-tab="grow"]').textContent).toBe('Vender más (2)'));
    fireEvent.click(q('[data-home-tab="grow"]'));
    await waitFor(() => expect(all('[data-opportunity]')).toHaveLength(2));
    expect(q('[data-opportunity="inactive"] [data-cost]').textContent).toBe('Costo aproximado S/ 12.40, lo cobra Meta');
    expect(q('[data-opportunity="comments"] [data-cost]').textContent).toBe('Sin costo');
    expect(q('[data-opportunity="inactive"] a').getAttribute('href')).toBe('/campaigns?grupo=inactive&canal=whatsapp');
    expect(q('[data-source="online"]').textContent).toContain('75%');
    fireEvent.click(q('[data-hide="inactive"]'));
    expect(all('[data-opportunity]')).toHaveLength(1);
    expect(q('[data-home-tab="grow"]').textContent).toBe('Vender más (1)');
    unmount();
    render(<HomePage />);
    await waitFor(() => expect(q('[data-home-tab="grow"]').textContent).toBe('Vender más (1)'));
    const saved = JSON.parse(window.localStorage.getItem('home.hidden.u1')!);
    window.localStorage.setItem('home.hidden.u1', JSON.stringify({ inactive: saved.inactive - 8 * 86400000 }));
  });

  it('el complemento se ofrece con su precio, avisa que Meta cobra aparte y descansa una semana', async () => {
    homeData = home({ opportunities: ['growth_offer'] });
    growthData = { ...growthData, opportunities: [{ key: 'growth_offer', count: 56, cost: '0.0000', cost_currency: 'PEN', href: '/companies?tab=plan', days: 60, approximate: false, channel: null, offer: { name: 'Crece', price: '49.00', currency: 'PEN', yearly: false } }] };
    const { unmount } = render(<HomePage />);
    await waitFor(() => expect(q('[data-home-tab="grow"]').textContent).toBe('Vender más (1)'));
    fireEvent.click(q('[data-home-tab="grow"]'));
    await waitFor(() => expect(q('[data-opportunity="growth_offer"]').textContent).toContain('Tienes 56 clientes que no vuelven'));
    expect(q('[data-opportunity="growth_offer"] [data-cost]').textContent).toBe('Crece: S/ 49.00 al mes. Los mensajes de WhatsApp los cobra Meta aparte.');
    unmount();
    window.localStorage.setItem('home.offer.u1', String(Number(window.localStorage.getItem('home.offer.u1')) - 2 * 86400000));
    const again = render(<HomePage />);
    await waitFor(() => expect(q('[data-home-tab="grow"]').textContent).toBe('Vender más'));
    again.unmount();
    window.localStorage.setItem('home.offer.u1', String(Date.now() - 8 * 86400000));
    render(<HomePage />);
    await waitFor(() => expect(q('[data-home-tab="grow"]').textContent).toBe('Vender más (1)'));
  });

  it('cómo voy enseña la meta, los siete días y avisa si faltan citas', async () => {
    render(<HomePage />);
    await waitFor(() => expect(q('[data-home-tab="progress"]')).toBeTruthy());
    fireEvent.click(q('[data-home-tab="progress"]'));
    await waitFor(() => expect(q('[data-goal-percent]').textContent).toBe('75%'));
    expect(q('[data-card="goal"]').textContent).toContain('Te faltan S/ 3,000.00');
    expect(all('[data-card="week"] [data-day]')).toHaveLength(7);
    expect(q('[data-heat-empty]').textContent).toContain('Aún no hay suficientes citas');
    expect(q('[data-card="wallet"]').textContent).toContain('Alcanza para 903 correos');
  });

  it('la meta se cambia en un panel lateral y se vuelve a pedir la vista', async () => {
    put.mockImplementation(() => { growthData = growth({ goal: { month: '2026-12', amount: '18000.00', last_amount: null, sold: '9000.00', can_edit: true } }); return Promise.resolve({ data: {} }); });
    render(<HomePage />);
    await waitFor(() => expect(q('[data-home-tab="progress"]')).toBeTruthy());
    fireEvent.click(q('[data-home-tab="progress"]'));
    await waitFor(() => expect(q('[data-edit-goal]')).toBeTruthy());
    fireEvent.click(q('[data-edit-goal]'));
    const panel = screen.getByRole('dialog');
    fireEvent.change(within(panel).getByLabelText(/Cuánto quieres vender/), { target: { value: '18000' } });
    fireEvent.click(within(panel).getByText('Guardar la meta'));
    await waitFor(() => expect(q('[data-goal-percent]').textContent).toBe('50%'));
    expect(put).toHaveBeenCalledWith('/home/goal', { month: '2026-12', amount: '18000' });
  });
});
