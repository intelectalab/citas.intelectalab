import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';

const apiGet = vi.fn();
const apiPost = vi.fn();
const guardarTema = vi.fn();
const ir = vi.fn();

vi.mock('@/lib/axios', () => ({ api: { get: (...a: unknown[]) => apiGet(...a), post: (...a: unknown[]) => apiPost(...a), put: vi.fn() } }));
vi.mock('@/hooks/useTheme', () => ({ linkThemeToAccount: (...a: unknown[]) => guardarTema(...a) }));
vi.mock('next/navigation', () => ({ useRouter: () => ({ push: ir }) }));

const { AuthProvider, useAuth } = await import('@/hooks/useAuth');
const { startDemo } = await import('@/lib/session');
const { default: PortalShop } = await import('@/features/portal/components/PortalShop');

const Quien = () => <p>Hola {useAuth().user?.first_name ?? 'nadie'}</p>;

beforeEach(() => { [apiGet, apiPost, guardarTema, ir].forEach((f) => f.mockReset()); localStorage.clear(); sessionStorage.clear(); });

describe('sesión del panel de ejemplo', () => {
  it('no toca la cuenta de verdad guardada en el navegador', async () => {
    localStorage.setItem('auth_token', 'mi-cuenta');
    localStorage.setItem('user', JSON.stringify({ first_name: 'Rosa' }));
    startDemo('prueba', 'barberia');
    apiGet.mockResolvedValue({ data: { first_name: 'Visita', tenant: null, currencies: [] } });
    render(<AuthProvider><Quien /></AuthProvider>);
    expect(screen.queryByText('Hola Rosa')).toBeNull();
    await screen.findByText('Hola Visita');
    expect(localStorage.getItem('auth_token')).toBe('mi-cuenta');
    expect(JSON.parse(localStorage.getItem('user')!).first_name).toBe('Rosa');
    expect(guardarTema).not.toHaveBeenCalled();
  });
});

describe('paquete elegido en el portal', () => {
  const paquete = (id: string, name: string) => ({ id, name, description: null, price: 100, currency: 'PEN', items: [], savings: 0, savings_percent: 0, validity_days: 30, terms_text: '' });
  const tienda = { branches: [{ id: 'b1', name: 'Centro' }], packages: [paquete('a', 'Uno'), paquete('b', 'Dos')], coupons: false, points: null };

  it('sale primero y marcado, y se compra ese', async () => {
    apiPost.mockResolvedValue({ data: { token: 'tk' } });
    render(<PortalShop data={tienda as never} chosen="b" />);
    const filas = [...document.querySelectorAll('[data-shop-package]')];
    expect(filas.map((f) => f.getAttribute('data-shop-package'))).toEqual(['Dos', 'Uno']);
    expect(filas[0].textContent).toContain('Este es el paquete que elegiste');
    (filas[0].querySelector('[data-action="buy-package"]') as HTMLButtonElement).click();
    await waitFor(() => expect(ir).toHaveBeenCalledWith('/pay/tk'));
    expect(apiPost.mock.calls[0][0]).toBe('/portal/shop/packages/b');
  });
});
