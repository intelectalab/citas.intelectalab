import { describe, expect, it } from 'vitest';
import { render } from '@testing-library/react';
import { cancelTimeline } from '@/features/portal/cancelTimeline';
import CancelTimelineBox from '@/features/portal/components/CancelTimelineBox';
import type { PortalPolicies } from '@/features/portal/portal';

const policies = {
  booking_enabled: true, choose_professional: true, min_lead_minutes: 0, max_days_ahead: 30, auto_confirm: true,
  cancel_allowed: true, cancel_window_hours: 12, reschedule_max: 2, deposit_refund_hours: 24, deposit_on_cancel: 'credit',
  late_cancel_online: true,
} as PortalPolicies;
const deposit = { amount: 54, on_cancel: 'credit' as const, refund_hours: 24 };

describe('plazos para cancelar al reservar una cita cercana', () => {
  const now = new Date(2026, 11, 16, 0, 30);
  const timeline = cancelTimeline({ policies, startsAt: '2026-12-16T12:00', price: 180, deposit, now });

  it('al reservar no muestra los plazos que ya pasaron', () => {
    const { container } = render(<CancelTimelineBox timeline={timeline} upcoming now={now} />);
    expect(container.querySelector('[data-step="credit"]')).toBeNull();
    expect(container.querySelector('[data-step="late"]')).toBeNull();
    expect(container.querySelector('[data-step="after"]')?.textContent).toMatch(/^Ya pasó el plazo para cancelar sin costo/);
  });

  it('en una cita ya reservada sigue mostrando todos los plazos', () => {
    const { container } = render(<CancelTimelineBox timeline={timeline} highlight />);
    expect(container.querySelector('[data-step="credit"]')).not.toBeNull();
    expect(container.querySelector('[data-step="after"]')?.textContent).toMatch(/^Después: /);
  });

  it('si queda tiempo, muestra los plazos que aún sirven', () => {
    const early = new Date(2026, 11, 15, 18, 0);
    const later = cancelTimeline({ policies, startsAt: '2026-12-16T12:00', price: 180, deposit, now: early });
    const { container } = render(<CancelTimelineBox timeline={later} upcoming now={early} />);
    expect(container.querySelector('[data-step="credit"]')).toBeNull();
    expect(container.querySelector('[data-step="late"]')).not.toBeNull();
  });
});
