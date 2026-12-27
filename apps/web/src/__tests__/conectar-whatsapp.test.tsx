import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { api } from '@/lib/axios';
import { buildCsp } from '@/lib/csp';
import { CLOSED, fromFacebook, loadFacebook, openSignup, readSignupMessage } from '@/features/settings/embeddedSignup';
import WhatsAppConnection from '@/features/settings/components/WhatsAppConnection';
import WhatsAppStarterTemplates from '@/features/settings/components/WhatsAppStarterTemplates';
import AutomationRecipes from '@/features/automations/components/AutomationRecipes';
import PlatformMetaAppCard from '@/features/platform/components/PlatformMetaAppCard';

vi.mock('@/lib/axios', () => ({ api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }));
vi.mock('@/hooks/useReadOnly', () => ({ useReadOnly: () => ({ readOnly: false, reason: '' }) }));

const FACEBOOK = 'https://www.facebook.com';
const session = { app_id: '1', config_id: '2', state: 'pase', graph_version: 'v27.0', version: 'v5', coexistence: false };
const steps = [
  { key: 'connect', label: 'Conectar tu número con Meta', hint: '', done: false },
  { key: 'card', label: 'Registrar tu tarjeta en Meta', hint: '', done: false },
  { key: 'test', label: 'Enviar un mensaje de prueba', hint: '', done: false },
];
const off = { available: true, state: 'disconnected', label: 'Sin conectar', display_phone: '', connection: 'manual', message: 'Conecta tu número', needs_pin: false, pin_phone: null, test_waiting: false, card_url: 'https://business.facebook.com/latest/billing_hub/', steps };
const needsCard = { ...off, state: 'needs_card', label: 'Conectado, falta tu tarjeta en Meta', display_phone: '+51 987', connection: 'embedded', message: 'Registra tu tarjeta', steps: steps.map((s) => ({ ...s, done: s.key === 'connect' })) };

const get = vi.mocked(api.get);
const post = vi.mocked(api.post);
const put = vi.mocked(api.put);

const say = (data: unknown, origin = FACEBOOK) => window.dispatchEvent(new MessageEvent('message', { origin, data: typeof data === 'string' ? data : JSON.stringify(data) }));
const finish = { type: 'WA_EMBEDDED_SIGNUP', event: 'FINISH', data: { phone_number_id: '88', waba_id: '77' } };

const facebook = (code: string | null, during: () => void) => {
  window.FB = { init: vi.fn(), login: vi.fn((done) => { during(); done({ authResponse: code ? { code } : null }); }) };
  return window.FB;
};

beforeEach(() => { get.mockReset(); post.mockReset(); put.mockReset(); });
afterEach(() => { cleanup(); delete window.FB; });

describe('Ventana de Meta', () => {
  it('solo escucha a Facebook', () => {
    expect(fromFacebook('https://www.facebook.com')).toBe(true);
    expect(fromFacebook('https://malfacebook.com')).toBe(false);
    expect(fromFacebook('https://facebook.com.malo.test')).toBe(false);
    expect(fromFacebook('http://www.facebook.com')).toBe(false);
    expect(readSignupMessage('https://malfacebook.com', JSON.stringify(finish))).toBeNull();
    expect(readSignupMessage(FACEBOOK, 'cb=123')).toBeNull();
  });

  it('entiende las dos formas en que Meta dice qué cuenta se eligió', () => {
    expect(readSignupMessage(FACEBOOK, JSON.stringify(finish))).toEqual({ kind: 'done', waba_id: '77', phone_number_id: '88' });
    expect(readSignupMessage(FACEBOOK, { type: 'WA_EMBEDDED_SIGNUP', event: 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING', data: { messaging_account_ids: ['99'] } })).toEqual({ kind: 'done', waba_id: '99', phone_number_id: null });
    expect(readSignupMessage(FACEBOOK, { type: 'WA_EMBEDDED_SIGNUP', event: 'CANCEL', data: { current_step: 'PHONE' } })).toEqual({ kind: 'cancel' });
  });

  it('junta el código y la cuenta, y cerrar la ventana no devuelve nada', async () => {
    facebook('codigo', () => say(finish));
    const sdk = await loadFacebook(session);
    expect(vi.mocked(sdk.init)).toHaveBeenCalledWith(expect.objectContaining({ appId: '1', version: 'v27.0' }));
    await expect(openSignup(sdk, session)).resolves.toEqual({ code: 'codigo', waba_id: '77', phone_number_id: '88' });
    expect(vi.mocked(sdk.login).mock.calls[0][1]).toMatchObject({ config_id: '2', response_type: 'code', override_default_response_type: true, extras: { version: 'v5' } });

    await expect(openSignup(facebook(null, () => undefined), session)).rejects.toThrow(CLOSED);
    await expect(openSignup(facebook('codigo', () => say({ type: 'WA_EMBEDDED_SIGNUP', event: 'CANCEL', data: {} })), session)).rejects.toThrow(CLOSED);
  });

  it('la protección de la página ya deja abrir la ventana sin sumar permisos', () => {
    const csp = buildCsp('abc', false);
    expect(csp).toContain("'strict-dynamic' https:");
    expect(csp).toMatch(/frame-src [^;]*https:/);
    expect(csp).toMatch(/connect-src [^;]*https:/);
  });
});

describe('Conectar mi WhatsApp', () => {
  const serve = (state: object) => get.mockImplementation((url: string) => Promise.resolve({ data: url.endsWith('/signup') ? session : state }) as never);

  it('abre un panel lateral, conecta y muestra que falta la tarjeta', async () => {
    serve(off);
    post.mockResolvedValue({ data: needsCard } as never);
    facebook('codigo', () => say(finish));
    const changed = vi.fn();
    render(<WhatsAppConnection canSave version="1" onChange={changed} />);

    fireEvent.click(await screen.findByText('Conectar mi WhatsApp'));
    expect(screen.getByRole('dialog')).toBeTruthy();
    fireEvent.click(await screen.findByText('Continuar con Facebook'));

    await waitFor(() => expect(post).toHaveBeenCalledWith('/integrations/whatsapp/signup', { code: 'codigo', waba_id: '77', phone_number_id: '88', state: 'pase' }));
    expect(await screen.findByText(/Conectado, falta tu tarjeta en Meta/)).toBeTruthy();
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(changed).toHaveBeenCalledOnce();
    expect(screen.getByText('Registrar mi tarjeta en Meta').closest('a')?.getAttribute('href')).toContain('business.facebook.com');
  });

  it('cerrar la ventana de Meta no envía nada', async () => {
    serve(off);
    facebook(null, () => undefined);
    render(<WhatsAppConnection canSave version="1" onChange={vi.fn()} />);
    fireEvent.click(await screen.findByText('Conectar mi WhatsApp'));
    fireEvent.click(await screen.findByText('Continuar con Facebook'));

    expect(await screen.findByText(CLOSED)).toBeTruthy();
    expect(post).not.toHaveBeenCalled();
  });

  it('pide el PIN si el número ya tenía uno', async () => {
    serve({ ...off, needs_pin: true, pin_phone: '+51 987' });
    post.mockResolvedValue({ data: needsCard } as never);
    render(<WhatsAppConnection canSave version="1" onChange={vi.fn()} />);
    fireEvent.click(await screen.findByText(/Escribir el PIN/));
    fireEvent.change(screen.getByLabelText('PIN de 6 números'), { target: { value: '24a6810' } });
    fireEvent.click(screen.getByText('Terminar la conexión'));
    await waitFor(() => expect(post).toHaveBeenCalledWith('/integrations/whatsapp/pin', { pin: '246810' }));
  });

  it('apagada y sin conexión no muestra nada', async () => {
    serve({ ...off, available: false });
    const { container } = render(<WhatsAppConnection canSave version="1" onChange={vi.fn()} />);
    await waitFor(() => expect(get).toHaveBeenCalled());
    expect(container.innerHTML).toBe('');
  });
});

describe('Plantillas listas', () => {
  it('se revisan y cambian en un panel lateral antes de enviarlas', async () => {
    const item = { key: 'reminder', label: 'Recordatorio de cita', when: 'Antes', category: 'UTILITY', category_label: 'Aviso', name: 'recordatorio', body: 'Hola, [Nombre]. Te esperamos.', tokens: [{ token: '[Nombre]', label: 'Nombre', example: 'Lucía' }], template: null };
    get.mockResolvedValue({ data: { items: [item] } } as never);
    post.mockResolvedValue({ data: { message: 'Enviada', items: [{ ...item, template: { status: 'PENDING', status_label: 'En revisión' } }], catalog: [] } } as never);
    const sent = vi.fn();
    render(<WhatsAppStarterTemplates canSave version="1" onSent={sent} />);

    fireEvent.click(await screen.findByText('Revisar y enviar'));
    expect(post).not.toHaveBeenCalled();
    expect(screen.getByText('Hola, Lucía. Te esperamos.')).toBeTruthy();
    fireEvent.change(screen.getByLabelText('Texto de la plantilla'), { target: { value: 'Hola, [Nombre]. Nos vemos pronto.' } });
    fireEvent.click(screen.getByText('Enviar a Meta'));

    await waitFor(() => expect(post).toHaveBeenCalledWith('/messaging/whatsapp/templates/starters', { key: 'reminder', name: 'recordatorio', body: 'Hola, [Nombre]. Nos vemos pronto.' }));
    expect(await screen.findByText('En revisión')).toBeTruthy();
    expect(screen.queryByText('Revisar y enviar')).toBeNull();
    expect(sent).toHaveBeenCalledWith('Enviada');
  });
});

describe('Claves de Meta en la consola', () => {
  const app = { configured: true, active: false, app_id: '100', config_id: '200', secret_saved: true, coexistence: false, weekly_limit: 10, limits: [10, 200], webhook_url: 'https://api.test/api/webhooks/platform/whatsapp', verify_token: null, saved_at: null };

  it('la clave se escribe en el panel lateral, sale vacía y no se vuelve a ver', async () => {
    get.mockImplementation((url: string) => Promise.resolve({ data: url.includes('connections') ? { items: [], week_used: 9, week_limit: 10 } : app }) as never);
    put.mockResolvedValue({ data: { ...app, active: true, message: 'Listo' } } as never);
    render(<PlatformMetaAppCard />);

    fireEvent.click(await screen.findByText('Cambiar'));
    const field = screen.getByLabelText('Clave secreta de la aplicación') as HTMLInputElement;
    expect(field.type).toBe('password');
    expect(field.value).toBe('');
    fireEvent.change(field, { target: { value: 'super-secreta' } });
    fireEvent.click(screen.getByText('Probar y guardar'));

    await waitFor(() => expect(put).toHaveBeenCalledWith('/admin/integrations/meta-app', expect.objectContaining({ app_secret: 'super-secreta', app_id: '100' })));
    expect(await screen.findByText('Encendida')).toBeTruthy();
    expect(document.body.innerHTML).not.toContain('super-secreta');
    expect(screen.getByText(/Queda poco del límite semanal/)).toBeTruthy();
  });
});

describe('Automatizaciones listas para usar', () => {
  const recipe = { key: 'visits', group: 'fidelizar', name: 'Visita 10', about: 'Regala un cupón.', trigger: 'visits_reached', needs_coupon: true, notes: null, created: null, template_state: 'missing', steps: [{ type: 'send', text: 'Enviar «Premio»' }],
    templates: [{ key: 'visits_gift', label: 'Premio', when: '', category: 'MARKETING', category_label: 'Promoción', name: 'premio', body: 'Hola, [Nombre]. Gracias.', tokens: [{ token: '[Nombre]', label: 'Nombre', example: 'Lucía' }], template: null }] };

  it('muestra los pasos, deja revisar el mensaje y se crea apagada', async () => {
    get.mockResolvedValue({ data: { items: [recipe], whatsapp: true, coupons: [{ id: 'c1', code: 'VUELVE10' }] } } as never);
    post.mockResolvedValue({ data: { id: 'regla' } } as never);
    const created = vi.fn();
    render(<AutomationRecipes isOpen canEdit onClose={vi.fn()} onCreated={created} />);

    fireEvent.click(await screen.findByText('Visita 10'));
    expect(screen.getByText('Enviar «Premio»')).toBeTruthy();
    fireEvent.click(screen.getByText('Revisar y enviar a Meta'));
    expect(screen.getByLabelText('Texto de la plantilla')).toBeTruthy();
    fireEvent.click(screen.getByText('Cancelar'));

    const use = screen.getByText('Usar esta, apagada') as HTMLButtonElement;
    expect(use.disabled).toBe(true);
    fireEvent.click(screen.getByLabelText('Cupón que vas a regalar'));
    fireEvent.click(await screen.findByText('VUELVE10'));
    fireEvent.click(use);
    await waitFor(() => expect(post).toHaveBeenCalledWith('/automations/recipes/visits', { coupon_id: 'c1' }));
    await waitFor(() => expect(created).toHaveBeenCalledWith('regla'));
  });
});
