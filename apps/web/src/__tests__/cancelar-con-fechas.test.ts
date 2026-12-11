import { describe, expect, it } from 'vitest';
import { cancelTimeline } from '@/features/portal/cancelTimeline';
import type { PortalPolicies } from '@/features/portal/portal';

const base = {
  booking_enabled: true, choose_professional: true, min_lead_minutes: 0, max_days_ahead: 30, auto_confirm: true,
  cancel_allowed: true, cancel_window_hours: 12, reschedule_max: 2, deposit_refund_hours: 24, deposit_on_cancel: 'credit',
} as PortalPolicies;

describe('Cancelar con fechas reales', () => {
  it('con adelanto arma los tres tramos con las horas de la cita', () => {
    const t = cancelTimeline({ policies: base, startsAt: '2026-12-03T12:45', price: 200, deposit: { amount: 60, on_cancel: 'credit', refund_hours: 24 }, now: new Date('2026-12-01T12:00') });

    expect(t.steps.map((s) => s.key)).toEqual(['credit', 'late']);
    expect(t.steps[0].until.getDate()).toBe(2);
    expect(t.steps[0].until.getHours()).toBe(12);
    expect(t.steps[1].until.getHours()).toBe(0);
    expect(t.after).toContain('Ya no puedes cancelar desde el portal');
    expect(t.ifMissed[0]).toContain('Pierdes el adelanto');
    expect(t.current).toBe('credit');
  });

  it('sin adelanto ni sanciones avisa que no se cobra nada', () => {
    const t = cancelTimeline({ policies: base, startsAt: '2026-12-03T12:45', price: 50, now: new Date('2026-12-03T06:00') });

    expect(t.steps.map((s) => s.key)).toEqual(['free']);
    expect(t.ifMissed).toEqual([]);
    expect(t.current).toBe('after');
  });

  it('con penalidad y bloqueo dice cuánto se cobra y qué pasa con la reserva en línea', () => {
    const policies: PortalPolicies = { ...base, noshow_fee_percent: 50, late_fee_percent: 30, late_cancel_counts: true, miss: { action: 'block', limit: 2, block_days: 30 } };
    const t = cancelTimeline({ policies, startsAt: '2026-12-03T12:45', price: 200, deposit: { amount: 60, on_cancel: 'credit', refund_hours: 24 } });

    expect(t.ifMissed[0]).toContain('50 %');
    expect(t.ifMissed[0]).toContain('que faltan los pagas en tu próxima visita');
    expect(t.ifMissed.join(' ')).toContain('no podrás volver a reservar en línea durante 30 días');
    expect(t.after).toContain('pierdes el adelanto');
    expect(t.after).toContain('cuenta como inasistencia');
  });
});
