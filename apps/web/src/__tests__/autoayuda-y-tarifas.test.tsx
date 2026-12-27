import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import HelpCenter from '@/features/help/components/HelpCenter';
import PlatformMessaging from '@/features/wallet/components/PlatformMessaging';

const { get, help } = vi.hoisted(() => ({ get: vi.fn(), help: { enabled: false, loading: true, sections: [], isAdmin: false, screenFor: () => null } }));

vi.mock('@/lib/axios', () => ({ api: { get, post: vi.fn(), put: vi.fn(), delete: vi.fn() } }));
vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ user: { id: 'u1' }, loading: false, can: () => true, hasModule: () => true, hasFeature: () => true, refetchUser: vi.fn() }) }));
vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn(), replace: vi.fn() }), usePathname: () => '/help', useSearchParams: () => new URLSearchParams() }));
vi.mock('@/features/help/useHelp', async (original) => ({ ...(await original<object>()), useHelp: () => help }));

beforeEach(() => { get.mockReset(); });

describe('Autoayuda', () => {
  it('mientras carga no dice que está apagada', () => {
    help.loading = true;
    const { rerender } = render(<HelpCenter />);
    expect(screen.queryByText('La autoayuda está apagada')).toBeNull();
    expect(screen.getByLabelText('Cargando la autoayuda')).toBeTruthy();
    help.loading = false;
    rerender(<HelpCenter key="lista" />);
    expect(screen.getByText('La autoayuda está apagada')).toBeTruthy();
  });
});

describe('Tarifas de mensajes', () => {
  it('muestra desde qué día vale cada tarifa', async () => {
    const rate = { id: 'r1', channel: 'email', category: 'marketing', label: 'Correo de campaña', cost: '0.0050', price: '0.0200', currency: 'PEN', margin_net: '0.0119', valid_from: '2026-12-26T15:00:00+00:00', scheduled: false };
    get.mockImplementation((url: string) => Promise.resolve({ data: url.includes('brake') ? { limit: 5000, default: 5000, max: 1000000, exceptions: [], tenants: [] } : url.includes('wallet') && !url.includes('messag')
      ? { items: [], data: [], total: 0, totals: [] }
      : { settings: { enabled: true, quick: [20], min: 20, max: 2000 }, current: [rate], items: [rate], history: [rate], rates: [rate], wallets: [], totals: [], categories: [], igv: 18 } }));
    const { container } = render(<PlatformMessaging />);
    expect((await screen.findAllByText(/Desde el 26/)).length).toBeGreaterThan(0);
    expect(container.textContent).not.toContain('Invalid Date');
  });
});
