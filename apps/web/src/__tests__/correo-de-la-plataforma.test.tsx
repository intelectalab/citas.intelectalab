import { render, screen } from '@testing-library/react';
import { beforeEach, expect, it, vi } from 'vitest';
import PlatformMailCard from '@/features/platform/components/PlatformMailCard';

const get = vi.fn();
vi.mock('@/lib/axios', () => ({ api: { get: (...args: unknown[]) => get(...args) } }));
vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ user: { email: 'yo@prueba.test' } }) }));
vi.mock('@/features/settings/components/EmailBouncesPanel', () => ({ default: () => null }));

const mail = (extra: object) => ({ configured: true, ready: true, test_ok: true, tested_at: '2026-12-18T18:44:55+00:00', test_message: null, failed_at: null, profile: 'elasticemail', profiles: [{ key: 'elasticemail', label: 'Elastic Email', saved: true, transport: 'smtp' }], services: [], ...extra });
const show = (extra: object) => {
  get.mockImplementation((url: string) => Promise.resolve({ data: url.includes('platform-mail') ? mail(extra) : { values: {} } }));
  render(<PlatformMailCard />);
};

beforeEach(() => {
  get.mockReset();
});

it('un envío fallido se avisa y dice que se sigue intentando', async () => {
  show({ failed_at: '2026-12-28T10:00:00+00:00', test_message: 'Falló al enviar un correo: no hubo conexión.' });
  expect(await screen.findByText('Falló el último envío')).toBeTruthy();
  expect(screen.getByText(/sigue intentando con cada pedido/)).toBeTruthy();
  expect(screen.queryByText(/no funciona recuperar la contraseña/)).toBeNull();
});

it('sin fallos figura funcionando y no hay aviso', async () => {
  show({});
  expect(await screen.findByText('Funcionando')).toBeTruthy();
  expect(screen.queryByText(/sigue intentando/)).toBeNull();
});
