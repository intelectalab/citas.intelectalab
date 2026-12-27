import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const { get, post, put, replace, state } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), replace: vi.fn(), state: { query: '', id: undefined as string | undefined } }));

vi.mock('@/lib/axios', () => ({ api: { get, post, put, delete: vi.fn() }, readBranchFocus: () => '' }));
vi.mock('next/navigation', () => {
  const router = { push: vi.fn(), replace };
  return { useRouter: () => router, usePathname: () => '/messages/whatsapp', useSearchParams: () => new URLSearchParams(state.query), useParams: () => (state.id ? { id: state.id } : {}) };
});
vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ user: { id: 'u1', tenant: { vocabulary: { client: 'Paciente', clients: 'Pacientes' } } }, can: () => true, hasModule: () => true, hasFeature: () => true, loading: false }) }));
vi.mock('qrcode', () => ({ default: { toDataURL: () => Promise.resolve('data:image/png;base64,AAAA') } }));

import WhatsAppInbox from '@/features/messages/components/WhatsAppInbox';
import InboxSettingsDrawer from '@/features/messages/components/InboxSettingsDrawer';
import InboxSourcesReport from '@/features/messages/components/InboxSourcesReport';
import MetaInboxSettings from '@/features/settings/components/MetaInboxSettings';
import { filtersFrom, minutesText, queryOf, quickMatches, shortcutOf, timelineOf } from '@/features/messages/inbox';
import type { InboxSettings, WhatsAppConversation, WhatsAppMessage } from '@/features/messages/messages';

const categories = [
  { id: 'c1', name: 'Quiere reservar', color: 'white', is_complaint: false },
  { id: 'c2', name: 'Reclamo', color: 'white', is_complaint: true },
];
const settings: InboxSettings = {
  categories, quick_replies: [{ shortcut: 'horario', body: 'Atendemos de lunes a sábado.' }, { shortcut: 'yape', body: 'Nuestro Yape es del local.' }],
  rules: [{ match_field: 'source', match_value: 'ad', assign_to: 'u2' }, { match_field: 'category', match_value: 'c2', assign_to: 'u1' }], share: 'none',
  shares: [{ value: 'turns', label: 'Repartir por turnos' }, { value: 'least', label: 'A quien tenga menos abiertas' }, { value: 'none', label: 'Dejar sin responsable' }],
  sources: [{ value: 'ad', label: 'Anuncio de Meta' }, { value: 'direct', label: 'Escribió directo' }], channels: [{ value: 'whatsapp', label: 'WhatsApp' }],
  team: [{ id: 'u1', name: 'Andrea' }, { id: 'u2', name: 'Karina' }], colors: ['white', 'black'], limits: { categories: 20, quick_replies: 50, rules: 30 }, links: { microsite: 'https://wa.me/1?text=a', qr: 'https://wa.me/1?text=b' }, can_edit: true,
};
const conversation = (values: Partial<WhatsAppConversation> = {}): WhatsAppConversation => ({
  id: 'k1', channel: 'whatsapp', channel_label: 'WhatsApp', source: 'ad', source_label: 'Anuncio de Meta', source_detail: { headline: 'Limpieza a mitad de precio' }, category_id: 'c1', category_suggested: false, category: categories[0],
  assigned_to: null, assignee: null, phone: '51987654321', contact_name: 'Rosa Huamán', customer: null, status: 'open', status_label: 'Abierta', handoff_reason: null, handoff_summary: null, unread: 2,
  window_open: true, window_ends_at: null, last_inbound_at: '2026-12-26T10:00:00Z', last_message_at: '2026-12-26T10:00:00Z', last: { body: '¿Tienen turno?', direction: 'in', status: 'received' }, ...values,
});
const message = (values: Partial<WhatsAppMessage> = {}): WhatsAppMessage => ({
  id: 'm1', direction: 'in', type: 'text', body: '¿Tienen turno mañana?', template: null, status: 'received', status_label: 'Recibido', by: null, by_assistant: false, error: null, at: '2026-12-26T10:00:00Z', delivered_at: null, read_at: null, media: null, ...values,
});
const thread = (values = {}, can = {}, extra = {}) => ({
  conversation: conversation(values), messages: [message()], assistant: [], notes: [{ id: 'n1', kind: 'note', body: 'Prefiere la tarde', user: 'Karina', created_at: '2026-12-26T10:05:00Z' }], profile: null, team: settings.team,
  consent: 'unknown', status: { state: 'ok', label: 'Conectado', channel: 'whatsapp' }, can: { reply: true, assign: true, note: true, assistant: true, ...can }, ...extra,
});
const inbox = { conversations: [conversation()], counts: { all: 3, mine: 1, unassigned: 1, unanswered: 2, closed: 0 }, next_cursor: null, status: { state: 'ok', label: 'Conectado', channel: 'whatsapp' }, meta: true, can: { reply: true, settings: true, edit: true, all: true, sources: true } };
let current: ReturnType<typeof thread>;

beforeEach(() => {
  [get, post, put, replace].forEach((mock) => mock.mockReset());
  state.query = '';
  state.id = undefined;
  current = thread();
  get.mockImplementation((url: string) => Promise.resolve({ data: url === '/inbox/settings' ? settings : url === '/whatsapp/conversations' ? inbox : url.startsWith('/whatsapp/conversations/') ? current : { data: [] } }));
});

describe('piezas de la bandeja', () => {
  it('los filtros van y vuelven por la dirección', () => {
    const filters = { view: 'mine' as const, category_id: 'c1', source: 'ad', assigned_to: '', channel: '', q: 'rosa' };
    expect(filtersFrom(new URLSearchParams(queryOf(filters)))).toEqual(filters);
    expect(queryOf(filtersFrom(new URLSearchParams('vista=otra')))).toBe('');
  });

  it('mensajes y notas salen en orden, y el atajo se limpia', () => {
    expect(timelineOf([message(), message({ id: 'm2', at: '2026-12-26T10:10:00Z' })], [{ id: 'n1', kind: 'note', body: '', user: null, created_at: '2026-12-26T10:05:00Z' }]).map((i) => i.key)).toEqual(['m-m1', 'n-n1', 'm-m2']);
    expect(shortcutOf('/Ubicación del Local')).toBe('ubicacion-del-local');
    expect(quickMatches('/ho', settings.quick_replies).map((r) => r.shortcut)).toEqual(['horario']);
    expect(quickMatches('hola /ho', settings.quick_replies)).toEqual([]);
    expect([minutesText(null), minutesText(6), minutesText(80)]).toEqual(['—', '6 min', '1 h 20 min']);
  });
});

describe('lista de conversaciones', () => {
  it('muestra categoría, canal y responsable, y las vistas cambian la dirección', async () => {
    render(<WhatsAppInbox />);
    const row = (await screen.findByText('Rosa Huamán')).closest('a')!;
    expect(row.textContent).toContain('Quiere reservar');
    expect(row.textContent).toContain('WhatsApp, sin responsable');
    expect(row.getAttribute('href')).toBe('/messages/whatsapp/k1');
    fireEvent.click(screen.getByRole('button', { name: 'Sin responder 2' }));
    expect(replace).toHaveBeenCalledWith('/messages/whatsapp?vista=unanswered', { scroll: false });
  });

  it('pide la lista con los filtros de la dirección', async () => {
    state.query = 'vista=mine&origen=ad';
    render(<WhatsAppInbox />);
    await screen.findByText('Rosa Huamán');
    expect(get).toHaveBeenCalledWith('/whatsapp/conversations', { params: { view: 'mine', source: 'ad' } });
  });
});

describe('conversación abierta', () => {
  beforeEach(() => { state.id = 'k1'; });

  it('una nota va a notas y nunca a la respuesta, y cada pestaña guarda lo suyo', async () => {
    post.mockResolvedValue({ data: { id: 'n8', kind: 'note', body: 'Ojo: es alérgica', user: 'Ana', created_at: '2026-12-26T22:27:04+00:00' } });
    render(<WhatsAppInbox />);
    fireEvent.change(await screen.findByLabelText('Respuesta'), { target: { value: 'Hola, Rosa' } });
    fireEvent.click(screen.getByRole('button', { name: 'Nota interna' }));
    const note = screen.getByLabelText('Nota interna', { selector: 'textarea' }) as HTMLTextAreaElement;
    expect(note.value).toBe('');
    fireEvent.change(note, { target: { value: 'Ojo: es alérgica' } });
    fireEvent.click(screen.getByRole('button', { name: 'Guardar nota' }));
    await waitFor(() => expect(post).toHaveBeenCalledWith('/whatsapp/conversations/k1/notes', { body: 'Ojo: es alérgica' }));
    expect(post.mock.calls.some(([url]) => String(url).endsWith('/reply'))).toBe(false);
    fireEvent.click(screen.getByRole('button', { name: 'Responder' }));
    expect((screen.getByLabelText('Respuesta') as HTMLTextAreaElement).value).toBe('Hola, Rosa');
  });

  it('lo que se escribe mientras se guarda la nota no se pierde, y la nota aparece al momento', async () => {
    let finish: (value: unknown) => void = () => {};
    post.mockReturnValue(new Promise((resolve) => { finish = resolve; }));
    render(<WhatsAppInbox />);
    await screen.findByLabelText('Respuesta');
    fireEvent.click(screen.getByRole('button', { name: 'Nota interna' }));
    fireEvent.change(screen.getByLabelText('Nota interna', { selector: 'textarea' }), { target: { value: 'Prefiere por la tarde' } });
    fireEvent.click(screen.getByRole('button', { name: 'Guardar nota' }));
    fireEvent.click(screen.getByRole('button', { name: 'Responder' }));
    fireEvent.change(screen.getByLabelText('Respuesta'), { target: { value: 'Te espero' } });
    await act(async () => { finish({ data: { id: 'n9', kind: 'note', body: 'Prefiere por la tarde', user: 'Ana', created_at: '2026-12-26T22:27:04+00:00' } }); });
    expect((screen.getByLabelText('Respuesta') as HTMLTextAreaElement).value).toBe('Te espero');
    expect(await screen.findByText('Prefiere por la tarde')).toBeTruthy();
  });

  it('con / se elige una respuesta rápida desde el teclado, sin enviarla', async () => {
    render(<WhatsAppInbox />);
    const area = await screen.findByLabelText('Respuesta') as HTMLTextAreaElement;
    act(() => area.focus());
    await userEvent.type(area, '/');
    await userEvent.keyboard('{ArrowDown}{Enter}');
    expect(area.value).toBe('Nuestro Yape es del local.');
    expect(post).not.toHaveBeenCalled();
  });

  it('si el envío falla, el texto no se pierde', async () => {
    post.mockRejectedValue({ response: { status: 422, data: { message: 'WhatsApp no respondió.' } } });
    render(<WhatsAppInbox />);
    fireEvent.change(await screen.findByLabelText('Respuesta'), { target: { value: 'Mañana a las 10' } });
    fireEvent.click(screen.getByRole('button', { name: 'Enviar' }));
    expect(await screen.findByText('WhatsApp no respondió.')).toBeTruthy();
    expect((screen.getByLabelText('Respuesta') as HTMLTextAreaElement).value).toBe('Mañana a las 10');
  });

  it('fuera de las 24 horas no deja responder, pero sí dejar una nota', async () => {
    current = thread({ window_open: false });
    render(<WhatsAppInbox />);
    expect(await screen.findByText(/Pasaron más de 24 horas/)).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Enviar' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Nota interna' }));
    expect(screen.getByLabelText('Nota interna', { selector: 'textarea' })).toBeTruthy();
  });

  it('tocar la categoría sugerida la confirma y tocar la elegida la quita', async () => {
    current = thread({ category_suggested: true });
    put.mockImplementation(() => { current = thread(); return Promise.resolve({ data: current }); });
    render(<WhatsAppInbox />);
    const group = await screen.findByRole('group', { name: 'Categoría de la conversación' });
    fireEvent.click(within(group).getByRole('button', { name: 'Quiere reservar' }));
    await waitFor(() => expect(put).toHaveBeenLastCalledWith('/whatsapp/conversations/k1', { category_id: 'c1' }));
    await waitFor(() => expect(screen.queryByText(/La sugirió la IA/)).toBeNull());
    await waitFor(() => expect((within(group).getByRole('button', { name: 'Quiere reservar' }) as HTMLButtonElement).disabled).toBe(false));
    fireEvent.click(within(group).getByRole('button', { name: 'Quiere reservar' }));
    await waitFor(() => expect(put).toHaveBeenLastCalledWith('/whatsapp/conversations/k1', { category_id: null }));
  });

  it('un reclamo no ofrece la IA, y quien no asigna solo puede tomarla', async () => {
    current = thread({ category_id: 'c2', category: categories[1] }, { assign: false });
    put.mockResolvedValue({ data: current });
    render(<WhatsAppInbox />);
    fireEvent.click(await screen.findByRole('button', { name: 'Atenderla yo' }));
    await waitFor(() => expect(put).toHaveBeenCalledWith('/whatsapp/conversations/k1', { assigned_to: 'u1' }));
    expect(screen.queryByRole('button', { name: 'Que responda la IA' })).toBeNull();
    expect(screen.queryByRole('combobox', { name: 'Responsable' })?.closest('[data-assignee]') ?? null).toBeNull();
  });

  it('quien no tiene ficha se registra desde aquí, y sin ficha no se agenda', async () => {
    render(<WhatsAppInbox />);
    expect(await screen.findByText('Todavía no tiene ficha.')).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Agendar cita' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Registrar paciente' }));
    const form = await waitFor(() => document.querySelector('[data-quick-customer]') as HTMLElement);
    expect((form.querySelector('#qc-first') as HTMLInputElement).value).toContain('Rosa');
    expect(within(form).getByDisplayValue('987654321')).toBeTruthy();
  });
});

describe('categorías y reparto', () => {
  it('se abre en panel lateral, quita la regla de la categoría que se borra y guarda el orden', async () => {
    const saved = vi.fn();
    put.mockResolvedValue({ data: settings });
    render(<InboxSettingsDrawer isOpen settings={settings} onClose={() => undefined} onSaved={saved} />);
    expect(screen.getByRole('dialog', { name: 'Categorías y reparto' })).toBeTruthy();
    expect(document.querySelectorAll('[data-rule]')).toHaveLength(2);
    fireEvent.click(screen.getByRole('button', { name: 'Quitar Reclamo' }));
    expect(document.querySelectorAll('[data-rule]')).toHaveLength(1);
    fireEvent.change(screen.getByLabelText('Nueva categoría'), { target: { value: 'Convenios' } });
    fireEvent.click(screen.getByRole('button', { name: 'Guardar' }));
    expect(await screen.findByText(/Toca «Agregar» para sumar la categoría/)).toBeTruthy();
    expect(put).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('button', { name: 'Agregar' }));
    fireEvent.click(screen.getByRole('button', { name: 'Guardar' }));
    await waitFor(() => expect(saved).toHaveBeenCalled());
    const body = put.mock.calls[0][1];
    expect(body.categories.map((c: { name: string }) => c.name)).toEqual(['Quiere reservar', 'Convenios']);
    expect(body.rules).toEqual([settings.rules[0]]);
  });
});

describe('de dónde llegan', () => {
  it('muestra el costo por visita y anota lo invertido en panel lateral', async () => {
    const row = { conversations: 4, bookings: 2, booked_rate: 50, attended: 2, sales: 300 };
    get.mockResolvedValue({ data: { period: 'month', periods: [{ value: 'month', label: 'Este mes' }], months: ['2026-12'], from: '2026-12-01', to: '2026-12-31', currency: 'PEN', money: true, branch: null, can: { spend: true }, totals: row, sources: [{ source: 'ad', label: 'Anuncio de Meta', ...row, invested: 50, cost_per_visit: 25 }, { source: 'direct', label: 'Escribió directo', ...row, invested: null, cost_per_visit: null }], ads: [], spend: { '2026-12': { ad: '50.00' } }, team: [{ id: 'u1', name: 'Andrea', open: 1, replies: 3, minutes: 6 }] } });
    put.mockResolvedValue({ data: { ok: true } });
    render(<InboxSourcesReport />);
    expect((await screen.findAllByText(/25\.00/)).length).toBeGreaterThan(0);
    expect(screen.getAllByText('Sin inversión').length).toBeGreaterThan(0);
    fireEvent.click(screen.getByRole('button', { name: 'Anotar lo invertido' }));
    fireEvent.change(screen.getByLabelText(/Escribió directo/), { target: { value: '12.5' } });
    fireEvent.click(screen.getByRole('button', { name: 'Guardar' }));
    await waitFor(() => expect(put).toHaveBeenCalledTimes(1));
    expect(put).toHaveBeenCalledWith('/inbox/spend', { source: 'direct', month: '2026-12', amount: '12.5' });
  });
});

describe('Instagram y Messenger', () => {
  it('viene sin conectar y se conecta en un panel lateral', async () => {
    const meta = { connected: false, page_id: '', instagram_id: null, page_name: null, token_saved: null, app_secret_saved: null, verify_token: null, tested_at: null, test_ok: null, test_message: null, webhook_url: 'https://x.test/api/webhooks/meta/1', can_edit: true };
    get.mockResolvedValue({ data: meta });
    put.mockResolvedValue({ data: { ...meta, connected: true, page_id: '12345', verify_token: 'palabra' } });
    render(<MetaInboxSettings />);
    expect(await screen.findByText('Sin conectar')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Conectar' }));
    expect(screen.getByRole('dialog', { name: 'Conectar Instagram y Messenger' })).toBeTruthy();
    fireEvent.change(screen.getByLabelText(/Identificador de tu página/), { target: { value: '12345' } });
    fireEvent.change(screen.getByLabelText(/Token de la página/), { target: { value: 'token-falso' } });
    fireEvent.change(screen.getByLabelText(/Clave secreta/), { target: { value: 'clave-falsa' } });
    fireEvent.click(screen.getByRole('button', { name: 'Guardar' }));
    await waitFor(() => expect(put).toHaveBeenCalledWith('/messaging/meta', { page_id: '12345', instagram_id: null, token: 'token-falso', app_secret: 'clave-falsa' }));
    expect(await screen.findByText('palabra')).toBeTruthy();
  });
});
