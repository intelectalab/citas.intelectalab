import { beforeEach, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));
vi.mock('@/lib/axios', () => ({ api: { get, post, defaults: { headers: { common: {} } } } }));
vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn(), replace: vi.fn() }), usePathname: () => '/register', useSearchParams: () => new URLSearchParams() }));

import { RegisterModal } from '@/features/subscriptions/components/RegisterModal';

const plan = { id: 'p1', name: 'Individual', slug: 'individual', price: '59.00', symbol: 'S/', features: [] } as unknown as NonNullable<Parameters<typeof RegisterModal>[0]['selectedPlan']>;

beforeEach(() => {
  get.mockReset();
  post.mockReset();
  get.mockImplementation((url: string) => Promise.resolve({ data: url === '/business-types' ? [{ id: 'b1', slug: 'spa', name: 'Spa' }] : url.endsWith('/start') ? { form_token: 't', turnstile_site_key: null } : {} }));
  post.mockRejectedValue({ response: { data: { message: 'Detenido por la prueba' } } });
  window.history.replaceState({}, '', '/register?rubro=spa');
});

it('la casilla de promociones nace apagada, va aparte de los términos y se envía como quedó', async () => {
  render(<RegisterModal isOpen onClose={vi.fn()} selectedPlan={plan} />);
  await waitFor(() => expect(get).toHaveBeenCalledWith('/business-types'));
  document.querySelectorAll<HTMLInputElement>('form input').forEach((input) => {
    const hint = `${input.placeholder} ${input.closest('div')?.parentElement?.textContent ?? ''}`;
    fireEvent.change(input, { target: { value: /RUC/i.test(hint) && input.inputMode === 'numeric' ? '20100070970' : /celular|WhatsApp|tel/i.test(input.placeholder + input.type) ? '987654321' : 'Spa Rosa' } });
  });
  fireEvent.submit(document.querySelector('form')!);
  const promotions = await screen.findByRole('switch', { name: 'Quiero recibir novedades y ofertas' });
  expect(promotions.getAttribute('aria-checked')).toBe('false');
  document.querySelectorAll<HTMLInputElement>('form input').forEach((input) => {
    if (input.type === 'password') fireEvent.change(input, { target: { value: 'Clave-Segura-2026' } });
    if (input.type === 'email') fireEvent.change(input, { target: { value: 'rosa@ejemplo.test' } });
  });
  const terms = screen.getByRole('switch', { name: 'Acepto los términos y la política de privacidad' });
  await userEvent.click(terms);
  fireEvent.submit(document.querySelector('form')!);
  await waitFor(() => expect(post).toHaveBeenLastCalledWith('/register-tenant', expect.objectContaining({ accept_terms: true, accept_promotions: false })));
  await waitFor(() => expect(screen.getByText('Detenido por la prueba')).toBeTruthy());
  await userEvent.click(screen.getByRole('switch', { name: 'Quiero recibir novedades y ofertas' }));
  fireEvent.submit(document.querySelector('form')!);
  await waitFor(() => expect(post).toHaveBeenLastCalledWith('/register-tenant', expect.objectContaining({ accept_promotions: true })));
});
