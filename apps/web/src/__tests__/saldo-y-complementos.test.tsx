import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import PlanChangePreview from '@/features/billing/components/PlanChangePreview';
import PlanModulesMatrix from '@/features/plans/components/PlanModulesMatrix';
import { moduleImpact } from '@/features/plans/planModules';
import TopupDrawer from '@/features/wallet/components/TopupDrawer';
import WalletPage from '@/features/wallet/components/WalletPage';
import WalletSettingsDrawer from '@/features/wallet/components/WalletSettingsDrawer';
import { cleanDecimal, emailsFor, losesMoney, signedMoney, topupError, unitMoney, type Wallet } from '@/features/wallet/wallet';

const { get, post, put } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn() }));

vi.mock('@/lib/axios', () => ({ api: { get, post, put, delete: vi.fn() } }));
vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ user: { id: 'u1' }, loading: false, can: () => true, hasModule: () => true, hasFeature: () => true, refetchUser: vi.fn() }) }));
vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn(), replace: vi.fn() }), usePathname: () => '/wallet', useSearchParams: () => new URLSearchParams() }));

const options = { quick: [20, 50], min: 20, max: 2000, card: { brand: 'visa', last4: '4242' }, link: true, transfer: true };

const wallet: Wallet = {
  currency: 'PEN', balance: '12.0000', reserved: '2.0000', available: '10.0000', low_alert_at: '10.0000', auto_topup: false, auto_below: null, auto_amount: null, auto_month_max: null,
  paused: false, email_price: '0.0150', included: { limit: 500, used: 100, left: 400 }, own_email: false, options, topups: [], can_topup: true,
};

const matrix = (modules: string[]) => ({
  plans: [{ id: 'p1', name: 'Esencial', status: 'active', price_monthly: 59, currency: 'PEN', tenants: 3, modules }],
  modules: [{ key: 'marketing', name: 'Campañas', hint: null, off_effect: null, group_key: 'growth', group_title: 'Crecer', addons: ['Campañas y automatizaciones'] }],
});

beforeEach(() => {
  get.mockReset();
  post.mockReset();
  put.mockReset();
  window.history.replaceState(null, '', '/wallet');
  get.mockImplementation((url: string) => Promise.resolve({ data: url === '/wallet' ? wallet : url === '/wallet/moves' ? { items: [], next_cursor: null } : url === '/wallet/transfer' ? { review_text: '1 día hábil', accounts: [{ id: 'yape', type: 'yape', label: 'Yape', phone: '987654321' }] } : {} }));
});

describe('Cuentas del saldo', () => {
  it('muestra los decimales que tiene un precio pequeño y dos en los demás', () => {
    expect(unitMoney('0.0150', 'PEN')).toMatch(/0[.,]015$/);
    expect(unitMoney('20.0000', 'PEN')).toMatch(/20[.,]00$/);
    expect(signedMoney('20.0000', 'PEN').startsWith('+')).toBe(true);
    expect(signedMoney('-0.0150', 'PEN').startsWith('-')).toBe(true);
  });

  it('calcula cuántos correos alcanza sin perder uno por los decimales', () => {
    expect(emailsFor('0.3', '0.1')).toBe(3);
    expect(emailsFor(20, '0.0150')).toBe(1333);
    expect(emailsFor(20, null)).toBeNull();
  });

  it('avisa el rango de la recarga y si un precio pierde dinero', () => {
    expect(topupError('', options)).toBe('');
    expect(topupError('19.99', options)).toContain('La recarga va de');
    expect(topupError('20', options)).toBe('');
    expect(cleanDecimal('12,3456', 4)).toBe('12.3456');
    expect(losesMoney('0.0118', '0.0100', 18)).toBe(false);
    expect(losesMoney('0.0117', '0.0100', 18)).toBe(true);
  });
});

describe('Pantalla del saldo', () => {
  it('muestra lo disponible, lo apartado, los incluidos y que WhatsApp no sale de aquí', async () => {
    const { container } = render(<WalletPage />);
    await waitFor(() => expect(container.querySelector('[data-wallet-available]')?.textContent).toMatch(/10[.,]00/));
    expect(container.querySelector('[data-wallet-reserved]')?.textContent).toMatch(/2[.,]00/);
    expect(container.querySelector('[data-wallet-low]')).not.toBeNull();
    expect(container.querySelector('[data-wallet-included]')?.textContent).toContain('400');
    expect(screen.getByText(/los WhatsApp te los cobra Meta/)).toBeTruthy();
  });

  it('al volver del pago dice si ya se sumó y limpia la dirección', async () => {
    window.history.replaceState(null, '', '/wallet?recarga=pago');
    get.mockImplementation((url: string) => Promise.resolve({ data: url === '/wallet' ? { ...wallet, topups: [{ payment_id: 'x', status: 'paid', amount: '20.00', currency: 'PEN', method: 'Pago en línea', message: null, checkout_url: null, created_at: '2026-12-26T10:00:00Z' }] } : { items: [], next_cursor: null } }));
    render(<WalletPage />);
    expect(await screen.findByText('Listo: recibimos tu pago y ya está en tu saldo.')).toBeTruthy();
    expect(window.location.search).toBe('');
  });
});

describe('Recargar', () => {
  const open = async () => {
    const onDone = vi.fn();
    const view = render(<TopupDrawer open wallet={wallet} options={options} onClose={vi.fn()} onDone={onDone} />);
    await waitFor(() => expect(document.querySelector('[data-topup-method="yape"]')).not.toBeNull());
    return { ...view, onDone };
  };
  const click = async (selector: string) => { await act(async () => { fireEvent.click(document.querySelector(selector)!); }); };

  it('pide confirmar antes de cobrar la tarjeta guardada y manda la clave que evita repetir', async () => {
    post.mockResolvedValue({ data: { payment_id: 'x', status: 'paid', checkout_url: null, message: 'Listo.' } });
    const { onDone } = await open();
    await click('[data-topup-quick="50"]');
    await click('[data-topup-method="card"]');
    expect(post).not.toHaveBeenCalled();
    await click('[data-topup-card-yes]');
    expect(post).toHaveBeenCalledTimes(1);
    expect(post.mock.calls[0][1]).toEqual({ amount: 50, method: 'card' });
    expect(post.mock.calls[0][2].headers['Idempotency-Key']).toBeTruthy();
    expect(onDone).toHaveBeenCalledWith('Listo.');
  });

  it('si se corta la conexión reintenta con la misma clave; si el cobro fue rechazado usa otra', async () => {
    await open();
    await click('[data-topup-method="card"]');
    post.mockRejectedValueOnce(new Error('Network Error'));
    await click('[data-topup-card-yes]');
    post.mockRejectedValueOnce({ response: { status: 409, data: { message: 'Todavía estamos guardando esta operación.' } } });
    await click('[data-topup-card-yes]');
    post.mockRejectedValueOnce({ response: { status: 422, data: { message: 'El cobro no pasó.' } } });
    await click('[data-topup-card-yes]');
    post.mockRejectedValueOnce({ response: { status: 422, data: { message: 'El cobro no pasó.' } } });
    await click('[data-topup-card-yes]');
    const keys = post.mock.calls.map((call) => call[2].headers['Idempotency-Key']);
    expect(keys[1]).toBe(keys[0]);
    expect(keys[2]).toBe(keys[0]);
    expect(keys[3]).not.toBe(keys[0]);
  });

  it('no deja pagar un monto fuera del rango y en Yape pide el comprobante', async () => {
    await open();
    fireEvent.change(document.querySelector('#tp-amount')!, { target: { value: '5' } });
    expect((document.querySelector('[data-topup-method="link"]') as HTMLButtonElement).disabled).toBe(true);
    fireEvent.change(document.querySelector('#tp-amount')!, { target: { value: '30' } });
    await click('[data-topup-method="yape"]');
    expect(document.querySelector('[data-topup-destination]')?.textContent).toContain('987654321');
    expect((document.querySelector('[data-topup-send]') as HTMLButtonElement).disabled).toBe(true);
  });
});

describe('Recarga automática', () => {
  it('no se enciende sin tarjeta guardada', () => {
    render(<WalletSettingsDrawer open wallet={{ ...wallet, options: { ...options, card: null } }} onClose={vi.fn()} onSaved={vi.fn()} />);
    expect((screen.getByRole('switch', { name: 'Recarga automática' }) as HTMLButtonElement).disabled).toBe(true);
  });

  it('exige los tres montos antes de guardar', () => {
    render(<WalletSettingsDrawer open wallet={wallet} onClose={vi.fn()} onSaved={vi.fn()} />);
    fireEvent.click(screen.getByRole('switch', { name: 'Recarga automática' }));
    const save = document.querySelector('[data-wallet-settings-save]') as HTMLButtonElement;
    expect(save.disabled).toBe(true);
    for (const [id, value] of [['#ws-below', '5'], ['#ws-amount', '20'], ['#ws-max', '60']]) fireEvent.change(document.querySelector(id)!, { target: { value } });
    expect(save.disabled).toBe(false);
    expect(document.querySelector('[data-wallet-auto]')?.textContent).toContain('autorizas cobrar');
  });
});

describe('Qué incluye cada plan', () => {
  const conflict = { response: { status: 409, data: { code: 'PLAN_MODULE_AFFECTS', message: '3 negocios dejan de ver Campañas.', affected: 3, kept: 0, names: ['Uno', 'Dos'] } } };

  it('antes de quitar dice cuántos negocios lo pierden y solo guarda al confirmar', async () => {
    get.mockResolvedValue({ data: matrix(['marketing']) });
    put.mockRejectedValueOnce(conflict).mockResolvedValueOnce({ data: matrix([]) });
    render(<PlanModulesMatrix />);
    const toggle = await screen.findByRole('switch', { name: 'Campañas en el plan Esencial' });
    await act(async () => { fireEvent.click(toggle); });
    expect(screen.getByText('3 negocios lo pierden')).toBeTruthy();
    expect(document.querySelector('[data-module-impact="3"]')?.textContent).toContain('Uno, Dos y 1 más');
    expect(toggle.getAttribute('aria-checked')).toBe('true');
    await act(async () => { fireEvent.click(screen.getByText('Sí, quitar')); });
    expect(put.mock.calls[1][1]).toEqual({ plan_id: 'p1', module: 'marketing', enabled: false, confirm: true });
    expect(toggle.getAttribute('aria-checked')).toBe('false');
  });

  it('solo reconoce ese aviso y no otros errores', () => {
    expect(moduleImpact(conflict)?.affected).toBe(3);
    expect(moduleImpact({ response: { status: 409, data: { code: 'OTRO' } } })).toBeNull();
    expect(moduleImpact(new Error('x'))).toBeNull();
  });
});

describe('Bajar de plan', () => {
  it('ofrece conservar las campañas con el complemento', async () => {
    post.mockResolvedValue({ data: {
      kind: 'scheduled', plan: { id: 'p1', name: 'Esencial', currency: 'PEN' }, billing_cycle: 'monthly', today: 0, prorated: null, immediate: false, next_charge: { amount: 149, date: '2027-01-13' }, modules_off: [{ key: 'marketing', name: 'Campañas' }], exceeded: [], blocked: false, message: 'Desde el próximo periodo.',
      addon_offers: [{ id: 'a1', name: 'Campañas y automatizaciones', description: null, price: 49, currency: 'PEN', modules: ['marketing'] }],
    } });
    const onAddons = vi.fn();
    const { container, rerender } = render(<PlanChangePreview planId="p1" cycle="monthly" addons={[]} onAddons={onAddons} />);
    const offer = await screen.findByRole('checkbox');
    expect(offer.textContent).toContain('Campañas y automatizaciones');
    fireEvent.click(offer);
    expect(onAddons).toHaveBeenCalledWith(['a1']);
    expect(container.querySelector('[data-preview-next]')?.textContent).toContain('149');
    rerender(<PlanChangePreview planId="p1" cycle="monthly" addons={['a1']} onAddons={onAddons} />);
    expect(container.querySelector('[data-preview-next]')?.textContent).toContain('198');
  });
});
