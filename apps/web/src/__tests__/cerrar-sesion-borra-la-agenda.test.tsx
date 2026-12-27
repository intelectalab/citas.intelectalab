import { beforeEach, expect, it, vi } from 'vitest';
import { act, render, waitFor } from '@testing-library/react';

const apiGet = vi.fn();
const apiPost = vi.fn();
vi.mock('@/lib/axios', () => ({ api: { get: (...a: unknown[]) => apiGet(...a), post: (...a: unknown[]) => apiPost(...a), put: vi.fn() } }));
vi.mock('@/features/device/push', () => ({ leavePush: async () => 'https://fcm.googleapis.com/x' }));

const { AuthProvider, useAuth } = await import('@/hooks/useAuth');
const { AGENDA_COPY_KEY } = await import('@/features/device/agendaCopy');
let sesion: ReturnType<typeof useAuth>;
const Toma = () => { sesion = useAuth(); return null; };

beforeEach(() => { localStorage.clear(); apiGet.mockReset(); apiPost.mockReset().mockResolvedValue({ data: {} }); localStorage.setItem('auth_token', 't'); localStorage.setItem(AGENDA_COPY_KEY, '{}'); vi.spyOn(console, 'error').mockImplementation(() => undefined); });

it('al salir borra la copia al instante y quita los avisos de este dispositivo', async () => {
  apiGet.mockResolvedValue({ data: { id: 'u1', currencies: [] } });
  render(<AuthProvider><Toma /></AuthProvider>);
  await waitFor(() => expect(sesion.user?.id).toBe('u1'));
  await act(async () => { const salir = sesion.logout(); expect(localStorage.getItem(AGENDA_COPY_KEY)).toBeNull(); await salir; });
  expect(apiPost).toHaveBeenCalledWith('/logout', { push_endpoint: 'https://fcm.googleapis.com/x' });
});

it('si la sesión venció también la borra', async () => {
  apiGet.mockRejectedValue({ response: { status: 401 } });
  render(<AuthProvider><Toma /></AuthProvider>);
  await waitFor(() => expect(localStorage.getItem(AGENDA_COPY_KEY)).toBeNull());
});
