import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';

const get = vi.fn();
const post = vi.fn();
const put = vi.fn();
const push = vi.fn();

vi.mock('@/lib/axios', () => ({ api: { get: (...a: unknown[]) => get(...a), post: (...a: unknown[]) => post(...a), put: (...a: unknown[]) => put(...a) } }));
vi.mock('next/navigation', () => ({ useRouter: () => ({ push, refresh: vi.fn() }), usePathname: () => '/portal' }));

import PortalGiftCards, { type PortalGifts } from '@/features/portal/components/PortalGiftCards';
import GiftCardPage from '@/features/gift-cards/GiftCardPage';
import OnlineGiftCardsDrawer from '@/features/loyalty/components/OnlineGiftCardsDrawer';
import GiftCardActionDrawer from '@/features/loyalty/components/GiftCardActionDrawer';
import GiftCardLimits from '@/features/wallet/components/GiftCardLimits';
import { giftCardLink, keepGift, takeGift } from '@/features/gift-cards/chosen';
import type { GiftCardRow } from '@/features/loyalty/loyalty';

const offer = { currency: 'PEN', amounts: [50, 100], free: true, min: 20, max: 500, validity_days: 365, refund_days: 7, hold_hours: 24, today: '2026-12-27', last_day: '2027-03-27' };
const bought = { id: 'g1', amount: 100, recipient_name: 'Lucía', recipient_email: 'lucia@correo.test', message: null, state: 'failed' as const, deliver_at: '2026-12-27T15:00:00Z', delivered_at: null, expires_at: null, can_resend: true };
const portal = (extra: Partial<PortalGifts> = {}): PortalGifts => ({ offer, sender_name: 'Rosa', bought: [], ...extra });
const colors = { primary: '#031B4E', accent: '#00BDE0', menu: '#031B4E', soft: '#ccf2f9', pair: true };
const card = { state: 'ready', company: { name: 'Rizos', slug: 'rizos', primary: '#031B4E', accent: '#00BDE0', colors, logo: null }, sender: 'Rosa', recipient: 'Lucía', message: 'Feliz día', amount: 100, balance: 60, currency: 'PEN', code: 'GC-AAAA-BBBB-CCCC', usable_from: null, expires_at: '2027-12-27T15:00:00Z', can_book: true };

beforeEach(() => {
  [get, post, put, push].forEach((fn) => fn.mockReset());
  localStorage.clear();
});

describe('Regalar desde el portal', () => {
  const fill = () => {
    fireEvent.click(screen.getByRole('button', { name: 'Regalar' }));
    fireEvent.change(screen.getByLabelText('¿Para quién es?'), { target: { value: 'Lucía' } });
    fireEvent.change(screen.getByLabelText('Su correo'), { target: { value: 'lucia@correo.test' } });
  };

  it('manda los datos y lleva a pagar', async () => {
    post.mockResolvedValue({ data: { token: 'tok', paid: false, reused: false } });
    render(<PortalGiftCards data={portal()} onChanged={vi.fn()} />);
    fill();
    fireEvent.click(screen.getByRole('radio', { name: /100/ }));
    fireEvent.click(screen.getByRole('button', { name: /^Pagar/ }));
    await waitFor(() => expect(push).toHaveBeenCalledWith('/pay/tok'));
    expect(post).toHaveBeenCalledWith('/portal/gift-cards', { amount: 100, sender_name: 'Rosa', recipient_name: 'Lucía', recipient_email: 'lucia@correo.test', message: null, deliver_on: null });
  });

  it('dice antes de pagar cuándo vence, que no se cambia por dinero y cuándo se devuelve', () => {
    render(<PortalGiftCards data={portal()} onChanged={vi.fn()} />);
    fill();
    const terms = document.querySelector('[data-gift-terms]')!.textContent;
    expect(terms).toContain('Vence un año después');
    expect(terms).toContain('No se cambia por dinero');
    expect(terms).toContain('durante 7 días');
  });

  it('muestra el error del servidor sin perder lo escrito', async () => {
    post.mockRejectedValue({ response: { status: 422, data: { message: 'Hoy ya no puedes comprar más.' } } });
    render(<PortalGiftCards data={portal()} onChanged={vi.fn()} />);
    fill();
    fireEvent.click(screen.getByRole('button', { name: /^Pagar/ }));
    expect(await screen.findByText('Hoy ya no puedes comprar más.')).toBeTruthy();
    expect((screen.getByLabelText('¿Para quién es?') as HTMLInputElement).value).toBe('Lucía');
    expect(push).not.toHaveBeenCalled();
  });

  it('deja corregir el correo si no llegó', async () => {
    const changed = vi.fn();
    post.mockResolvedValue({ data: portal() });
    render(<PortalGiftCards data={portal({ bought: [bought] })} onChanged={changed} />);
    fireEvent.click(screen.getByRole('button', { name: /Corregir el correo/ }));
    fireEvent.change(screen.getByLabelText('Correo de quien la recibe'), { target: { value: 'bien@correo.test' } });
    fireEvent.click(screen.getByRole('button', { name: 'Enviar' }));
    await waitFor(() => expect(changed).toHaveBeenCalled());
    expect(post).toHaveBeenCalledWith('/portal/gift-cards/g1/resend', { recipient_email: 'bien@correo.test' });
  });

  it('si el negocio la apaga, se siguen viendo las ya compradas pero no el botón', () => {
    render(<PortalGiftCards data={portal({ offer: null, bought: [bought, { ...bought, id: 'g2', state: 'scheduled' as const }, { ...bought, id: 'g3', state: 'sent' as const, delivered_at: '2026-12-27T15:00:00Z' }] })} onChanged={vi.fn()} />);
    expect(screen.queryByRole('button', { name: 'Regalar' })).toBeNull();
    expect(screen.getAllByText(/para Lucía/)).toHaveLength(3);
    expect(screen.getByText(/Se envía el 27 de diciembre de 2026/)).toBeTruthy();
    expect(document.body.textContent).not.toContain('Invalid');
  });
});

describe('Lo que ve quien la recibe', () => {
  it('muestra el código y lo que queda', async () => {
    get.mockResolvedValue({ data: card });
    render(<GiftCardPage token="abc" />);
    expect(await screen.findByText('GC-AAAA-BBBB-CCCC')).toBeTruthy();
    expect(screen.getByText('Rosa te regaló una gift card')).toBeTruthy();
    expect(screen.getByText(/60/)).toBeTruthy();
    expect(screen.getByText(/Vence el 27 de diciembre de 2027/)).toBeTruthy();
    expect(document.querySelector('a')!.getAttribute('href')).toBe('/reservar/rizos');
  });

  it('bloqueada no muestra el código', async () => {
    get.mockResolvedValue({ data: { ...card, state: 'blocked', code: null } });
    render(<GiftCardPage token="abc" />);
    expect(await screen.findByText('Esta gift card está en revisión')).toBeTruthy();
    expect(document.querySelector('[data-gift-code]')).toBeNull();
  });
});

describe('Panel y consola', () => {
  const online = { config: { enabled: false, amounts: [50], free: true, min: 20, max: 500, daily: 1000, refund_days: 7, branch_id: null }, limits: { max_amount: 1000, max_daily: 2000, hold_hours: 24 }, currency: 'PEN', blocker: null as string | null, validity_days: 365, branches: [{ id: 'b1', name: 'Centro' }] };

  it('enciende la venta en línea', async () => {
    get.mockResolvedValue({ data: online });
    put.mockResolvedValue({ data: { ...online, config: { ...online.config, enabled: true } } });
    const saved = vi.fn();
    render(<OnlineGiftCardsDrawer isOpen onClose={vi.fn()} canEdit onSaved={saved} />);
    fireEvent.click(await screen.findByRole('switch', { name: 'Vender gift cards en línea' }));
    fireEvent.click(screen.getByRole('button', { name: 'Guardar' }));
    await waitFor(() => expect(saved).toHaveBeenCalled());
    expect(put).toHaveBeenCalledWith('/loyalty/online-gift-cards', { enabled: true, amounts: [50], free: true, min: 20, max: 500, daily: 1000, refund_days: 7, branch_id: null });
  });

  it('dice qué falta y no deja encenderla', async () => {
    get.mockResolvedValue({ data: { ...online, blocker: 'Primero conecta el pago en línea.' } });
    render(<OnlineGiftCardsDrawer isOpen onClose={vi.fn()} canEdit onSaved={vi.fn()} />);
    expect(await screen.findByText('Primero conecta el pago en línea.')).toBeTruthy();
    expect((screen.getByRole('switch', { name: 'Vender gift cards en línea' }) as HTMLButtonElement).disabled).toBe(true);
  });

  it('bloquear pide motivo y anular una vendida explica cómo devolver el dinero', async () => {
    const row = { id: 'g1', code: 'GC-1', balance: 100, sale_id: 's1', sale_code: 'V-1', recipient_email: 'a@b.test', expires_at: null } as unknown as GiftCardRow;
    post.mockResolvedValue({ data: {} });
    const saved = vi.fn();
    const { rerender } = render(<GiftCardActionDrawer onClose={vi.fn()} giftCard={row} mode="block" currency="PEN" onSaved={saved} />);
    expect((screen.getByRole('button', { name: 'Bloquear' }) as HTMLButtonElement).disabled).toBe(true);
    fireEvent.change(screen.getByPlaceholderText('Ej. Reclamó el cobro a su banco'), { target: { value: 'Reclamo' } });
    fireEvent.click(screen.getByRole('button', { name: 'Bloquear' }));
    await waitFor(() => expect(post).toHaveBeenCalledWith('/loyalty/gift-cards/g1/block', { blocked: true, reason: 'Reclamo' }));
    rerender(<GiftCardActionDrawer onClose={vi.fn()} giftCard={row} mode="cancel" currency="PEN" onSaved={saved} />);
    expect(screen.getByText(/no devuelve el dinero/)).toBeTruthy();
  });

  it('la consola guarda los topes', async () => {
    get.mockResolvedValue({ data: online.limits });
    put.mockResolvedValue({ data: { ...online.limits, max_amount: 800 } });
    render(<GiftCardLimits />);
    fireEvent.change(await screen.findByLabelText('Máximo por gift card (S/)'), { target: { value: '800' } });
    fireEvent.click(screen.getByRole('button', { name: 'Guardar' }));
    await waitFor(() => expect(put).toHaveBeenCalledWith('/admin/gift-card-limits', { max_amount: 800, max_daily: 2000, hold_hours: 24 }));
  });
});

describe('Del micrositio al portal', () => {
  it('recuerda que venía a regalar una sola vez', () => {
    expect(giftCardLink('rizos', true)).toBe('/login?registro=rizos&regalar=1');
    expect(giftCardLink('rizos', false)).toBe('/login?regalar=1');
    expect(takeGift()).toBe(false);
    keepGift();
    expect(takeGift()).toBe(true);
    expect(takeGift()).toBe(false);
  });
});
