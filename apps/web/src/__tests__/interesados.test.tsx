import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, renderHook, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const { get, post, put, replace, state } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), replace: vi.fn(), state: { query: '', admin: true } }));

vi.mock('@/lib/axios', () => ({ api: { get, post, put, delete: vi.fn() }, readBranchFocus: () => '' }));
vi.mock('next/navigation', () => {
  const router = { push: vi.fn(), replace };
  return { useRouter: () => router, usePathname: () => '/admin/funnel', useSearchParams: () => new URLSearchParams(state.query), useParams: () => ({}) };
});
vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ user: { id: 'u1', is_saas_admin: state.admin, is_saas_support: !state.admin, tenant: null }, can: () => true, hasModule: () => true, hasFeature: () => true, loading: false }) }));

import FunnelPage from '@/features/web/admin/FunnelPage';
import LeadDetail from '@/features/web/admin/LeadDetail';
import { fillText, isLate, waLink, type Lead } from '@/features/web/admin/leads';
import { useMenu } from '@/app/components/layout/menu';

const lead = (values: Partial<Lead> = {}): Lead => ({
  id: 'l1', name: 'Rosa Quispe', email: 'rosa@correo.test', phone: '987654321', business: 'Barbería Norte', business_type: 'salon', business_type_name: 'Salón', professionals: 4,
  source: 'demo', source_label: 'Página de demostración', utm: {}, heard_from_label: null, stage: 'new', stage_label: 'Nuevo', coupon: null, lost_reason: null, tenant_id: null, tenant_name: null,
  trial_at: null, paid_at: null, created_at: '2026-12-26T10:00:00+00:00', notes: 0, channel: 'demo', channel_label: 'Página de demostración', owner_id: null, owner_name: null, plan_id: 'p1', plan_name: 'Profesional',
  monthly_value: '299.00', currency_symbol: 'S/', demo_at: null, demo_preferred_on: null, demo_preferred_slot: null, demo_preferred_text: null, stage_since: '2026-12-26T10:00:00+00:00', days_in_stage: 2,
  score: 65, interest: 'hot', interest_label: 'Caliente', score_reasons: ['Pidió una demostración'], moves: ['contacted', 'demo', 'lost'], next_task: null, ...values,
});

const options = {
  stages: [], sources: [], heard_from: [], business_types: [], channels: [], owners: [{ value: 'u1', label: 'Ana', admin: true, phone: true }], lost_reasons: ['Precio', 'Otro'],
  plans: [{ value: 'p1', label: 'Profesional', price_monthly: 299, price_yearly: 2990, symbol: 'S/' }],
};
const column = (stage: string, label: string, items: Lead[] = [], extra = {}) => ({ stage, label, count: items.length, value: '0.00', items, next_cursor: null, ...extra });
const board = (items = [lead()], extra = {}) => ({
  ready: true, ...options, summary: { open: 1, monthly_value: '299.00', currency_symbol: 'S/', late_tasks: 2, without_task: 1, paid_rate: 12.5, paid_days: 90 },
  columns: [column('new', 'Nuevo', items, extra), column('contacted', 'Contactado'), column('demo', 'Demostración'), column('trial', 'En prueba'), column('paid', 'Pagó'), column('lost', 'Perdido')],
});
const detail = (values: Partial<Lead> = {}, writing = {}) => ({
  lead: lead(values), events: [], next_cursor: null, tasks: [], proposals: [], ...options,
  writing: { whatsapp: true, window: false, email: true, product: 'CitasPro360', templates: [], texts: [{ name: 'Saludo', body: 'Hola, {nombre}, de {negocio}. Soy de {producto}.' }], ...writing },
});
const col = (stage: string) => document.querySelector(`[data-lead-column="${stage}"]`) as HTMLElement;

beforeEach(() => {
  [get, post, put, replace].forEach((mock) => mock.mockReset());
  state.query = '';
  state.admin = true;
  get.mockResolvedValue({ data: board() });
});

describe('tablero de interesados', () => {
  it('se mueve con el teclado, manda la etapa de origen y la tarjeta cambia de columna', async () => {
    put.mockResolvedValue({ data: detail({ stage: 'contacted', stage_label: 'Contactado' }) });
    render(<FunnelPage />);
    const move = await screen.findByLabelText('Mover a Rosa Quispe a otra etapa');
    act(() => move.focus());
    await userEvent.keyboard('{Enter}{ArrowDown}{Enter}');
    await waitFor(() => expect(put).toHaveBeenCalled());
    expect(put.mock.calls[0][0]).toBe('/admin/web/leads/l1/stage');
    expect(put.mock.calls[0][1].from).toBe('new');
    await waitFor(() => expect(within(col('contacted')).getByText('Barbería Norte')).toBeTruthy());
    expect(within(col('new')).queryByText('Barbería Norte')).toBeNull();
  });

  it('se arrastra solo a etapas permitidas', async () => {
    put.mockResolvedValue({ data: detail({ stage: 'demo' }) });
    render(<FunnelPage />);
    const card = (await screen.findByText('Barbería Norte')).closest('article') as HTMLElement;
    const dataTransfer = { setData: vi.fn(), getData: () => 'l1', effectAllowed: '', dropEffect: '' };
    fireEvent.dragStart(card, { dataTransfer });
    fireEvent.drop(col('paid'), { dataTransfer });
    expect(put).not.toHaveBeenCalled();
    fireEvent.dragStart(card, { dataTransfer });
    fireEvent.drop(col('demo'), { dataTransfer });
    await waitFor(() => expect(put.mock.calls[0]?.[1]).toMatchObject({ stage: 'demo', from: 'new' }));
  });

  it('si otra persona ya la movió, lo dice y vuelve a cargar el tablero', async () => {
    put.mockRejectedValue({ response: { status: 409, data: { message: 'Otra persona ya movió a Rosa Quispe: ahora está en «Contactado».' } } });
    render(<FunnelPage />);
    const move = await screen.findByLabelText('Mover a Rosa Quispe a otra etapa');
    const before = get.mock.calls.length;
    await userEvent.click(move);
    await userEvent.click(await screen.findByRole('option', { name: 'Contactado' }));
    expect(await screen.findByText(/Otra persona ya movió/)).toBeTruthy();
    expect(get.mock.calls.length).toBeGreaterThan(before);
  });

  it('perder pide el motivo antes de guardar', async () => {
    put.mockResolvedValue({ data: detail({ stage: 'lost' }) });
    render(<FunnelPage />);
    await userEvent.click(await screen.findByLabelText('Mover a Rosa Quispe a otra etapa'));
    await userEvent.click(await screen.findByRole('option', { name: 'Perdido' }));
    expect(put).not.toHaveBeenCalled();
    const dialog = await screen.findByRole('dialog');
    await userEvent.click(within(dialog).getByLabelText('Motivo'));
    await userEvent.click(await screen.findByRole('option', { name: 'Precio' }));
    await userEvent.click(within(dialog).getByRole('switch'));
    await userEvent.click(within(dialog).getByRole('button', { name: 'Marcar como perdido' }));
    await waitFor(() => expect(put.mock.calls[0]?.[1]).toEqual({ stage: 'lost', from: 'new', reason: 'Precio', detail: '', remind: true }));
  });

  it('«Ver más» suma las que faltan', async () => {
    get.mockResolvedValueOnce({ data: board([lead()], { count: 2, next_cursor: 'c1' }) });
    render(<FunnelPage />);
    const more = await screen.findByText('Ver más (quedan 1)');
    get.mockResolvedValueOnce({ data: { ...board(), columns: [column('new', 'Nuevo', [lead({ id: 'l2', business: 'Spa Sur' })], { count: 2 })] } });
    await userEvent.click(more);
    expect(await screen.findByText('Spa Sur')).toBeTruthy();
    expect(get.mock.calls.at(-1)?.[1].params).toMatchObject({ stage: 'new', cursor: 'c1' });
    expect(screen.getByText('Barbería Norte')).toBeTruthy();
  });

  it('exportar y los ajustes solo se ven siendo administrador', async () => {
    state.admin = false;
    const { unmount } = render(<FunnelPage />);
    await screen.findByText('Barbería Norte');
    expect(screen.queryByText('Exportar')).toBeNull();
    expect(screen.queryByText('Quién recibe los pedidos')).toBeNull();
    unmount();
    state.admin = true;
    render(<FunnelPage />);
    expect(await screen.findByText('Exportar')).toBeTruthy();
  });
});

describe('tareas', () => {
  it('se separan por vencimiento y «Hecha» las termina', async () => {
    state.query = 'vista=tareas';
    const task = { id: 't1', lead_id: 'l1', lead_name: 'Rosa Quispe', lead_business: 'Barbería Norte', lead_type: null, title: 'Llamar', due_at: '2026-12-20T15:00:00+00:00', owner_id: null, owner_name: null, done_at: null, created_by: null };
    get.mockImplementation((url: string, config?: { params?: { due?: string } }) => Promise.resolve({ data: url === '/admin/web/lead-tasks' ? { items: config?.params?.due === 'overdue' ? [task] : [], next_cursor: null, counts: { overdue: 1, today: 0, next: 0 } } : board() }));
    put.mockResolvedValue({ data: {} });
    render(<FunnelPage />);
    await userEvent.click(await screen.findByRole('button', { name: 'Marcar hecha: Llamar, Rosa Quispe' }));
    expect(put).toHaveBeenCalledWith('/admin/web/lead-tasks/t1', { done: true });
    expect(screen.getByText('Vencidas (1)')).toBeTruthy();
  });
});

describe('ficha', () => {
  it('la propuesta muestra el importe que calcula el servidor y entrega el enlace', async () => {
    get.mockResolvedValue({ data: detail() });
    const quote = { plan_id: 'p1', plan_name: 'Profesional', cycle: 'monthly', price: '299.00', discount: '59.80', amount: '239.20', currency: 'PEN', currency_symbol: 'S/', coupon_text: '20 %' };
    post.mockImplementation((_url: string, body: { preview?: boolean }) => Promise.resolve({ data: body.preview ? quote : { ...quote, id: 'x', url: 'https://sitio.test/register?propuesta=abc', expires_at: '2027-01-10T10:00:00Z', sent: true, message: 'Enlace listo para copiar.' } }));
    render(<LeadDetail id="l1" />);
    await userEvent.click(await screen.findByText('Enviar propuesta'));
    expect(await screen.findByText('S/ 239.20')).toBeTruthy();
    await userEvent.click(screen.getByRole('button', { name: 'Crear propuesta' }));
    expect(await screen.findByDisplayValue('https://sitio.test/register?propuesta=abc')).toBeTruthy();
    expect(post.mock.calls.at(-1)?.[1]).not.toHaveProperty('amount');
  });

  it('fuera de las 24 horas no ofrece texto libre y deja anotar lo escrito a mano', async () => {
    get.mockResolvedValue({ data: detail() });
    post.mockResolvedValue({ data: detail({ stage: 'contacted' }) });
    render(<LeadDetail id="l1" />);
    await userEvent.click(await screen.findByRole('button', { name: 'WhatsApp' }));
    expect(screen.queryByText('Enviar WhatsApp')).toBeNull();
    await userEvent.click(screen.getByLabelText('Usar un texto guardado'));
    await userEvent.click(await screen.findByRole('option', { name: 'Saludo' }));
    expect((screen.getByLabelText('Mensaje') as HTMLTextAreaElement).value).toBe('Hola, Rosa, de Barbería Norte. Soy de CitasPro360.');
    await userEvent.click(screen.getByText('Ya le escribí: anotarlo'));
    expect(post.mock.calls[0][1]).toMatchObject({ kind: 'whatsapp', manual: true });
  });

  it('quien está en prueba solo ofrece pasar a perdido y no manda propuestas', async () => {
    get.mockResolvedValue({ data: detail({ stage: 'trial', stage_label: 'En prueba', tenant_id: 't', tenant_name: 'Barbería', moves: ['lost'] }) });
    render(<LeadDetail id="l1" />);
    await userEvent.click(await screen.findByLabelText('Mover a otra etapa'));
    expect((await screen.findAllByRole('option')).map((o) => o.textContent)).toEqual(['Perdido']);
    expect(screen.queryByText('Enviar propuesta')).toBeNull();
  });

  it('quien ya está en Demostración puede fijar o cambiar la fecha', async () => {
    get.mockResolvedValue({ data: detail({ stage: 'demo', stage_label: 'Demostración', demo_at: null, moves: ['new', 'contacted', 'lost'] }) });
    const { unmount } = render(<LeadDetail id="l1" />);
    expect(await screen.findByRole('button', { name: 'Fijar demostración' })).toBeTruthy();
    unmount();
    get.mockResolvedValue({ data: detail({ stage: 'demo', stage_label: 'Demostración', demo_at: '2026-12-30T15:00:00+00:00', moves: ['new', 'contacted', 'lost'] }) });
    render(<LeadDetail id="l1" />);
    expect(await screen.findByRole('button', { name: 'Cambiar demostración' })).toBeTruthy();
  });
});

it('los textos se completan, el celular lleva el código del país y lo vencido se cuenta por día', () => {
  expect(fillText('{nombre} {negocio}', lead({ business: null }), 'X')).toBe('Rosa tu negocio');
  expect(waLink('987 654 321')).toBe('https://wa.me/51987654321');
  expect(isLate(new Date().toISOString())).toBe(false);
  expect(isLate(new Date(Date.now() - 86400000).toISOString())).toBe(true);
});

it('Interesados se ve en el menú de todo el equipo de la plataforma', () => {
  state.admin = false;
  const { result } = renderHook(() => useMenu());
  expect(result.current.groups.flatMap(({ items }) => items.map((item) => item.href))).toContain('/admin/funnel');
});
