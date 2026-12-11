import { describe, expect, it } from 'vitest';
import { render } from '@testing-library/react';
import { repeatDaysShown, toggleRepeatDay } from '@/features/blocks/blocks';
import { ResolveResult } from '@/features/blocks/components/ResolveAffected';
import { waitlistTimeLabel } from '@/features/portal/portal';

describe('Bloqueo que se repite cada semana', () => {
  it('muestra marcado el día en que empieza', () => {
    expect(repeatDaysShown([], '2026-12-11')).toEqual([5]);
  });

  it('al marcar otro día no se pierde el día en que empieza', () => {
    expect(toggleRepeatDay([], '2026-12-11', 1)).toEqual([5, 1]);
  });

  it('se puede desmarcar el día en que empieza', () => {
    expect(toggleRepeatDay([], '2026-12-11', 5)).toEqual([]);
    expect(toggleRepeatDay([5, 1], '2026-12-11', 5)).toEqual([1]);
  });
});

describe('Resultado de reprogramar o cancelar en lote', () => {
  it('se ve aunque ya no queden citas por resolver', () => {
    const { container } = render(<ResolveResult result={{ ok: true, text: 'Se reprogramaron 2 citas.', failed: [], moved: [{ code: 'C-0001', to: '15 dic 2026, 09:00' }] }} />);

    expect(container.textContent).toContain('Se reprogramaron 2 citas.');
    expect(container.textContent).toContain('C-0001');
  });

  it('no muestra nada si todavía no se hizo nada', () => {
    const { container } = render(<ResolveResult result={null} />);

    expect(container.textContent).toBe('');
  });
});

describe('Lista de espera por días en el portal', () => {
  const dia = (day: number, from: string | null = null, to: string | null = null) => ({ day, from, to });

  it('dice la hora de cada día sin mezclarlos', () => {
    expect(waitlistTimeLabel({ windows: [dia(1), dia(4, '13:00')], time_from: null, time_to: null } as never))
      .toBe('los lunes a cualquier hora y los jueves por la tarde');
  });

  it('si todos los días sirven a cualquier hora, solo nombra los días', () => {
    expect(waitlistTimeLabel({ windows: [dia(1), dia(3), dia(6)], time_from: null, time_to: null } as never))
      .toBe('los lunes, miércoles y sábados');
  });

  it('sin días elegidos usa la hora de siempre', () => {
    expect(waitlistTimeLabel({ windows: [], time_from: '09:00', time_to: '12:00' } as never)).toBe('entre las 09:00 y las 12:00');
    expect(waitlistTimeLabel({ windows: [], time_from: null, time_to: null } as never)).toBe('a cualquier hora');
  });
});
