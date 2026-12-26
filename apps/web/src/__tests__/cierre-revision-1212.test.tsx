import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const apiGet = vi.fn();
const apiPost = vi.fn();

vi.mock('@/hooks/useAuth', () => ({
  useAuth: () => ({
    user: { tenant: { vocabulary: { client: 'Paciente', clients: 'Pacientes', client_gender: 'm' } } },
    can: () => true,
    hasModule: () => true,
  }),
}));
vi.mock('@/lib/axios', () => ({ api: { get: (...args: unknown[]) => apiGet(...args), post: (...args: unknown[]) => apiPost(...args) } }));
vi.mock('next/navigation', () => ({ useParams: () => ({ token: 'tok-1' }), useRouter: () => ({ push: vi.fn(), replace: vi.fn() }), usePathname: () => '/' }));

const { default: CartAdjustments } = await import('@/features/pos/components/CartAdjustments');
const { default: CustomerPicker } = await import('@/features/customers/components/CustomerPicker');
const { default: PayPage } = await import('@/features/payments/components/PayPage');

const cartWithTip = { items: [{ id: 'l1', type: 'service' }], editBlocked: false, coupon: '', discount: '', discountReason: '', tip: '5', tipProfessional: '' };
const board = { discounts: { tips_enabled: true, ready: true, can_exceed: true, max_discount: 0 } };
const adjustments = (commissionsOn: boolean) => (
  <CartAdjustments
    board={board as never}
    cart={cartWithTip as never}
    setCart={() => undefined}
    preview={null}
    professionals={[{ id: 'p1', display_name: 'Ana Torres' }] as never}
    couponInput=""
    setCouponInput={() => undefined}
    couponError=""
    setCouponError={() => undefined}
    applyCoupon={() => undefined}
    limitError=""
    approval={null}
    setApprovalOpen={() => undefined}
    commissionsOn={commissionsOn}
  />
);

beforeEach(() => {
  apiGet.mockReset();
  apiPost.mockReset();
  sessionStorage.clear();
  window.history.replaceState(null, '', '/pay/tok-1');
});

describe('Propina en el punto de venta', () => {
  it('con comisiones apagadas no dice que le llega en sus comisiones', () => {
    const { container } = render(adjustments(false));

    expect(container.querySelector('[data-tip-professional]')).not.toBeNull();
    expect(container.textContent).not.toContain('comisiones');
  });

  it('con comisiones encendidas sí lo dice', () => {
    const { container } = render(adjustments(true));

    expect(container.textContent).toContain('Le llega completa en sus comisiones del mes.');
  });

  it('el cupón y el descuento usan la palabra de la empresa', () => {
    render(adjustments(false));

    expect(screen.getByPlaceholderText('Código que trae el paciente')).toBeTruthy();
    expect(screen.getByPlaceholderText('Motivo, por ejemplo: paciente frecuente')).toBeTruthy();
  });
});

describe('Elegir a quién enviar un cupón', () => {
  it('después de elegir a alguien la lista se cierra', async () => {
    apiGet.mockResolvedValue({ data: { data: [{ id: 'c1', first_name: 'Rosa', last_name: 'Quispe', code: 'PAC-0001', phone: null, document_number: null }] } });
    const onChange = vi.fn();
    render(<CustomerPicker value={null} required={false} onChange={onChange} />);

    await userEvent.type(screen.getByLabelText('Buscar paciente'), 'Rosa');
    const opcion = await screen.findByRole('option', { name: /Rosa Quispe/ }, { timeout: 2000 });
    await userEvent.click(opcion);

    expect(onChange).toHaveBeenCalledWith(expect.objectContaining({ id: 'c1' }));
    expect(screen.queryByRole('option')).toBeNull();
    expect((screen.getByLabelText('Buscar paciente') as HTMLInputElement).value).toBe('');
  });
});

describe('Pagar una cuota desde el portal', () => {
  const paidQuota = {
    status: 'paid', simulated: true, provider: 'culqi', amount: 100, currency: 'PEN', currency_info: { code: 'PEN', symbol: 'S/', decimals: 2 },
    company: { name: 'Clínica Sonrisa', color: '#0f172a', logo_url: null }, concept: 'Cuota 1 de 2', online_package: false, purpose: 'quote', paid_at: null,
  };

  it('al terminar ofrece volver al portal si vino de ahí', async () => {
    window.history.replaceState(null, '', '/pay/tok-1?desde=portal');
    apiGet.mockResolvedValue({ data: paidQuota });
    render(<PayPage />);

    await waitFor(() => expect(screen.getByText('Volver a mi portal')).toBeTruthy());
    expect(screen.getByText('Volver a mi portal').closest('a')?.getAttribute('href')).toBe('/portal');
  });

  it('se acuerda del portal al volver de la pasarela', async () => {
    sessionStorage.setItem('pay-from-portal:tok-1', '1');
    window.history.replaceState(null, '', '/pay/tok-1?volver=1');
    apiGet.mockResolvedValue({ data: paidQuota });
    apiPost.mockResolvedValue({ data: paidQuota });
    render(<PayPage />);

    await waitFor(() => expect(screen.getByText('Volver a mi portal')).toBeTruthy());
  });

  it('si llegó por un link suelto no lo ofrece', async () => {
    apiGet.mockResolvedValue({ data: paidQuota });
    render(<PayPage />);

    await waitFor(() => expect(screen.getByText('¡Pago recibido!')).toBeTruthy());
    expect(screen.queryByText('Volver a mi portal')).toBeNull();
  });
});

describe('Pagar con puntos en la tienda del portal', () => {
  const points = { balance: 120, value: 60, min: 20, can_redeem: true };

  it('descuenta el valor de los puntos sin pasar del precio', async () => {
    const { shopPointsOff } = await import('@/features/portal/components/PortalShop');

    expect(shopPointsOff(250, points as never)).toBe(60);
    expect(shopPointsOff(40, points as never)).toBe(40);
    expect(shopPointsOff(250, { ...points, can_redeem: false } as never)).toBe(0);
    expect(shopPointsOff(250, null)).toBe(0);
  });

  it('al encender los puntos la tarjeta dice cuánto pagas', async () => {
    const { default: PortalShop } = await import('@/features/portal/components/PortalShop');
    const data = {
      branches: [{ id: 'b1', name: 'Sede Central' }], coupons: false, points,
      packages: [{ id: 'p1', name: 'Paquete 5 controles', price: 250, currency: 'PEN', savings: 0, savings_percent: 0, validity_days: 180, items: [{ sessions: 5, name: 'Control' }], description: null, terms_text: '' }],
    };
    const { container } = render(<PortalShop data={data as never} />);

    expect(container.querySelector('[data-points-off]')).toBeNull();
    await userEvent.click(screen.getByRole('switch', { name: 'Usar mis puntos en la compra' }));

    expect(container.querySelector('[data-coupon-price]')?.textContent).toContain('190.00');
    expect(container.querySelector('[data-points-off]')?.textContent).toContain('Con tus puntos');
  });
});

describe('Semana de la agenda con todas las sedes', () => {
  it('el detalle de la cita dice de qué sede es', async () => {
    const { branchOf } = await import('@/features/appointments/components/AgendaRange');

    expect(branchOf({ id: 'a1', branch_name: 'Sede Surco' })).toBe('Sede Surco');
    expect(branchOf({ id: 'a1' })).toBe('');
  });
});

describe('Movimiento de puntos', () => {
  it('empieza sin nadie elegido, habla de pacientes y pide elegir antes de guardar', async () => {
    const { default: PointsAdjustDrawer } = await import('@/features/loyalty/components/PointsAdjustDrawer');
    const customers = [{ id: 'c1', name: 'Adriana Reyes', document_number: '41544838', points: 0 }, { id: 'c2', name: 'Juliana Díaz', document_number: null, points: 0 }];
    const onSaved = vi.fn();
    const { container } = render(<PointsAdjustDrawer isOpen onClose={() => undefined} customers={customers as never} rules={{ point_value: 0.5 } as never} currency="PEN" onSaved={onSaved} />);

    expect(container.ownerDocument.body.textContent).toContain('saldo de puntos de un paciente');
    expect(container.ownerDocument.body.textContent).toContain('Elige al paciente');
    expect(container.ownerDocument.body.textContent).not.toContain('Adriana Reyes · 41544838 (0 pts)Juliana');

    const reason = container.ownerDocument.querySelector('input[placeholder^="Ej. Cortesía"]') as HTMLInputElement;
    await userEvent.type(reason, 'Prueba');
    expect((screen.getByRole('button', { name: 'Guardar movimiento' }) as HTMLButtonElement).disabled).toBe(true);
  });
});
