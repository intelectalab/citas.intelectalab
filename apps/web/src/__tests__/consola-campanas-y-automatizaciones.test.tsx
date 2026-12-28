import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const { get, post, put, push, state } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), push: vi.fn(), state: { query: '', id: undefined as string | undefined } }));

vi.mock('@/lib/axios', () => ({ api: { get, post, put, delete: vi.fn() }, readBranchFocus: () => '' }));
vi.mock('next/navigation', () => {
  const router = { push, replace: vi.fn() };
  return { useRouter: () => router, usePathname: () => '/admin/campaigns', useSearchParams: () => new URLSearchParams(state.query), useParams: () => (state.id ? { id: state.id } : {}) };
});
vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ user: { id: 'u1', is_saas_admin: true }, can: () => true, hasModule: () => true, hasFeature: () => true, loading: false }) }));

import { BUSINESS_WORDS, describeStep, stepReady, type FlowStep } from '@/features/automations/flows';
import { CONSOLE_WORDS, blankDraft, costLine, flowOptionsFor, payloadOf, problemAt, scheduledAt, type PlatformAudience, type PlatformAutomation, type PlatformAutomationOptions, type PlatformCampaignOptions } from '@/features/platform-growth/growth';
import PlatformAutomationEditor from '@/features/platform-growth/components/PlatformAutomationEditor';
import PlatformAutomationsPage from '@/features/platform-growth/components/PlatformAutomationsPage';
import PlatformCampaignPage from '@/features/platform-growth/components/PlatformCampaignPage';

const ops = [{ key: 'lte', label: 'como máximo' }];
const options: PlatformCampaignOptions = {
  goals: [
    { key: 'close_trials', label: 'Cerrar pruebas', hint: 'Por terminar', group: 'trial', conditions: [{ field: 'trial_left', op: 'lte', value: 7 }], count: 3 },
    { key: 'custom', label: 'Empezar de cero', hint: 'Libre', group: 'leads', conditions: [], count: 9 },
  ],
  groups: [{ key: 'trial', label: 'En prueba', about: 'tenant' }, { key: 'leads', label: 'Interesados', about: 'lead' }],
  fields: [{ key: 'trial_left', label: 'Días de prueba', about: 'tenant', kind: 'number', ops, options: [], unit: 'días' }, { key: 'age_days', label: 'Días desde que llegó', about: 'lead', kind: 'number', ops, options: [], unit: 'días' }],
  variables: { lead: [{ key: 'Nombre', token: '[Nombre]', label: 'Nombre' }], tenant: [{ key: 'Plan', token: '[Plan]', label: 'Plan' }] },
  templates: [], channels: { email: true, whatsapp: false }, recent_days: [7, 15], hours: { from: 9, until: 20 }, limits: { conditions: 5, params: 10, ab_full: 100, ab_share: 20, ab_hours: 4 }, sending: true,
};
const audience: PlatformAudience = { total: 5, eligible: 3, excluded: 2, reasons: [{ reason: 'No aceptó promociones.', total: 2 }], sample: { name: 'Rosa Huamán', business: 'Spa Rosa' }, cost: { known: true, unit: '0.01', total: '0.03', currency: 'PEN' } };
const automationOptions: PlatformAutomationOptions = {
  triggers: [{ key: 'demo_scheduled', label: 'Cuando se fija una demostración', about: 'lead', notice: true, area: 'sell', stops: ['replied'] }, { key: 'idle', label: 'Cuando no entra hace 7 días', about: 'tenant', notice: false, area: 'keep', stops: ['came_back', 'replied'] }],
  areas: [], recipes: [], step_types: [{ key: 'wait', label: 'Esperar' }, { key: 'send', label: 'Enviar un mensaje' }, { key: 'stop_if', label: 'Detener si' }], stops: [{ key: 'came_back', label: 'Ya volvió a entrar' }, { key: 'replied', label: 'Ya respondió' }],
  conditions: { lead: [], tenant: [] }, variables: options.variables, templates: [], team: [], whatsapp: false, email: true, hours: { from: 9, until: 20 }, max_steps: 12, sending: true,
};
const automation = (values: Partial<PlatformAutomation> = {}): PlatformAutomation => ({
  id: 'a1', name: 'Recuperar', trigger_event: 'idle', trigger_label: 'Cuando no entra hace 7 días', about: 'tenant', area: 'keep', area_label: 'Conservar', active: false, steps_count: 1, inside: 0, category: 'marketing', blocked: null,
  month: { entered: 0, good: 0, sent: 0, read: 0, failed: 0, skipped: 0, cost: '0' }, estimate: { people: 2, email: '0.02', whatsapp: '0', total: '0.02', currency: 'PEN' },
  steps: [{ id: 's1', type: 'send', channel: 'email', purpose: 'promo', subject: 'Te extrañamos', body: '<p>Hola</p>', coupon_id: null, template: null }], enabled_at: null, passed: [], stopped: [], ...values,
});
const q = (selector: string) => document.querySelector(selector) as HTMLElement;

beforeEach(() => {
  [get, post, put, push].forEach((mock) => mock.mockReset());
  state.query = '';
  state.id = undefined;
});

describe('campañas de la plataforma', () => {
  it('guarda el borrador en cada paso y confirma con el costo que se vio', async () => {
    state.query = 'objetivo=close_trials';
    get.mockResolvedValue({ data: options });
    put.mockResolvedValue({ data: {} });
    post.mockImplementation((url: string) => Promise.resolve({ data: url.endsWith('/audience') ? audience : { id: 'p1' } }));
    render(<PlatformCampaignPage />);
    await screen.findByText('¿Para qué es la campaña?');
    await userEvent.click(q('[data-next]'));
    await screen.findByText('¿A quién le escribes?');
    expect(post.mock.calls.find(([url]) => url === '/admin/platform-campaigns')?.[1]).toMatchObject({ goal: 'close_trials', group: 'trial', conditions: [{ field: 'trial_left', op: 'lte', value: 7 }], recent_days: 7 });
    await waitFor(() => expect(q('[data-eligible]').textContent).toBe('3'));
    expect(screen.getByText('No aceptó promociones.')).toBeTruthy();
    await userEvent.click(q('[data-next]'));
    await screen.findByText('¿Qué les dices?');
    expect(put).toHaveBeenCalledWith('/admin/platform-campaigns/p1', expect.objectContaining({ group: 'trial' }));
    await userEvent.click(q('[data-next]'));
    await screen.findByText('Escribe el asunto y el mensaje del correo.');
  });

  it('valida cada paso y arma lo que se envía', () => {
    const draft = { ...blankDraft(options, options.goals[0]), subject: 'Hola', body: '<p>Texto</p>' };
    expect([0, 1, 2, 3].map((step) => problemAt(step, draft, options))).toEqual(['', '', '', '']);
    expect(problemAt(2, { ...draft, body: '<p> </p>' }, options)).toContain('Escribe el asunto');
    expect(problemAt(2, { ...draft, channel: 'whatsapp' }, options)).toContain('plantilla');
    expect(problemAt(2, { ...draft, testing: true }, options)).toContain('versión B');
    const later = { ...draft, when: 'later' as const, date: '2030-01-10', time: '21:00' };
    expect(problemAt(3, later, options)).toContain('9:00 a 20:00');
    expect(problemAt(3, { ...later, date: '2020-01-10', time: '10:00' }, options)).toContain('ya pasó');
    expect(scheduledAt({ ...later, time: '10:00' })).toBe(new Date('2030-01-10T10:00').toISOString());
    expect(scheduledAt(draft)).toBeNull();
    expect(payloadOf({ ...draft, testing: true, subjectB: 'Otra' })).toMatchObject({ whatsapp: null, variant_b: { subject: 'Otra' } });
  });

  it('dice el costo solo cuando hay precio', () => {
    expect(costLine(audience)).toContain('3 ×');
    expect(costLine({ ...audience, cost: { ...audience.cost, known: false, total: '0' } })).toContain('no hay precio');
  });
});

describe('automatizaciones de la plataforma', () => {
  it('usa las palabras de la consola sin cambiar las del negocio', () => {
    const { options: flow, trigger } = flowOptionsFor(automationOptions, 'demo_scheduled');
    const wait: FlowStep = { type: 'wait', mode: 'appointment', minutes: 60, direction: 'before' };
    expect(trigger?.about).toBe('appointment');
    expect(flow.stops.map((stop) => stop.key)).toEqual(['replied']);
    expect(describeStep(wait, flow, CONSOLE_WORDS).title).toBe('Esperar hasta 1 hora antes de la demostración');
    expect(describeStep(wait, flow).title).toBe('Esperar hasta 1 hora antes de la cita');
    expect(describeStep({ ...wait, minutes: 0 }, flow).title).toBe('Esperar hasta la hora de la cita');
    const send: FlowStep = { type: 'send', channel: 'whatsapp', purpose: 'promo', template: null };
    expect(stepReady(send, flow)).toBe('Conecta el WhatsApp de tu empresa o cambia este mensaje a correo.');
    expect(stepReady(send, flow, CONSOLE_WORDS)).toContain('de la plataforma');
    expect(BUSINESS_WORDS.business).toBe(true);
  });

  it('crea desde una plantilla y enciende con el interruptor', async () => {
    get.mockResolvedValue({ data: { items: [automation()], summary: { active: 0, sent: 0, good: 0 }, month_cost: '0', currency: 'PEN', recipes: [{ key: 'trial', trigger: 'trial_started', name: 'Acompañar la prueba', hint: 'Seis pasos', steps: 6, area: 'sell' }], sending: true, days: 30 } });
    post.mockResolvedValue({ data: { id: 'a9' } });
    put.mockResolvedValue({ data: {} });
    render(<PlatformAutomationsPage />);
    await userEvent.click(await screen.findByRole('switch', { name: 'Encender Recuperar' }));
    expect(put).toHaveBeenCalledWith('/admin/platform-automations/a1', { active: true });
    await waitFor(() => expect((q('[data-use-recipe="trial"]') as HTMLButtonElement).disabled).toBe(false));
    await userEvent.click(q('[data-use-recipe="trial"]'));
    await waitFor(() => expect(push).toHaveBeenCalledWith('/admin/automations/a9'));
  });

  it('agrega un paso sin cupones ni calificaciones y pide guardar', async () => {
    state.id = 'a1';
    get.mockImplementation((url: string) => Promise.resolve({ data: url.endsWith('/options') ? automationOptions : automation() }));
    post.mockResolvedValue({ data: { people: 2, email: '0.02', whatsapp: '0', total: '0.02', currency: 'PEN' } });
    put.mockResolvedValue({ data: automation({ active: true }) });
    render(<PlatformAutomationEditor />);
    await screen.findByText('Te extrañamos');
    await userEvent.click(q('[data-step="1"] [data-edit-step]'));
    await screen.findByText(CONSOLE_WORDS.promoHint);
    expect(screen.queryByText('Cupón')).toBeNull();
    await userEvent.click(screen.getByText('Cancelar'));
    await userEvent.click(q('[data-add="stop_if"]'));
    await userEvent.click(q('[data-save-step]'));
    await screen.findByText('Detener si ya volvió a entrar');
    expect(q('[data-unsaved]')).not.toBeNull();
    await userEvent.click(q('[data-toggle]'));
    await waitFor(() => expect(put).toHaveBeenCalledWith('/admin/platform-automations/a1', expect.objectContaining({ active: true, trigger_event: 'idle' })));
    expect(put.mock.calls[0][1].steps[1]).toMatchObject({ type: 'stop_if', what: 'came_back' });
  });
});
