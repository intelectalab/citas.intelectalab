import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';

const get = vi.fn();
const post = vi.fn();
const push = vi.fn();
const auth = vi.hoisted(() => ({ value: {} as Record<string, unknown> }));

vi.mock('@/lib/axios', () => ({ api: { get: (...a: unknown[]) => get(...a), post: (...a: unknown[]) => post(...a), put: vi.fn(), delete: vi.fn() } }));
vi.mock('@/hooks/useAuth', () => ({ useAuth: () => auth.value }));
vi.mock('@/hooks/usePlatform', () => ({ usePlatform: () => ({ platform: { product_name: 'CitasPro360' } }) }));
vi.mock('@/hooks/useTheme', () => ({ useTheme: () => ({ theme: 'light', toggleTheme: vi.fn() }) }));
vi.mock('next/navigation', () => ({ useRouter: () => ({ push, refresh: vi.fn() }), usePathname: () => '/home' }));

import Portal from '@/features/portal/components/Portal';
import PlanSelection from '@/features/subscriptions/PlanSelection';
import MessagingSettings from '@/features/settings/components/MessagingSettings';
import QuickCreate from '@/app/components/layout/QuickCreate';
import MyDay, { type MyDayData } from '@/features/dashboard/MyDay';
import AppointmentForm from '@/features/appointments/components/AppointmentForm';
import AppointmentLinkPage from '@/features/booking/components/AppointmentLinkPage';
import { entersPanel } from '@/features/access/access';
import { bioExample, professionalExample } from '@/features/professionals/example';

const routes: Record<string, () => Promise<unknown>> = {};
const ok = (data: unknown) => () => Promise.resolve({ data });
const fails = (status?: number) => () => Promise.reject(status ? { response: { status, data: {} } } : new Error('sin conexión'));

const login = (tenant: Record<string, unknown> = {}, extra: Record<string, unknown> = {}) => {
  auth.value = {
    user: { id: 'u1', account_type: 'staff', tenant: { id: 't1', name: 'Rizos', rules: {}, vocabulary: {}, ...tenant }, ...extra },
    loading: false, logout: vi.fn(), refetchUser: vi.fn(), can: () => true, hasModule: () => true,
  };
};

beforeEach(() => {
  Object.keys(routes).forEach((key) => delete routes[key]);
  get.mockReset();
  post.mockReset();
  push.mockReset();
  get.mockImplementation((path: string) => (routes[path] ?? fails(404))());
  login();
});

describe('Portal del cliente', () => {
  const service = (id: string, name: string) => ({
    id, name, category: null, description: null, duration_minutes: 30, price: '50.00', is_virtual: false, branch_ids: [], package: null, branch_prices: {}, needs_deposit: false,
    deposit_amount: 0, deposit_amounts: {}, deposit_label: null, deposit_for_misses: false, professional_ids: [], staffed_branch_ids: ['b1', 'b2'],
  });
  const overview = {
    customer: { id: 'c1', code: 'CLI-0001', first_name: 'Lucía', last_name: 'Paredes', phone: '999', email: null, must_change_password: false },
    policies: { booking_enabled: true, choose_professional: false, max_days_ahead: 30 },
    modules: ['quotes', 'packages', 'memberships'], dependents: { enabled: false, required: false, items: [] }, appointments: [],
    controls: [{ id: 'r1', label: 'Control de color', service_id: 's2', due_date: '2027-01-10', status: 'pending', status_label: 'Pendiente', overdue: false }],
  };

  beforeEach(() => {
    login({}, { account_type: 'customer' });
    routes['/portal/overview'] = ok(overview);
    routes['/portal/catalog'] = ok({ branches: [{ id: 'b1', name: 'Centro', address: null }, { id: 'b2', name: 'Norte', address: null }], services: [service('s1', 'Corte'), service('s2', 'Color')], professionals: [] });
    routes['/portal/waitlist'] = ok([]);
    routes['/portal/payment-links'] = ok({ links: [] });
    routes['/portal/packages'] = ok({ packages: [] });
  });

  it('si una sección falla lo avisa, y al reintentar vuelve sola', async () => {
    routes['/portal/quotes'] = fails(500);
    const { container } = render(<Portal />);

    const notice = await waitFor(() => { const found = container.querySelector('[data-load-failed]'); expect(found).not.toBeNull(); return found as HTMLElement; });
    expect(notice.textContent).toContain('No pudimos cargar tus presupuestos');

    routes['/portal/quotes'] = ok({ quotes: [{ id: 'q1', can_answer: false }] });
    fireEvent.click(within(notice).getByText('Reintentar'));
    await waitFor(() => expect(container.querySelector('[data-load-failed]')).toBeNull());
    expect(container.querySelector('[data-tab="quotes"]')).not.toBeNull();
  });

  it('una sección que la empresa no usa no se anuncia como falla', async () => {
    const { container } = render(<Portal />);
    await screen.findByText('Hola, Lucía');
    await act(async () => { await Promise.resolve(); });
    expect(container.querySelector('[data-load-failed]')).toBeNull();
  });

  it('si no cargan los servicios, reservar deja reintentar en vez de girar sin fin', async () => {
    routes['/portal/catalog'] = fails(500);
    const { container } = render(<Portal />);
    fireEvent.click(await screen.findByText('Reservar una cita'));
    await waitFor(() => expect(container.querySelector('[data-load-failed]')?.textContent).toContain('los servicios para reservar'));
  });

  it('«Reservar mi control» llega con el servicio elegido y marca «Reservar»', async () => {
    const { container } = render(<Portal />);
    fireEvent.click(await screen.findByText('Reservar mi control'));

    expect(await screen.findByText('¿En qué sede?')).toBeTruthy();
    expect(container.querySelector('[data-tab="book"]')?.getAttribute('aria-current')).toBe('page');
    expect(container.querySelector('[data-tab="home"]')?.getAttribute('aria-current')).toBeNull();
    fireEvent.click(screen.getByText('Atrás'));
    await waitFor(() => expect(container.querySelector('[aria-pressed="true"]')?.textContent).toContain('Color'));
  });
});

describe('Elegir plan', () => {
  it('si no cargan los planes ofrece reintentar y no habla de «ERP»', async () => {
    routes['/plans'] = fails(500);
    const { container } = render(<PlanSelection />);
    await waitFor(() => expect(container.querySelector('[data-load-failed]')).not.toBeNull());
    expect(container.textContent).not.toContain('ERP');

    routes['/plans'] = ok([{ id: 'p1', name: 'Esencial', price_monthly: 50, price_yearly: 500, limits: { users: 2, branches: 1 }, features: {} }]);
    fireEvent.click(screen.getByText('Reintentar'));
    expect(await screen.findByText('Esencial')).toBeTruthy();
  });

  it('si falla al contratar lo dice en la página, sin el aviso del navegador', async () => {
    const alerta = vi.spyOn(window, 'alert').mockImplementation(() => undefined);
    localStorage.setItem('auth_token', 'x');
    routes['/plans'] = ok([{ id: 'p1', name: 'Esencial', price_monthly: 50, price_yearly: 500, limits: { users: 2, branches: 1 }, features: {} }]);
    post.mockRejectedValue({ response: { data: { message: 'Ese plan ya no se ofrece.' } } });
    render(<PlanSelection />);
    fireEvent.click(await screen.findByText('Contratar Plan'));
    expect(await screen.findByText('Ese plan ya no se ofrece.')).toBeTruthy();
    expect(alerta).not.toHaveBeenCalled();
    localStorage.clear();
  });
});

describe('Correo de la empresa', () => {
  it('al pasar de Gmail a «Otro» no queda el servidor de Gmail', async () => {
    routes['/messaging/settings'] = ok({
      email: { state: 'active', label: 'Activo', backup: null, config: { provider: 'smtp', preset: 'gmail', host: 'smtp.gmail.com', port: 465, security: 'ssl', username: 'a@gmail.com', from_address: 'a@gmail.com' } },
      presets: [{ key: 'gmail', label: 'Gmail', host: 'smtp.gmail.com', port: 465, security: 'ssl' }], notices: [], own_email: true, whatsapp: { label: 'Sin conectar' },
    });
    const { container } = render(<MessagingSettings canSave company="Rizos" part="email" />);
    fireEvent.click(await screen.findByText('Otro (correo de mi dominio)'));
    const host = container.querySelector('#smtp-host') as HTMLInputElement;
    expect(host.value).toBe('');
    expect((container.querySelector('#smtp-port') as HTMLInputElement).value).toBe('587');

    fireEvent.change(host, { target: { value: 'mail.rizos.pe' } });
    fireEvent.click(screen.getByText('Otro (correo de mi dominio)'));
    expect(host.value).toBe('mail.rizos.pe');
  });
});

describe('Crear rápido', () => {
  it('ofrece presupuesto y bloqueo a quien puede, y no a quien no', () => {
    const { container, unmount } = render(<QuickCreate />);
    fireEvent.click(screen.getByLabelText('Crear'));
    fireEvent.click(container.querySelector('[data-create="quote"]')!);
    expect(push).toHaveBeenCalledWith('/quotes?nuevo=1');
    unmount();

    auth.value = { ...auth.value, can: (p: string) => !['quotes.create', 'blocks.create'].includes(p) };
    const other = render(<QuickCreate />);
    fireEvent.click(screen.getByLabelText('Crear'));
    expect(other.container.querySelector('[data-create="appointment"]')).not.toBeNull();
    expect(other.container.querySelector('[data-create="quote"]')).toBeNull();
    expect(other.container.querySelector('[data-create="block"]')).toBeNull();
  });

  it('«Bloquear horario» abre el formulario ahí mismo', async () => {
    routes['/availability-blocks/options'] = ok({ branches: [], professionals: [], rooms: [], professional_kinds: [], branch_kinds: [], can_block_branch: true });
    const { container } = render(<QuickCreate />);
    fireEvent.click(screen.getByLabelText('Crear'));
    fireEvent.click(container.querySelector('[data-create="block"]')!);
    await waitFor(() => expect(container.querySelector('[role="menu"]')).toBeNull());
    expect(get).toHaveBeenCalledWith('/availability-blocks/options');
    expect(push).not.toHaveBeenCalled();
  });
});

describe('Mi día', () => {
  it('«Llenar ficha» abre la ficha y la flecha abre la cita', () => {
    const onOpen = vi.fn();
    const onOpenRecord = vi.fn();
    const data = {
      appointments: [{ id: 'a1', starts_at: '2027-01-10T10:00', ends_at: '2027-01-10T10:30', status: 'in_progress', status_name: 'En atención', customer_id: 'c1', who: 'Lucía', service: 'Corte', source: null, branch: null, alert: null, notes: null, advance: null, record: true, record_done: false }],
      classes: [], next_days: [], production: { value: 0, goal: null, progress: null, commissions: null },
    } as unknown as MyDayData;
    render(<MyDay data={data} onOpen={onOpen} onOpenRecord={onOpenRecord} onChanged={vi.fn()} />);

    fireEvent.click(screen.getByText('Llenar ficha'));
    expect(onOpenRecord).toHaveBeenCalledWith('a1');
    expect(onOpen).not.toHaveBeenCalled();
    fireEvent.click(screen.getByLabelText('Abrir la cita'));
    expect(onOpen).toHaveBeenCalledWith('a1');
  });
});

describe('Nueva cita', () => {
  it('no dice «No hay horarios libres» mientras aún los busca', async () => {
    const seen: string[] = [];
    let answer: (value: unknown) => void = () => undefined;
    let context: (value: unknown) => void = () => undefined;
    routes['/appointments/context'] = () => new Promise((resolve) => { context = resolve; });
    routes['/appointments/availability'] = () => new Promise((resolve) => { answer = resolve; });

    render(<AppointmentForm isOpen onClose={vi.fn()} onSaved={vi.fn()} initial={{ service_id: 's1' }} />);
    const watch = new MutationObserver(() => seen.push(document.body.textContent ?? ''));
    watch.observe(document.body, { childList: true, subtree: true, characterData: true });
    seen.push(document.body.textContent ?? '');

    await act(async () => { context({ data: { branches: [{ id: 'b1', name: 'Centro' }], services: [{ id: 's1', name: 'Corte', duration_minutes: 30, price: 50, professional_ids: [], branch_ids: [] }], professionals: [], can_override: false } }); });
    expect(document.body.textContent).toContain('Buscando horarios');
    expect(seen.some((text) => text.includes('No hay horarios libres'))).toBe(false);

    await act(async () => { answer({ data: { professionals: [], next_days: [] } }); });
    expect(document.body.textContent).toContain('No hay horarios libres ese día');
    watch.disconnect();
  });

  it('si falla la búsqueda avisa y deja reintentar, sin decir que no hay horarios', async () => {
    routes['/appointments/context'] = ok({ branches: [{ id: 'b1', name: 'Centro' }], services: [{ id: 's1', name: 'Corte', duration_minutes: 30, price: 50, professional_ids: [], branch_ids: [] }], professionals: [], can_override: false });
    routes['/appointments/availability'] = () => Promise.reject(new Error('sin conexión'));
    render(<AppointmentForm isOpen onClose={vi.fn()} onSaved={vi.fn()} initial={{ service_id: 's1' }} />);

    await waitFor(() => expect(document.body.textContent).toContain('No pudimos cargar los horarios libres'));
    expect(document.body.textContent).not.toContain('No hay horarios libres');

    routes['/appointments/availability'] = ok({ professionals: [], next_days: [] });
    fireEvent.click(screen.getByText('Reintentar'));
    await waitFor(() => expect(document.body.textContent).toContain('No hay horarios libres ese día'));
    expect(document.body.textContent).not.toContain('No pudimos cargar');
  });

  it('«Cualquiera disponible» sale una sola vez en la lista', async () => {
    routes['/appointments/context'] = ok({ branches: [{ id: 'b1', name: 'Centro' }], services: [], professionals: [{ id: 'p1', display_name: 'Ana', branch_ids: [] }], can_override: false });
    render(<AppointmentForm isOpen onClose={vi.fn()} onSaved={vi.fn()} />);
    const trigger = await screen.findByText('Cualquiera disponible');
    fireEvent.click(trigger.closest('button') ?? trigger);
    await screen.findByText('Ana');
    const options = Array.from(document.querySelectorAll('[role="option"]')).filter((o) => o.textContent?.includes('Cualquiera disponible'));
    expect(options).toHaveLength(1);
  });
});

describe('Enlace de la cita', () => {
  it('muestra la dirección de la sede', async () => {
    routes['/public/appointment/tk'] = ok({
      company: { name: 'Rizos', logo: null, primary: null, accent: null, slug: 'rizos' }, contact: null, customer: 'Lucía', cancel_window_hours: 24, cancel_allowed: true, branch_address: 'Av. Larco 123, Miraflores', link_expires_at: null,
      appointment: { id: 'a1', code: 'C-1', status: 'confirmed', starts_at: '2027-01-10T10:00', ends_at: '2027-01-10T10:30', service: { id: 's', name: 'Corte' }, professional: null, branch: { id: 'b', name: 'Centro' }, video_url: null, is_upcoming: true, can_confirm: false, can_cancel: true },
    });
    render(<AppointmentLinkPage token="tk" />);
    expect(await screen.findByText('Av. Larco 123, Miraflores')).toBeTruthy();
  });
});

it('el ejemplo del nombre público va con el rubro', () => {
  expect(professionalExample('dental')).toMatch(/^Dra\./);
  expect(professionalExample('salon')).toBe('Rosa Medina');
  expect(professionalExample(null)).toBe('Rosa Medina');
  expect(bioExample('dental')).toContain('dental');
  expect(bioExample('dental')).not.toMatch(/cosmet/i);
  expect(bioExample(null)).not.toMatch(/cosmet|facial/i);
});

it('en Usuarios, quien tiene su registro desactivado no figura como activo', () => {
  expect(entersPanel({ status: 'active', professional_inactive: false })).toBe(true);
  expect(entersPanel({ status: 'active', professional_inactive: true })).toBe(false);
  expect(entersPanel({ status: 'inactive' })).toBe(false);
});
