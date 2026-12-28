import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';

const { get } = vi.hoisted(() => ({ get: vi.fn() }));
vi.mock('@/lib/axios', () => ({ api: { get, post: vi.fn() } }));
vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ can: () => true, hasModule: () => true, user: null }) }));
vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn() }), usePathname: () => '/campaigns/c1', useSearchParams: () => new URLSearchParams(), useParams: () => ({ id: 'c1' }) }));

import CampaignDetail from '@/features/campaigns/components/CampaignDetail';

const results = { sent: 0, pending: 1, failed: 0, skipped: 0, simulated: 0, delivered: 0, read: 0, reached: 0, opened: 0, clicked: 0, revenue: 0, buyers: 0, unsubscribed: 0, booked: { customers: 0, appointments: 0 }, by_channel: {}, cost: null, breakeven_appointments: null };
const campaign = {
  id: 'c1', name: 'Vuelve', status: 'sent', status_label: 'Por salir', resumes_at: '2026-12-28T14:00:00+00:00', channel: 'email', channel_label: 'Correo', audience: 'Todos', coupon: null, by: 'Ana', stats: { eligible: 1 },
  created_at: '2026-12-28T02:19:00+00:00', sent_at: '2026-12-28T02:19:00+00:00', scheduled_at: null, results, editable: false, ab: null, resent_from: null, resent_as: null, resend: { can: false, unread: 0, reason: null }, blocked: null, booked_days: 7, booked_list: [], email: { state: 'ok', label: '' },
};
const show = (extra: object) => get.mockImplementation((url: string) => Promise.resolve({ data: url.includes('recipients') ? { items: [], next_cursor: null } : { ...campaign, ...extra } }));

beforeEach(() => vi.clearAllMocks());

describe('campaña con mensajes por salir', () => {
  it('dice a qué hora sale lo que falta y no dice que ya salió', async () => {
    show({});
    render(<CampaignDetail />);
    await screen.findByText('Por salir');
    expect(document.querySelector('[data-resumes]')?.textContent).toMatch(/Falta 1 mensaje por salir\. Saldrá el .*28 dic.*0?9:00/);
    expect(screen.queryByText('Sale')).not.toBeNull();
    expect(screen.queryByText('Salió')).toBeNull();
  });

  it('si ya salieron algunos, conserva cuándo salió y avisa del resto', async () => {
    show({ results: { ...results, sent: 3, pending: 2 } });
    render(<CampaignDetail />);
    expect(await screen.findByText('Salió')).toBeTruthy();
    expect(document.querySelector('[data-resumes]')?.textContent).toContain('Faltan 2 mensajes por salir');
  });

  it('sin nada pendiente no muestra el aviso', async () => {
    show({ status_label: 'Enviada', resumes_at: null, results: { ...results, sent: 1, pending: 0 } });
    render(<CampaignDetail />);
    await screen.findByText('Enviada');
    expect(document.querySelector('[data-resumes]')).toBeNull();
  });
});
