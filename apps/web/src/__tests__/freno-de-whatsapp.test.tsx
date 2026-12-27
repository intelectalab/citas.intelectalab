import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import WhatsAppBrake from '@/features/wallet/components/WhatsAppBrake';

const { get, put } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn() }));
vi.mock('@/lib/axios', () => ({ api: { get, put }, default: { get, put } }));

const data = { limit: 5000, default: 5000, max: 1000000, exceptions: [{ id: 't1', name: 'Barbería Norte', limit: 9000, used_today: 12 }], tenants: [{ id: 't1', name: 'Barbería Norte' }] };

beforeEach(() => { get.mockReset().mockResolvedValue({ data }); put.mockReset().mockImplementation((_url: string, body: { limit: number | null }) => Promise.resolve({ data: { ...data, limit: body.limit ?? 5000 } })); });
afterEach(cleanup);

describe('Freno de emergencia de WhatsApp', () => {
  it('cambia el número de todos', async () => {
    const { container } = render(<WhatsAppBrake />);
    const input = await screen.findByLabelText('Mensajes por día para cada negocio');
    expect((input as HTMLInputElement).value).toBe('5000');
    fireEvent.change(input, { target: { value: '3000' } });
    fireEvent.click(container.querySelector('[data-brake-save]')!);
    await waitFor(() => expect(put).toHaveBeenCalledWith('/admin/whatsapp-brake', { limit: 3000 }));
  });

  it('cambia un solo negocio en un panel y puede volver al número de todos', async () => {
    render(<WhatsAppBrake />);
    fireEvent.click(await screen.findByLabelText('Cambiar el número de Barbería Norte'));
    fireEvent.change(await screen.findByLabelText('Mensajes por día'), { target: { value: '7000' } });
    fireEvent.click(document.querySelector('[data-brake-one-save]')!);
    await waitFor(() => expect(put).toHaveBeenCalledWith('/admin/tenants/t1/whatsapp-brake', { limit: 7000 }));
    fireEvent.click(await screen.findByLabelText('Cambiar el número de Barbería Norte'));
    fireEvent.click(document.querySelector('[data-brake-reset]')!);
    await waitFor(() => expect(put).toHaveBeenCalledWith('/admin/tenants/t1/whatsapp-brake', { limit: null }));
  });
});
