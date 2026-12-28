import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const { get, post, put, push, replace, state } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), push: vi.fn(), replace: vi.fn(), state: { query: '', id: undefined as string | undefined } }));

vi.mock('@/lib/axios', () => ({ api: { get, post, put, delete: vi.fn() }, readBranchFocus: () => '' }));
vi.mock('next/navigation', () => {
  const router = { push, replace };
  return { useRouter: () => router, usePathname: () => '/admin/inbox', useSearchParams: () => new URLSearchParams(state.query), useParams: () => (state.id ? { id: state.id } : {}) };
});
vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ user: { id: 'u1', is_saas_admin: true }, can: () => true, hasModule: () => true, hasFeature: () => true, loading: false }) }));

import SiteChat from '@/features/web/components/SiteChat';
import PlatformInboxPage from '@/features/platform-inbox/components/PlatformInboxPage';
import { blockedReason, fillTemplate, personOf, type PlatformConversation, type PlatformInboxSettings, type PlatformThread } from '@/features/platform-inbox/platformInbox';

const category = { id: 'c1', name: 'Pregunta', color: 'white', is_complaint: false };
const settings: PlatformInboxSettings = {
  categories: [category], quick_replies: [{ shortcut: 'precios', body: 'Los planes están en la página.' }], rules: [], share: 'none',
  shares: [{ value: 'none', label: 'Dejar sin responsable' }], sources: [{ value: 'web', label: 'Chat de la página' }], channels: [{ value: 'whatsapp', label: 'WhatsApp' }],
  team: [{ id: 'u1', name: 'Ana' }], colors: ['white'], limits: { categories: 20, quick_replies: 50, rules: 30 }, links: { microsite: null, qr: null }, can_edit: true, ai: true, ai_ready: true, sending: false,
};
const conversation = (values: Partial<PlatformConversation> = {}): PlatformConversation => ({
  id: 'k1', channel: 'whatsapp', channel_label: 'WhatsApp', contact_name: 'Rosa Huamán', phone: '51987654321', email: null, status: 'open', status_label: 'Abierta', handoff_reason: null, unread: 1, window_open: true, window_ends_at: null,
  last_inbound_at: '2026-12-26T10:00:00Z', last_message_at: '2026-12-26T10:00:00Z', source: 'direct', source_label: 'Escribió directo', source_detail: null, category_suggested: false, category: null, assignee: null, ai_enabled: true, lead: null, tenant: null,
  last: { body: '¿Cuánto cuesta?', direction: 'in', status: 'received' }, ...values,
});
const thread = (values: Partial<PlatformConversation> = {}, contact: Partial<PlatformThread['conversation']['contact']> = {}): PlatformThread => ({
  conversation: { ...conversation(values), contact: { lead: null, tenant: null, matches: [], ...contact } },
  messages: [{ id: 'm1', direction: 'in', body: '¿Cuánto cuesta?', template: null, status: 'received', status_label: 'Recibido', by: null, by_assistant: false, error: null, at: '2026-12-26T10:00:00Z' }],
  notes: [],
});
const serve = (current: PlatformThread, extra: Partial<PlatformInboxSettings> = {}) => get.mockImplementation((url: string) => {
  if (url === '/admin/inbox') return Promise.resolve({ data: { conversations: [conversation()], counts: { all: 1, mine: 0, unassigned: 1, unanswered: 1, closed: 0 }, next_cursor: null, settings: { ...settings, ...extra } } });
  if (url === '/admin/inbox/options') return Promise.resolve({ data: { whatsapp: true, business_types: [], templates: [{ name: 'retomar', language: 'es', body: 'Hola {{1}}, ¿seguimos con {{2}}?', params: 2 }] } });
  if (url.startsWith('/admin/inbox/')) return Promise.resolve({ data: current });
  return Promise.reject(new Error(url));
});
const q = (selector: string) => document.querySelector(selector) as HTMLElement;

beforeEach(() => {
  [get, post, put, push, replace].forEach((mock) => mock.mockReset());
  state.query = '';
  state.id = undefined;
  sessionStorage.clear();
  Element.prototype.scrollIntoView = vi.fn();
});

describe('bandeja de la plataforma', () => {
  it('lista las conversaciones, cuenta las vistas y manda los filtros a la API', async () => {
    state.query = 'vista=unanswered&categoria=c1';
    serve(thread());
    render(<PlatformInboxPage />);
    await screen.findByText('Rosa Huamán');
    expect(q('[data-view="unanswered"]').textContent).toContain('1');
    expect(get).toHaveBeenCalledWith('/admin/inbox', { params: { view: 'unanswered', category: 'c1' } });
    await userEvent.click(q('[data-view="mine"]'));
    expect(replace).toHaveBeenCalled();
  });

  it('la IA deja la propuesta escrita y no la envía', async () => {
    state.id = 'k1';
    serve(thread());
    post.mockResolvedValue({ data: { text: 'El plan está publicado en la página.', handoff: false, reason: null } });
    render(<PlatformInboxPage />);
    await userEvent.click(await screen.findByText('Que la IA proponga'));
    await waitFor(() => expect((screen.getByLabelText('Respuesta') as HTMLTextAreaElement).value).toBe('El plan está publicado en la página.'));
    expect(q('[data-proposed]')).not.toBeNull();
    expect(post.mock.calls.map(([url]) => url)).toEqual(['/admin/inbox/k1/suggestion']);
  });

  it('si la IA no debe responder, lo dice y no escribe nada', async () => {
    state.id = 'k1';
    serve(thread());
    post.mockResolvedValue({ data: { text: '', handoff: true, reason: 'Pide hablar con una persona.' } });
    render(<PlatformInboxPage />);
    await userEvent.click(await screen.findByText('Que la IA proponga'));
    await screen.findByText('Pide hablar con una persona.');
    expect((screen.getByLabelText('Respuesta') as HTMLTextAreaElement).value).toBe('');
  });

  it('con la IA apagada no aparece el botón', async () => {
    state.id = 'k1';
    serve(thread(), { ai: false });
    render(<PlatformInboxPage />);
    await screen.findByText('Atenderla yo');
    expect(screen.queryByText('Que la IA proponga')).toBeNull();
  });

  it('fuera de las 24 horas solo deja mandar una plantilla', async () => {
    state.id = 'k1';
    serve(thread({ window_open: false }));
    post.mockResolvedValue({ data: { ...thread({ window_open: false }), sent: true, message: 'Mensaje enviado.' } });
    render(<PlatformInboxPage />);
    await waitFor(() => expect(q('[data-blocked]')).not.toBeNull());
    expect(screen.queryByLabelText('Respuesta')).toBeNull();
    await userEvent.click(q('[data-open-template]'));
    const form = await waitFor(() => { const found = q('[data-template-form]'); expect(found).not.toBeNull(); return found; });
    await userEvent.click(within(form).getByText('Elige la plantilla'));
    await userEvent.click(await screen.findByText('retomar (es)'));
    fireEvent.change(within(form).getByLabelText('Dato 2'), { target: { value: 'tu prueba' } });
    expect(q('[data-template-preview]').textContent).toBe('Hola Rosa, ¿seguimos con tu prueba?');
    await userEvent.click(q('[data-send-template]'));
    await waitFor(() => expect(post).toHaveBeenCalledWith('/admin/inbox/k1/messages', { template: { name: 'retomar', language: 'es', params: ['Rosa', 'tu prueba'] } }));
  });

  it('pasa la conversación al CRM y después abre su ficha', async () => {
    state.id = 'k1';
    serve(thread());
    post.mockResolvedValue({ data: { ...thread({}, { lead: { id: 'l9', name: 'Rosa Huamán', business: 'Spa Rosa', stage: 'new', stage_label: 'Nuevo' } }), lead_id: 'l9' } });
    render(<PlatformInboxPage />);
    await waitFor(() => expect(q('[data-to-crm]')).not.toBeNull());
    await userEvent.click(q('[data-to-crm]'));
    fireEvent.change(await screen.findByLabelText('Negocio'), { target: { value: 'Spa Rosa' } });
    await userEvent.click(q('[data-save-lead]'));
    await waitFor(() => expect(q('[data-open-crm]')?.getAttribute('href')).toBe('/admin/funnel/l9'));
    expect(post).toHaveBeenCalledWith('/admin/inbox/k1/lead', { name: 'Rosa Huamán', phone: '51987654321', email: null, business: 'Spa Rosa', business_type: null });
  });

  it('si el envío falla, muestra la razón y conserva lo escrito', async () => {
    state.id = 'k1';
    serve(thread());
    post.mockResolvedValue({ data: { ...thread(), sent: false, message: 'Meta no aceptó el mensaje.' } });
    render(<PlatformInboxPage />);
    fireEvent.change(await screen.findByLabelText('Respuesta'), { target: { value: 'Hola Rosa' } });
    await userEvent.click(q('[data-send-reply]'));
    await screen.findByText('Meta no aceptó el mensaje.');
    expect((screen.getByLabelText('Respuesta') as HTMLTextAreaElement).value).toBe('Hola Rosa');
  });

  it('nombra a la persona y completa las plantillas', () => {
    expect(personOf(conversation({ contact_name: null, phone: '', email: null, channel_label: 'Instagram' }))).toBe('Persona de Instagram');
    expect(blockedReason(conversation({ window_open: false, channel: 'instagram', channel_label: 'Instagram' }))).toContain('Instagram no deja');
    expect(fillTemplate('Hola {{1}} {{2}}', ['Ana', ''])).toBe('Hola Ana {{2}}');
  });
});

describe('chat de la página', () => {
  const site = { product_name: 'CitasPro360', faq: [], chat: { greeting: 'Hola' }, whatsapp: null } as unknown as Parameters<typeof SiteChat>[0]['site'];

  it('después de dejar los datos conversa con el equipo y el asistente deja de contestar', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    try {
      const team = { id: 'a2', from: 'team', name: 'Ana', text: 'Hola, soy Ana', at: null };
      let list = [{ id: 'a1', from: 'bot', name: null, text: 'Hola', at: null }] as Record<string, unknown>[];
      get.mockImplementation(() => Promise.resolve({ data: { messages: list } }));
      post.mockImplementation((url: string) => {
        if (url === '/web/chat') return Promise.resolve({ data: { message: 'Gracias', token: 'tok' } });
        list = [...list, { id: 'a3', from: 'me', name: null, text: '¿Cuánto cuesta?', at: null }];
        return Promise.resolve({ data: { messages: list } });
      });
      render(<SiteChat site={site} plans={[]} businessTypes={[]} />);
      fireEvent.click(q('[data-site-chat-open]'));
      fireEvent.click(q('[data-site-chat-person]'));
      fireEvent.change(screen.getByLabelText('Tu nombre'), { target: { value: 'Rosa' } });
      fireEvent.change(screen.getByLabelText('Tu WhatsApp'), { target: { value: '987654321' } });
      fireEvent.submit(q('[data-site-chat-lead]'));
      await screen.findByLabelText('Escribe tu mensaje');
      expect(screen.getAllByText('Hola')).toHaveLength(1);
      list = [...list, team];
      await act(async () => { await vi.advanceTimersByTimeAsync(5200); });
      await screen.findByText('Hola, soy Ana');
      fireEvent.change(screen.getByLabelText('Escribe tu mensaje'), { target: { value: '¿Cuánto cuesta?' } });
      fireEvent.click(screen.getByLabelText('Enviar'));
      await screen.findByText('¿Cuánto cuesta?');
      await act(async () => { await vi.advanceTimersByTimeAsync(600); });
      expect(post).toHaveBeenLastCalledWith('/web/chat/messages', { text: '¿Cuánto cuesta?' }, { headers: { 'X-Chat-Token': 'tok' } });
      expect(q('[data-site-chat-messages]').textContent).not.toContain('S/');
      expect(screen.getAllByText('Hola, soy Ana')).toHaveLength(1);
    } finally {
      vi.useRealTimers();
    }
  });
});
