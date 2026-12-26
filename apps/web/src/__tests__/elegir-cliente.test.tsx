import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';

const apiGet = vi.fn();
const apiPost = vi.fn();
let dependents: { enabled: boolean; required: boolean } | undefined;
let permissions: string[] | null = null;

vi.mock('@/hooks/useAuth', () => ({
  useAuth: () => ({
    user: { tenant: { vocabulary: {}, rules: {}, dependents } },
    can: (key: string) => permissions === null || permissions.includes(key),
    hasModule: () => true,
  }),
}));
vi.mock('@/lib/axios', () => ({ api: { get: (...args: unknown[]) => apiGet(...args), post: (...args: unknown[]) => apiPost(...args) } }));
vi.mock('next/navigation', () => ({ useParams: () => ({}), useRouter: () => ({ push: vi.fn(), replace: vi.fn() }), usePathname: () => '/' }));

const { default: CustomerPicker } = await import('@/features/customers/components/CustomerPicker');
const { default: AppointmentForm } = await import('@/features/appointments/components/AppointmentForm');
const { highlightParts, visitAgo, splitName, searchable } = await import('@/features/customers/finder');
const { addDays, todayISO } = await import('@/features/appointments/appointments');

const last = { service_id: 's1', service_name: 'Corte', professional_id: 'p1', professional_name: 'Ana', branch_id: 'b1', dependent_id: null };
const nunez = { id: 'c1', code: 'C-1', first_name: 'Rosa', last_name: 'Núñez', document_number: null, phone: '987 654 321', last_visit_at: null, group: { key: 'vip', label: 'VIP' }, last_service: last, dependents: [] };
const luis = { ...nunez, id: 'c2', code: 'C-2', first_name: 'Luis', last_name: 'Paz', phone: '911222333', group: null, last_service: null };
const today = todayISO();
const context = {
  services: [{ id: 's1', name: 'Corte', category: null, duration_minutes: 30, price: '50.00', branch_ids: [], professional_ids: [], branch_prices: {} }],
  professionals: [{ id: 'p1', display_name: 'Ana', branch_ids: [] }, { id: 'p2', display_name: 'Beto', branch_ids: [] }],
  branches: [{ id: 'b1', name: 'Centro' }],
  can_override: true, respect_buffers: true,
};
let availability: (params: Record<string, string>) => unknown;

beforeEach(() => {
  dependents = undefined;
  permissions = null;
  apiGet.mockReset();
  apiPost.mockReset();
  availability = () => ({ professionals: [{ professional: { id: 'p1', display_name: 'Ana' }, slots: ['10:00', '11:00'], busy: [] }], next_days: [], offers: { '11:00': { price: 40, list_price: 50, off_peak_percent: 20 } } });
  apiGet.mockImplementation((url: string, config?: { params?: Record<string, string> }) => {
    const params = config?.params ?? {};
    if (url === '/customers') {
      const search = String(params.search ?? '');
      if (!search) return Promise.resolve({ data: { data: [nunez, luis] } });
      return Promise.resolve({ data: { data: /nun|987|C-1/i.test(search) ? [nunez] : [] } });
    }
    if (url === '/appointments/context') return Promise.resolve({ data: context });
    if (url === '/appointments/availability') return Promise.resolve({ data: availability(params) });
    if (url === '/appointments/customer-notes') return Promise.resolve({ data: { notes: [], segments: [] } });
    return Promise.resolve({ data: {} });
  });
  apiPost.mockImplementation((url: string) => Promise.resolve({ data: url.endsWith('customer-duplicates') ? { matches: [] } : { id: 'a1' } }));
});

const Harness = ({ onPick = () => undefined, onSubmit = () => undefined }: { onPick?: (row: unknown) => void; onSubmit?: () => void }) => {
  const [value, setValue] = useState<any>(null);
  return <form onSubmit={(e) => { e.preventDefault(); onSubmit(); }}><CustomerPicker value={value} onChange={(row) => { setValue(row); onPick(row); }} focusOnOpen /><button type="submit">Enviar</button></form>;
};
const box = () => screen.findByRole('combobox', { name: 'Buscar cliente' });
const openForm = async (initial?: Record<string, unknown>) => {
  const onSaved = vi.fn();
  render(<AppointmentForm isOpen onClose={() => undefined} onSaved={onSaved} initial={initial as never} />);
  return { onSaved, user: userEvent.setup() };
};

describe('Ayudas del buscador', () => {
  it('resalta sin fijarse en tildes ni espacios del celular', () => {
    expect(highlightParts('Rosa Núñez', 'nunez').filter((p) => p.hit).map((p) => p.text)).toEqual(['Núñez']);
    expect(highlightParts('987 654 321', '98765').filter((p) => p.hit).map((p) => p.text).join('').replace(/\s/g, '')).toBe('98765');
  });

  it('busca desde dos letras o tres números', () => {
    expect([searchable('a'), searchable('an'), searchable('98'), searchable('987')]).toEqual([false, true, false, true]);
  });

  it('dice hace cuánto vino y separa el nombre', () => {
    const now = new Date(2026, 11, 26);
    expect(visitAgo('2026-12-26T10:00:00', now)).toBe('vino hoy');
    expect(visitAgo('2026-12-25T10:00:00', now)).toBe('vino ayer');
    expect(visitAgo('2026-12-05T10:00:00', now)).toBe('vino hace 3 semanas');
    expect(splitName('ana maría torres paz')).toEqual({ first_name: 'Ana María', last_name: 'Torres Paz' });
  });
});

describe('Buscador de cliente', () => {
  it('muestra los últimos atendidos sin escribir y pone el cursor en el campo', async () => {
    render(<Harness />);
    expect(await screen.findByText('Últimos atendidos')).toBeTruthy();
    expect(await screen.findAllByRole('option')).toHaveLength(2);
    expect(document.activeElement).toBe(await box());
  });

  it('se maneja con flechas y Enter, y Enter no envía el formulario', async () => {
    const onPick = vi.fn();
    const onSubmit = vi.fn();
    const user = userEvent.setup();
    render(<Harness onPick={onPick} onSubmit={onSubmit} />);
    await screen.findAllByRole('option');
    await user.keyboard('{ArrowDown}{ArrowDown}{Enter}');
    expect(onPick).toHaveBeenCalledWith(expect.objectContaining({ id: 'c2' }));
    expect(onSubmit).not.toHaveBeenCalled();
    expect(document.activeElement).toBe(screen.getByTitle('Cambiar cliente'));
  });

  it('descarta la respuesta vieja que llega tarde', async () => {
    let slow: (value: unknown) => void = () => undefined;
    const base = apiGet.getMockImplementation()!;
    apiGet.mockImplementation((url: string, config: any) => (config?.params?.search === 'lu' ? new Promise((resolve) => { slow = resolve; }) : base(url, config)));
    render(<Harness />);
    const input = await box();
    fireEvent.change(input, { target: { value: 'lu' } });
    await waitFor(() => expect(apiGet).toHaveBeenCalledWith('/customers', { params: { pick: 1, search: 'lu' } }));
    fireEvent.change(input, { target: { value: 'nunez' } });
    await waitFor(() => expect((screen.getAllByRole('option')[0])?.textContent).toContain('Rosa Núñez'));
    slow({ data: { data: [luis] } });
    await new Promise((resolve) => setTimeout(resolve, 20));
    expect(screen.queryByText('Luis')).toBeNull();
    expect((screen.getAllByRole('option')[0])?.textContent).toContain('Rosa Núñez');
  });

  it('sin permiso para registrar no ofrece registrar', async () => {
    permissions = [];
    render(<Harness />);
    fireEvent.change(await box(), { target: { value: 'Ana Torres' } });
    expect(await screen.findByText('Nadie con esos datos.')).toBeTruthy();
    expect(screen.queryByText(/Registrar a/)).toBeNull();
  });

  it('en el punto de venta registra en el momento con nombre y celular', async () => {
    const onPick = vi.fn();
    const user = userEvent.setup();
    apiPost.mockImplementation((url: string) => Promise.resolve({ data: url === '/customers' ? { customer: { ...luis, id: 'c9', first_name: 'Ana' } } : { matches: [] } }));
    render(<Harness onPick={onPick} />);
    await user.type(await box(), 'Ana Torres');
    await user.click(await screen.findByText('Registrar a «Ana Torres»'));
    await user.type(await screen.findByLabelText('Celular *'), '999888777{Enter}');
    await waitFor(() => expect(onPick).toHaveBeenCalledWith(expect.objectContaining({ id: 'c9' })));
    expect(apiPost).toHaveBeenCalledWith('/customers', expect.objectContaining({ first_name: 'Ana', last_name: 'Torres', phone: '999888777', quick: 1 }));
  });

  it('si el celular ya es de alguien, ofrece usar a esa persona', async () => {
    const onPick = vi.fn();
    const user = userEvent.setup();
    apiPost.mockImplementation(() => Promise.resolve({ data: { matches: [{ ...nunez, name: 'Rosa Núñez', by: ['celular'] }] } }));
    render(<Harness onPick={onPick} />);
    await user.type(await box(), 'Ana Torres');
    await user.click(await screen.findByText('Registrar a «Ana Torres»'));
    await user.type(await screen.findByLabelText('Celular *'), '987654321{Enter}');
    await user.click(await screen.findByRole('button', { name: 'Usar a Rosa' }));
    expect(onPick).toHaveBeenCalledWith(expect.objectContaining({ id: 'c1' }));
    expect(apiPost).not.toHaveBeenCalledWith('/customers', expect.anything());
  });
});

describe('Agendar', () => {
  it('repite lo último en cuatro toques', async () => {
    const { onSaved, user } = await openForm();
    await user.click(await screen.findByRole('option', { name: /Rosa/ }));
    await user.click(await screen.findByRole('button', { name: 'Repetir lo último: Corte con Ana' }));
    await user.click(await screen.findByRole('button', { name: '10:00' }));
    await user.click(screen.getByRole('button', { name: 'Agendar' }));
    await waitFor(() => expect(onSaved).toHaveBeenCalled());
    expect(apiPost).toHaveBeenCalledWith('/appointments', expect.objectContaining({ customer_id: 'c1', service_id: 's1', professional_id: 'p1', branch_id: 'b1', starts_at: `${today}T10:00` }));
  });

  it('se agenda solo con el teclado', async () => {
    const { onSaved, user } = await openForm();
    await screen.findAllByRole('option');
    await waitFor(async () => expect(document.activeElement).toBe(await box()));
    await user.keyboard('{ArrowDown}{Enter}');
    await waitFor(() => expect(document.activeElement).toBe(screen.getByRole('button', { name: /Repetir lo último/ })));
    await user.keyboard('{Enter}');
    await waitFor(() => expect(document.activeElement).toBe(screen.getByRole('button', { name: '10:00' })));
    await user.keyboard('{Enter}');
    expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Agendar' }));
    await user.keyboard('{Enter}');
    await waitFor(() => expect(onSaved).toHaveBeenCalled());
  });

  it('si ese día no hay horas, repetir salta al primer día con horas', async () => {
    const next = addDays(today, 3);
    const free = availability({});
    availability = (params) => (params.date === next ? free : { professionals: [{ professional: { id: 'p1', display_name: 'Ana' }, slots: [], busy: [] }], next_days: [{ date: next, count: 2 }], offers: {} });
    const { user } = await openForm();
    await user.click(await screen.findByRole('option', { name: /Rosa/ }));
    await user.click(await screen.findByRole('button', { name: /Repetir lo último/ }));
    expect(await screen.findByRole('button', { name: '10:00' })).toBeTruthy();
    expect((document.querySelector(`[data-day-chip="${next}"]`))?.getAttribute('aria-pressed')).toBe('true');
  });

  it('muestra el precio tachado de la hora con descuento', async () => {
    const { user } = await openForm({ service_id: 's1', customer: nunez });
    await user.click(await screen.findByRole('button', { name: /11:00/ }));
    const summary = document.querySelector('[data-picked-summary]') as HTMLElement;
    expect(within(summary).getByText(/50\.00/).tagName).toBe('S');
    expect((summary)?.textContent).toContain('40.00');
    expect((summary)?.textContent).toContain('−20%');
  });

  it('desde una casilla llegan elegidas la hora y la persona', async () => {
    const { onSaved, user } = await openForm({ date: today, time: '10:00', professional_id: 'p1', branch_id: 'b1' });
    await user.click(await screen.findByRole('option', { name: /Rosa/ }));
    await user.click(await screen.findByRole('button', { name: /Repetir lo último/ }));
    await waitFor(() => expect((screen.getByRole('button', { name: '10:00' }))?.getAttribute('aria-pressed')).toBe('true'));
    await user.click(screen.getByRole('button', { name: 'Agendar' }));
    await waitFor(() => expect(onSaved).toHaveBeenCalled());
  });

  it('no registra a la persona nueva hasta agendar', async () => {
    const { onSaved, user } = await openForm({ service_id: 's1' });
    await user.type(await box(), 'Ana Torres');
    await user.click(await screen.findByText('Registrar a «Ana Torres»'));
    await user.type(await screen.findByLabelText('Celular *'), '999888777{Enter}');
    expect(await screen.findByText('Se registra al agendar.')).toBeTruthy();
    expect(apiPost.mock.calls.map(([url]) => url)).toEqual(['/appointments/customer-duplicates']);
    await user.click(await screen.findByRole('button', { name: '10:00' }));
    await user.click(screen.getByRole('button', { name: 'Agendar' }));
    await waitFor(() => expect(onSaved).toHaveBeenCalled());
    const body = apiPost.mock.calls.find(([url]) => url === '/appointments')![1];
    expect(body.new_customer).toEqual({ first_name: 'Ana', last_name: 'Torres', phone: '999888777' });
    expect(body).not.toHaveProperty('customer_id');
  });

  it('si otra persona toma la hora, conserva lo escrito y trae otras horas', async () => {
    const { onSaved, user } = await openForm({ service_id: 's1', customer: nunez });
    await user.type(await screen.findByPlaceholderText('Indicaciones para la atención'), 'Trae su champú');
    await user.click(await screen.findByRole('button', { name: '10:00' }));
    apiPost.mockRejectedValueOnce({ response: { status: 409, data: { code: 'SLOT_TAKEN', message: 'Ocupado' } } });
    availability = () => ({ professionals: [{ professional: { id: 'p1', display_name: 'Ana' }, slots: ['12:00'], busy: [] }], next_days: [], offers: {} });
    await user.click(screen.getByRole('button', { name: 'Agendar' }));
    expect(await screen.findByText(/se acaban de ocupar/)).toBeTruthy();
    expect(await screen.findByRole('button', { name: '12:00' })).toBeTruthy();
    expect(screen.getByDisplayValue('Trae su champú')).toBeTruthy();
    expect(screen.getByText('Rosa Núñez')).toBeTruthy();
    expect(onSaved).not.toHaveBeenCalled();
  });

  it('pide elegir una hora', async () => {
    await openForm({ service_id: 's1', customer: nunez });
    expect(await screen.findByText('Elige una hora')).toBeTruthy();
  });
});
