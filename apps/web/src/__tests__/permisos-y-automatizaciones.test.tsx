import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';

const { get, put, post } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), post: vi.fn() }));
vi.mock('@/lib/axios', () => ({ api: { get, put, post, delete: vi.fn() } }));
vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ can: () => true, hasModule: () => true, user: null }) }));
vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn(), replace: vi.fn() }), usePathname: () => '/automations', useSearchParams: () => new URLSearchParams() }));

import AutomationsBoard from '@/features/automations/components/AutomationsBoard';
import SegmentBar, { audienceChannel } from '@/features/customers/components/SegmentBar';
import GuestFields, { emptyGuest } from '@/features/portal/components/GuestFields';
import type { Audience } from '@/features/campaigns/campaigns';

const rule = {
  id: 'r1', key: 'birthday', label: 'Saludo de cumpleaños', when: 'El día de su cumpleaños.', daily: true, active: false, subject: 'Feliz día', body: 'Hola [Nombre]', coupon_id: null, coupon_code: null,
  send_time: '09:00', delay_minutes: 0, repeat_days: 365, channel: 'whatsapp', condition: null, enabled_at: null, wa_template: '', wa_language: 'es', wa_params: [],
  results: { sent_month: 0, failed_month: 0, booked_month: 0, last_sent_at: null },
};
const item = { origin_label: 'Aviso', type: 'citas', type_label: 'Citas', channel: 'email', booked: null, blocked_reason: null, can_edit: true, sent_30_days: 4, is_active: true };
const board = {
  items: [
    { ...item, id: 'reminder', origin: 'message', name: 'Recordatorio de cita', when: 'Antes de la cita.', timing: '24 horas antes', trigger_event: 'reminder' },
    { ...item, id: 'survey', origin: 'survey', origin_label: 'Encuesta', type: 'opiniones', type_label: 'Opiniones', name: 'Pedir comentario', when: 'Después de atenderse.', timing: '2 horas después', trigger_event: 'survey' },
    { ...item, id: 'r1', origin: 'base', origin_label: 'Promoción', type: 'fidelizar', type_label: 'Fidelizar', name: 'Saludo de cumpleaños', when: 'El día de su cumpleaños.', timing: null, trigger_event: 'birthday', channel: 'whatsapp', is_active: false, booked: 1, blocked_reason: 'Falta elegir su plantilla de WhatsApp.' },
  ],
  types: [{ key: 'citas', label: 'Citas' }, { key: 'opiniones', label: 'Opiniones' }, { key: 'fidelizar', label: 'Fidelizar' }],
  hours: { from: 9, until: 20 }, automations: [rule], coupons: [], variables: [], wa_templates: [{ name: 'feliz_dia', language: 'es', body: 'Feliz día {{1}}' }], wa_variables: [{ key: 'Nombre', label: 'Nombre del cliente' }],
  email: { state: 'ok', label: '' }, whatsapp: true, retries: 3, inactive_days: 90, booked_days: 7, history: [], month: { failed: 0, skipped: 0, runs: 0 },
};

beforeEach(() => {
  vi.clearAllMocks();
  get.mockResolvedValue({ data: board });
  put.mockResolvedValue({ data: board });
});

describe('Pantalla única de automatizaciones', () => {
  it('muestra juntas las tres clases con su origen y cada interruptor guarda donde corresponde', async () => {
    render(<AutomationsBoard />);
    fireEvent.click((await screen.findAllByRole('switch', { name: 'Apagar Recordatorio de cita' }))[0]);
    await waitFor(() => expect(put).toHaveBeenCalledWith('/messaging/notices/reminder', { enabled: false }));
    await waitFor(() => expect(screen.getAllByRole('switch', { name: 'Apagar Pedir comentario' })[0].hasAttribute('disabled')).toBe(false));
    fireEvent.click(screen.getAllByRole('switch', { name: 'Apagar Pedir comentario' })[0]);
    await waitFor(() => expect(put).toHaveBeenCalledWith('/surveys/settings', { enabled: false }));
    await waitFor(() => expect(screen.getAllByRole('switch', { name: 'Encender Saludo de cumpleaños' })[0].hasAttribute('disabled')).toBe(false));
    fireEvent.click(screen.getAllByRole('switch', { name: 'Encender Saludo de cumpleaños' })[0]);
    await waitFor(() => expect(put).toHaveBeenCalledWith('/automations/r1', { active: true }));
    for (const origin of ['Aviso', 'Encuesta', 'Promoción']) expect(screen.getAllByText(origin).length).toBeGreaterThan(0);
  }, 20000);

  it('por WhatsApp no deja encender sin plantilla y manda la elegida', async () => {
    const { container } = render(<AutomationsBoard />);
    await screen.findAllByText('Saludo de cumpleaños');
    fireEvent.click(container.querySelector('[data-edit-automation="birthday"]')!);
    fireEvent.click(await screen.findByRole('switch', { name: 'Encendida' }));
    expect(document.querySelector('[data-missing-template]')).not.toBeNull();
    expect(document.querySelector('[data-save-automation]')!.hasAttribute('disabled')).toBe(true);
    fireEvent.change(document.querySelector('#automation-wa-template')!, { target: { value: 'feliz_dia' } });
    expect(document.querySelector('[data-save-automation]')!.hasAttribute('disabled')).toBe(false);
    fireEvent.submit(document.querySelector('#automation-form')!);
    await waitFor(() => expect(put).toHaveBeenCalledWith('/automations/r1', expect.objectContaining({ active: true, channel: 'whatsapp', wa_template: 'feliz_dia', wa_params: ['Nombre'] })));
  }, 20000);
});

describe('Barra para escribirle a un grupo', () => {
  const audience = (email: number, whatsapp: number, eligible: number) => ({ total: 10, eligible, channels: { email: { eligible: email }, whatsapp: { eligible: whatsapp } } }) as unknown as Audience;

  it('cuenta solo a quienes dieron permiso y abre la campaña con el grupo y el canal', async () => {
    post.mockResolvedValue({ data: audience(3, 2, 4) });
    render(<SegmentBar segment="at_risk" />);
    expect((await screen.findByRole('link')).getAttribute('href')).toBe('/campaigns?grupo=at_risk&canal=both');
    expect(screen.getByText(/Puedes escribirle a 4 de 10/)).toBeTruthy();
    expect(audienceChannel(audience(0, 2, 2))).toBe('whatsapp');
    expect(audienceChannel(audience(3, 0, 3))).toBe('email');
  });

  it('si nadie aceptó promociones lo dice y no ofrece escribir', async () => {
    post.mockResolvedValue({ data: audience(0, 0, 0) });
    render(<SegmentBar segment="inactive" />);
    expect(await screen.findByText(/nadie de este grupo aceptó/)).toBeTruthy();
    expect(screen.queryByRole('link')).toBeNull();
  });
});

describe('Casilla de promociones al reservar', () => {
  it('nace sin marcar, muestra el texto del negocio y no depende de tener correo', () => {
    const onChange = vi.fn();
    render(<GuestFields value={emptyGuest} onChange={onChange} documentTypes={[]} dependents={{ enabled: false, required: false }} dependentLabel="Dependiente" privacyHtml={null} marketingText="Acepto recibir promociones de Salón Violeta." />);
    const casilla = screen.getByRole('switch', { name: 'Recibir promociones por correo y WhatsApp' });
    expect(casilla.getAttribute('aria-checked')).toBe('false');
    expect(screen.getByText(/Salón Violeta/)).toBeTruthy();
    fireEvent.click(casilla);
    expect(onChange).toHaveBeenCalledWith(expect.objectContaining({ marketing: true }));
  });
});
