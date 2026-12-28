import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';

const apiGet = vi.fn();
const apiPost = vi.fn();
const apiPut = vi.fn();
const cuenta = { user: null as unknown, logout: vi.fn() };

vi.mock('@/lib/axios', () => ({ api: { get: (...a: unknown[]) => apiGet(...a), post: (...a: unknown[]) => apiPost(...a), put: (...a: unknown[]) => apiPut(...a), delete: vi.fn() } }));
vi.mock('@/hooks/useAuth', () => ({ useAuth: () => cuenta }));
vi.mock('@/hooks/usePlatform', () => ({ usePlatform: () => ({ platform: { allow_tenant_signup: true } }) }));

const { default: DemoTry } = await import('@/features/web/components/demo/DemoTry');
const { default: DemoBanner } = await import('@/app/components/layout/DemoBanner');
const { default: DemoSign } = await import('@/features/booking/components/DemoSign');
const { default: DemoBusinessesDrawer } = await import('@/features/web/admin/DemoBusinessesDrawer');
const { default: SitePackages } = await import('@/features/microsite/SitePackages');
const { authToken, demoToken, endDemo, startDemo } = await import('@/lib/session');
const { buyPackageLink, keepPackage, packageId, takePackage, CHOSEN_PACKAGE_KEY } = await import('@/features/packages/chosen');

const ID = '0f8fad5b-d9cb-469f-a165-70867728950e';
const rubros = [{ slug: 'barberia', short_name: 'Barbería', tagline: 'Cortes', tones: null, examples: ['Corte'], own_name: null }, { slug: 'dental', short_name: 'Dental', tagline: 'Sonrisas', tones: null, examples: [], own_name: null }];
const ejemplos = { businesses: [{ rubro: 'barberia', name: 'Barbería de ejemplo', path: '/reservar/ejemplo--barberia' }], panel: false, minutes: 30, captcha_site_key: null };
const paquete = { id: ID, name: 'Cuatro masajes', description: null, price: 160, currency: 'PEN', items: [{ name: 'Masaje', sessions: 4 }], sessions: 4, normal_total: 200, savings: 40, savings_percent: 20, validity_days: 90 };

beforeEach(() => {
  [apiGet, apiPost, apiPut, cuenta.logout].forEach((f) => f.mockReset());
  localStorage.clear();
  sessionStorage.clear();
  cuenta.user = null;
});

describe('demostración', () => {
  const ver = (cambios = {}) => render(<DemoTry types={rubros as never} allowSignup examples={{ ...ejemplos, ...cambios }} />);

  it('abre la página de ejemplo y no ofrece el panel si está apagado', () => {
    ver();
    expect(screen.getByText('Abrir la página').getAttribute('href')).toBe('/reservar/ejemplo--barberia');
    expect(screen.queryByText('Abrir el panel')).toBeNull();
    fireEvent.click(screen.getByText('Dental'));
    expect(screen.queryByText('Abrir la página')).toBeNull();
  });

  it('con el panel encendido guarda el acceso solo en esa pestaña', async () => {
    localStorage.setItem('auth_token', 'mi-cuenta');
    apiPost.mockResolvedValue({ data: { token: 'prueba', expires_at: '', minutes: 30, name: 'x' } });
    ver({ panel: true });
    fireEvent.click(screen.getByText('Abrir el panel'));
    await waitFor(() => expect(demoToken()).toBe('prueba'));
    expect(apiPost).toHaveBeenCalledWith('/web/demo/panel', { rubro: 'barberia' });
    expect(localStorage.getItem('auth_token')).toBe('mi-cuenta');
    expect(authToken()).toBe('prueba');
    endDemo();
    expect(authToken()).toBe('mi-cuenta');
  });

  it('si no se puede abrir lo dice y no deja un acceso a medias', async () => {
    apiPost.mockRejectedValue({ response: { status: 429, data: { message: 'Hay muchas pruebas abiertas.' } }, isAxiosError: true });
    ver({ panel: true });
    fireEvent.click(screen.getByText('Abrir el panel'));
    expect((await screen.findByRole('alert')).textContent).toBeTruthy();
    expect(demoToken()).toBeNull();
  });

  it('el letrero dice que es un negocio de ejemplo', () => {
    render(<DemoSign />);
    expect(screen.getByText('Negocio de ejemplo')).toBeTruthy();
  });

  it('la barra del panel solo sale en un ejemplo, cuenta los minutos y deja salir', () => {
    const { rerender } = render(<DemoBanner />);
    expect(document.querySelector('[data-demo-banner]')).toBeNull();
    startDemo('prueba', 'barberia');
    cuenta.user = { demo: { expires_at: new Date(Date.now() + 9.5 * 60_000).toISOString(), label: 'x' } };
    rerender(<DemoBanner />);
    expect(document.querySelector('[data-demo-left]')!.textContent).toContain('Quedan 10 minutos.');
    expect(screen.getByText('Crear mi cuenta').getAttribute('href')).toBe('/register?rubro=barberia');
    fireEvent.click(screen.getByText('Salir'));
    expect(cuenta.logout).toHaveBeenCalled();
  });
});

describe('controles en la consola', () => {
  const valores = { page: true, panel: false, minutes: 30, max_open: 25, per_hour: 3, max_changes: 80, reviewed_at: null, reviewed_by: null, businesses: ejemplos.businesses, open_now: 0 };

  it('no deja encender el panel sin confirmar la revisión', async () => {
    apiGet.mockResolvedValue({ data: valores });
    apiPut.mockResolvedValue({ data: valores });
    const listo = vi.fn();
    render(<DemoBusinessesDrawer onClose={() => undefined} onSaved={listo} />);
    fireEvent.click(await screen.findByLabelText('Permitir abrir el panel de ejemplo'));
    const guardar = screen.getByText('Guardar').closest('button')!;
    expect(guardar.disabled).toBe(true);
    fireEvent.click(document.querySelector('[data-demo-review] input')!);
    expect(guardar.disabled).toBe(false);
    fireEvent.submit(document.querySelector('[data-demo-businesses]')!);
    await waitFor(() => expect(listo).toHaveBeenCalled());
    expect(apiPut).toHaveBeenCalledWith('/admin/site/demo-businesses', { page: true, panel: true, minutes: 30, max_open: 25, per_hour: 3, max_changes: 80, accept_review: true });
  });
});

describe('paquetes del micrositio', () => {
  it('comprar lleva a crear la cuenta en ese negocio con el paquete elegido', () => {
    render(<SitePackages packages={[paquete]} slug="violeta" signup demo={false} />);
    expect(screen.getByText('Comprar').closest('a')!.getAttribute('href')).toBe(`/login?registro=violeta&paquete=${ID}`);
    expect(document.body.textContent).toContain('4 × Masaje');
    expect(buyPackageLink(ID, 'violeta', false)).toBe(`/login?paquete=${ID}`);
  });

  it('en un negocio de ejemplo no lleva a comprar', () => {
    render(<SitePackages packages={[paquete]} slug="ejemplo--spa" signup={false} demo />);
    expect(document.querySelector('a')).toBeNull();
    fireEvent.click(screen.getByText('Comprar'));
    expect(screen.getByRole('status').textContent).toContain('no se compra ni se cobra');
  });

  it('recuerda el paquete una sola vez, por un día, y descarta lo que no es un paquete', () => {
    keepPackage(ID);
    expect(takePackage()).toBe(ID);
    expect(takePackage()).toBeNull();
    localStorage.setItem(CHOSEN_PACKAGE_KEY, JSON.stringify({ id: ID, at: Date.now() - 25 * 3600_000 }));
    expect(takePackage()).toBeNull();
    localStorage.setItem(CHOSEN_PACKAGE_KEY, 'roto');
    expect(takePackage()).toBeNull();
    expect(packageId('https://malo.example')).toBeNull();
    expect(packageId(`${ID}/../x`)).toBeNull();
  });
});
