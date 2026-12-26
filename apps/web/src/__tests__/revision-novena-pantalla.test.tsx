import { StrictMode } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import { cancelTimeline } from '@/features/portal/cancelTimeline';
import type { PortalPolicies } from '@/features/portal/portal';
import { contrast, tokens, DEFAULT_BRAND } from '@/lib/brand';
import { followDownloads } from '@/features/reports/components/ReportDownloads';
import GuestFields, { emptyGuest } from '@/features/portal/components/GuestFields';

const calls: string[] = [];

vi.mock('@/lib/axios', () => ({
  api: {
    get: vi.fn((url: string) => {
      calls.push(url);
      if (url === '/appointments/context') return Promise.resolve({ data: { branches: [{ id: 'b1', name: 'Sede' }], slot_interval: 15 } });
      if (url === '/appointments/range') return Promise.resolve({ data: { from: '2026-11-30', to: '2026-12-06', now: '2026-12-01T09:00', holidays: [], professionals: [], blocks: [], appointments: [] } });
      return new Promise(() => undefined);
    }),
    post: vi.fn(() => new Promise(() => undefined)),
  },
}));

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: vi.fn(), replace: vi.fn(), back: vi.fn(), refresh: vi.fn(), prefetch: vi.fn() }),
  usePathname: () => '/agenda',
  useSearchParams: () => new URLSearchParams(),
}));

vi.mock('@/hooks/useAuth', () => ({
  useAuth: () => ({ can: () => true, user: { id: 'u1', roles: [] }, hasModule: () => true }),
}));

const base = {
  booking_enabled: true, choose_professional: true, min_lead_minutes: 0, max_days_ahead: 30, auto_confirm: true,
  cancel_allowed: true, cancel_window_hours: 12, reschedule_max: 2, deposit_refund_hours: 24, deposit_on_cancel: 'credit',
} as PortalPolicies;
const deposit = { amount: 60, on_cancel: 'credit' as const, refund_hours: 24 };

describe('Si no vienes: el adelanto según la regla «Quedarse con el adelanto si no asiste»', () => {
  it('encendida (de fábrica) dice que se pierde', () => {
    const t = cancelTimeline({ policies: base, startsAt: '2026-12-03T12:45', price: 200, deposit });

    expect(t.ifMissed[0]).toBe('Pierdes el adelanto de S/ 60.00.');
  });

  it('apagada dice que queda como saldo a favor', () => {
    const t = cancelTimeline({ policies: { ...base, noshow_keep_deposit: false }, startsAt: '2026-12-03T12:45', price: 200, deposit });

    expect(t.ifMissed.join(' ')).not.toContain('Pierdes el adelanto');
    expect(t.ifMissed[0]).toBe('Tu adelanto de S/ 60.00 no se pierde: queda como saldo a favor para tu próxima compra o cita.');
  });

  it('apagada con «se te devuelve» y penalidad, cobra la penalidad entera y devuelve el adelanto', () => {
    const t = cancelTimeline({ policies: { ...base, noshow_keep_deposit: false, noshow_fee_percent: 50, deposit_on_cancel: 'refund' }, startsAt: '2026-12-03T12:45', price: 200, deposit: { ...deposit, on_cancel: 'refund' } });

    expect(t.ifMissed[0]).toBe('Se cobra una penalidad del 50 % del servicio: S/ 100.00, que pagas en tu próxima visita.');
    expect(t.ifMissed[1]).toBe('Tu adelanto de S/ 60.00 no se pierde: se te devuelve.');
  });
});

describe('Marca clara: lo que va sobre el color principal se lee', () => {
  it('con amarillo, la inicial del círculo va oscura', () => {
    const vars = tokens({ primary: '#FACC15', accent: '#01C6BC', menu: '#001F3E', pair: false })!;

    expect(vars.light['--brand-solid-soft']).toBe('#0F172A');
    expect(contrast(vars.light['--brand-solid-soft'], '#FACC15')).toBeGreaterThan(4.5);
  });

  it('con los colores de fábrica no cambia nada', () => {
    const vars = tokens(DEFAULT_BRAND, true)!;

    expect(vars.light['--brand-solid-soft']).toBe('#00BDE0');
    expect(vars.dark['--brand-solid-soft']).toBe('#A6E8F6');
  });

  it('con un color oscuro propio, mantiene el tono suave si se lee', () => {
    const vars = tokens({ primary: '#1E3A8A', accent: '#3F768C', menu: '#0B192C' })!;

    expect(vars.light['--brand-solid-soft']).toBe(vars.light['--brand-soft-tone']);
  });
});

describe('Campana → «Tus descargas»', () => {
  afterEach(() => {
    vi.useRealTimers();
    window.history.replaceState(null, '', '/');
    document.body.innerHTML = '';
  });

  it('sigue bajando mientras el reporte de arriba termina de cargar', () => {
    vi.useFakeTimers();
    window.history.replaceState(null, '', '/reports#descargas');
    const section = document.createElement('section');
    section.id = 'descargas';
    document.body.appendChild(section);
    let top = 0;
    section.getBoundingClientRect = () => ({ top } as DOMRect);
    const scroll = vi.fn(() => { top = 0; });
    section.scrollIntoView = scroll;

    followDownloads(150, 40);
    vi.advanceTimersByTime(600);
    expect(scroll).not.toHaveBeenCalled();

    top = 1543;
    vi.advanceTimersByTime(150);
    expect(scroll).toHaveBeenCalledTimes(1);
  });

  it('deja de moverse en cuanto la persona toca la página', () => {
    vi.useFakeTimers();
    window.history.replaceState(null, '', '/reports#descargas');
    const section = document.createElement('section');
    section.id = 'descargas';
    document.body.appendChild(section);
    section.getBoundingClientRect = () => ({ top: 900 } as DOMRect);
    const scroll = vi.fn();
    section.scrollIntoView = scroll;

    followDownloads(150, 40);
    vi.advanceTimersByTime(150);
    window.dispatchEvent(new Event('wheel'));
    vi.advanceTimersByTime(3000);

    expect(scroll).toHaveBeenCalledTimes(1);
  });

  it('sin el ancla no hace nada', () => {
    vi.useFakeTimers();
    const section = document.createElement('section');
    section.id = 'descargas';
    document.body.appendChild(section);
    const scroll = vi.fn();
    section.scrollIntoView = scroll;

    followDownloads(150, 40);
    vi.advanceTimersByTime(3000);

    expect(scroll).not.toHaveBeenCalled();
  });
});

describe('Reserva pública: cómo se reconoce a quien ya vino', () => {
  const props = { value: emptyGuest, onChange: () => undefined, documentTypes: [], dependents: { enabled: false, required: false }, dependentLabel: 'Dependiente', privacyHtml: null };

  it('con la regla encendida pide el mismo celular', () => {
    render(<GuestFields {...props} />);
    expect(screen.getByText(/usa el mismo celular/)).toBeTruthy();
  });

  it('con la regla apagada pide el documento', () => {
    render(<GuestFields {...props} matchByPhone={false} />);
    expect(screen.queryByText(/mismo celular/)).toBeNull();
    expect(screen.getByText(/escribe tu documento: tu cita/)).toBeTruthy();
  });
});

describe('«Ver agenda» del profesional', () => {
  it('abre la semana aunque la última vista guardada sea el día (montaje doble de React)', async () => {
    localStorage.setItem('agenda.view', 'day');
    localStorage.setItem('agenda.group-by', 'room');
    window.matchMedia = ((query: string) => ({ matches: false, media: query, addEventListener: () => undefined, removeEventListener: () => undefined })) as unknown as typeof window.matchMedia;
    window.history.replaceState(null, '', '/agenda?profesional=p1&sede=b1');
    calls.length = 0;
    const { default: AgendaDay } = await import('@/features/appointments/components/AgendaDay');

    render(<StrictMode><AgendaDay /></StrictMode>);

    await waitFor(() => expect(calls).toContain('/appointments/range'));
    expect(calls.filter((url) => url === '/appointments/day')).toHaveLength(0);
    expect(window.location.search).toBe('');
  });
});
