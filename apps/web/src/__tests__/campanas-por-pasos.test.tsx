import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';

const { get, put, post, push, query } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), post: vi.fn(), push: vi.fn(), query: { value: '' } }));
vi.mock('@/lib/axios', () => ({ api: { get, put, post, delete: vi.fn() } }));
vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ can: () => true, hasModule: () => true, user: null }) }));
const router = { push, replace: vi.fn() };
vi.mock('next/navigation', () => ({ useRouter: () => router, usePathname: () => '/campaigns/new', useSearchParams: () => new URLSearchParams(query.value), useParams: () => ({ id: 'c1' }) }));
vi.mock('@/features/messages/components/MessageFields', () => ({ default: ({ idPrefix, subject, onSubject, body, onBody }: Record<string, never>) => <><input aria-label={`asunto ${idPrefix}`} value={subject} onChange={(e) => (onSubject as (v: string) => void)(e.target.value)} /><textarea aria-label={`mensaje ${idPrefix}`} value={body} onChange={(e) => (onBody as (v: string) => void)(e.target.value)} /></> }));
vi.mock('@/features/messages/components/EmailPreview', () => ({ default: () => null }));

import CampaignWizard from '@/features/campaigns/components/CampaignWizard';
import AutomationsBoard from '@/features/automations/components/AutomationsBoard';
import CostSummary from '@/features/campaigns/components/CostSummary';
import GrowthOffer from '@/features/campaigns/components/GrowthOffer';
import CustomerTasks from '@/features/customers/components/CustomerTasks';
import type { CampaignOptions, MessageQuote } from '@/features/campaigns/campaigns';
import { emptyDraft, excludedRows, stepProblem } from '@/features/campaigns/wizard';

const options = {
  groups: [{ key: 'all', label: 'Todos', hint: '', needs: null }, { key: 'inactive', label: 'Inactivos', hint: '', needs: null }], services: [], branches: [], tags: [], coupons: [], variables: [], wa_variables: [], wa_templates: [], wa_max_params: 10,
  email: { state: 'ok', label: '' }, whatsapp: { state: 'none', label: '' }, quota: {}, branch_scope: null, volume_warning: 300, sample: null,
  goals: [{ key: 'win_back', label: 'Traer de vuelta', hint: '', group: 'inactive', count: 12 }, { key: 'custom', label: 'Desde cero', hint: '', group: 'all', count: 40 }],
  conditions: [], max_conditions: 5, exclusions: { recent_days: 7, has_next: true }, hours: { from: 9, until: 20 }, best_hour: null, button_url: null, ab_full: 200, wallet: null,
} as unknown as CampaignOptions;
const email = { channel: 'email', category: 'marketing', billing: 'wallet', currency: 'PEN', unit_price: '0.0200', count: 10, included: 2, included_left: 2, included_limit: 2, to_pay: 8, total: '0.1600', available: '1.0000', after: '0.8400', missing: '0.0000', enough: true, approximate: false, breakeven_appointments: 1, rate_id: 'r' } as MessageQuote;
const whatsapp = { ...email, channel: 'whatsapp', billing: 'meta', unit_price: '0.2339', count: 5, total: '1.1695', approximate: true } as MessageQuote;
const audience = { total: 12, eligible: 10, channel: 'email', channels: { email: { eligible: 10 } }, excluded: { no_consent: 1, no_contact: 0, recent: 1, has_next: 0 }, sample: null, quota: {}, quotes: { email, whatsapp: null } };

const draftCampaign = { id: 'c9', name: 'Vuelve', status: 'draft', editable: true, goal: 'win_back', segment: { group: 'inactive' }, conditions: [], exclusions: { recent_days: 7, has_next: true }, channel: 'email', whatsapp: null, subject: 'Hola', body: '<p>Vuelve</p>', image: null, button: null, coupon: null, variant_b: null, scheduled_at: null };

beforeEach(() => {
  vi.clearAllMocks();
  query.value = '';
  get.mockResolvedValue({ data: options });
  post.mockImplementation((url: string) => Promise.resolve({ data: url === '/campaigns/audience' ? audience : { id: 'c9', message: 'ok' } }));
  put.mockResolvedValue({ data: { id: 'c9' } });
});

describe('Asistente de campaña', () => {
  it('guarda el borrador en cada paso y al enviar manda el costo que se vio', async () => {
    query.value = 'objetivo=win_back';
    const { container } = render(<CampaignWizard />);
    const next = async (step: number) => {
      fireEvent.click(container.querySelector('[data-next]')!);
      await waitFor(() => expect(container.querySelector(`[data-step="${step}"]`)).not.toBeNull());
    };
    await waitFor(() => expect(container.querySelector('[data-goal="win_back"]')?.getAttribute('aria-checked')).toBe('true'));
    await next(2);
    expect(post).toHaveBeenCalledWith('/campaigns', expect.objectContaining({ send: 'draft', goal: 'win_back', group: 'inactive', exclusions: { recent_days: 7, has_next: true } }), expect.anything());
    await waitFor(() => expect(container.querySelector('[data-eligible="10"]')).not.toBeNull());
    await next(3);
    fireEvent.click(container.querySelector('[data-next]')!);
    expect(await screen.findByText('Escribe el asunto y el mensaje del correo.')).toBeTruthy();
    fireEvent.change(screen.getByLabelText('asunto campaign'), { target: { value: 'Te extrañamos' } });
    fireEvent.change(screen.getByLabelText('mensaje campaign'), { target: { value: '<p>Vuelve</p>' } });
    await next(4);
    await next(5);
    const send = container.querySelector('[data-submit]')!;
    await waitFor(() => expect(send.hasAttribute('disabled')).toBe(false));
    expect(send.textContent).toContain('Enviar por');
    fireEvent.click(send);
    await waitFor(() => expect(put).toHaveBeenCalledWith('/campaigns/c9', expect.objectContaining({ send: 'now', expected_total: '0.1600' })));
    await waitFor(() => expect(push).toHaveBeenCalledWith('/campaigns/c9'));
  }, 20000);

  it('las horas fuera del horario de promociones no pasan y las cuentas cuadran con el grupo', () => {
    const draft = { ...emptyDraft(options), when: 'later' as const, date: '2027-01-20', time: '20:00' };
    expect(stepProblem(3, draft, options)).toContain('9:00 a 20:00');
    expect(stepProblem(3, { ...draft, time: '19:59' }, options)).toBe('');
    const out = excludedRows(audience as never, options, 7).reduce((sum, row) => sum + row.count, 0);
    expect(out + audience.eligible).toBe(audience.total);
  });
});

describe('Costo antes de enviar', () => {
  it('separa lo que cobra Meta de lo que sale del saldo y ofrece recargar si falta', () => {
    const { container, rerender } = render(<CostSummary quotes={{ email, whatsapp }} />);
    expect(container.querySelector('[data-cost="whatsapp"]')!.textContent).toContain('No sale de tu saldo');
    expect(container.querySelector('[data-cost="email"]')!.textContent).toContain('2 correos incluidos');
    expect(container.querySelector('[data-wallet-short]')).toBeNull();
    rerender(<CostSummary quotes={{ email: { ...email, enough: false, missing: '0.1000' }, whatsapp: null }} />);
    expect(container.querySelector('[data-wallet-short] a')!.getAttribute('href')).toBe('/wallet');
  });
});

describe('Tope de WhatsApp y automatizaciones listas', () => {
  it('dice cuándo sale el resto si no cabe en un día por WhatsApp', async () => {
    query.value = 'objetivo=win_back';
    post.mockImplementation((url: string) => Promise.resolve({ data: url === '/campaigns/audience' ? { ...audience, whatsapp_note: 'Son muchos mensajes para un solo día: el resto sale desde mañana.' } : { id: 'c9' } }));
    get.mockImplementation((url: string) => Promise.resolve({ data: url === '/campaigns/options' ? options : { ...draftCampaign } }));
    const { container } = render(<CampaignWizard id="c9" />);
    await waitFor(() => expect(container.querySelector('[data-step]')).not.toBeNull());
    fireEvent.click(screen.getByRole('button', { name: /Revisar/ }));
    await waitFor(() => expect(container.querySelector('[data-whatsapp-note]')).not.toBeNull());
    expect(container.querySelector('[data-quota-shortage]')).toBeNull();
  });

  it('abre las listas para usar desde el tablero', async () => {
    get.mockImplementation((url: string) => Promise.resolve({ data: url === '/automations/recipes' ? { items: [], whatsapp: false, coupons: [] } : { items: [], types: [], hours: { from: 9, until: 20 }, automations: [], coupons: [], variables: [], wa_templates: [], wa_variables: [], email: { state: 'ok', label: '' }, whatsapp: false, retries: 3, inactive_days: 90, booked_days: 7, history: [], month: { failed: 0, skipped: 0, runs: 0 }, flows: true, cost: { whatsapp: null, email: null, approximate: false, days: 30 } } }));
    render(<AutomationsBoard />);
    fireEvent.click(await screen.findByRole('button', { name: 'Listas para usar' }));
    await waitFor(() => expect(get).toHaveBeenCalledWith('/automations/recipes'));
  });
});

describe('Ofrecimiento y tareas', () => {
  it('dice que Meta cobra aparte y solo deja sumarlo a quien administra', async () => {
    const offer = { missing: ['marketing'], manages: true, count: 56, days: 90, addon: { name: 'Campañas', price: '49.00', currency: 'PEN', yearly: false } };
    get.mockResolvedValue({ data: offer });
    const { container, unmount } = render(<GrowthOffer module="marketing" />);
    await waitFor(() => expect(container.querySelector('[data-action="add-growth"]')).not.toBeNull());
    expect(container.querySelector('[data-meta-notice]')!.textContent).toContain('los cobra Meta aparte');
    expect(container.querySelector('[data-inactive-count]')!.textContent).toContain('56');
    unmount();
    get.mockResolvedValue({ data: { ...offer, manages: false } });
    const other = render(<GrowthOffer module="automations" />);
    await waitFor(() => expect(other.container.querySelector('[data-ask-manager]')).not.toBeNull());
    expect(other.container.querySelector('[data-action="add-growth"]')).toBeNull();
  });

  it('en la ficha se marca una tarea como hecha', async () => {
    get.mockResolvedValue({ data: { items: [{ id: 't1', title: 'Llamar', customer: null, assigned_to: { id: 'u', name: 'Rita' }, automation: 'Volver', due_at: null, done_at: null, done_by: null, overdue: false, can_edit: true }] } });
    render(<CustomerTasks customerId="c1" />);
    fireEvent.click(await screen.findByRole('button', { name: 'Marcar como hecha: Llamar' }));
    await waitFor(() => expect(put).toHaveBeenCalledWith('/tasks/t1', { done: true }));
  });
});
