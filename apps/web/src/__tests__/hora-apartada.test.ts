import { describe, expect, it } from 'vitest';
import { clockTime } from '@/lib/dates';

describe('hora del horario apartado', () => {
  it('se muestra en 24 horas, como el resto del portal', () => {
    const local = (h: number, m: number) => new Date(2026, 11, 17, h, m).toISOString();
    expect(clockTime(local(0, 39))).toBe('00:39');
    expect(clockTime(local(15, 5))).toBe('15:05');
    expect(clockTime(local(9, 0))).toBe('09:00');
  });
});
