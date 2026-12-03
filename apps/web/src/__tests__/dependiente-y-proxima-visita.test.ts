import { describe, expect, it } from 'vitest';
import { dependentLines } from '@/features/appointments/appointments';
import { nextVisitHint } from '@/features/sales/sales';

describe('mascota o dependiente en el detalle de la cita', () => {
  it('la mascota muestra sus datos y una segunda línea con color, esterilizado y microchip', () => {
    const lines = dependentLines({ kind: 'pet', species: 'Perro', breed: 'Beagle', sex: 'Macho', age: '3 años', weight: '12.4 kg', color: 'Tricolor', sterilized: true, microchip: '985112003456789' });
    expect(lines.main).toBe('Perro · Beagle · Macho · 3 años · 12.4 kg');
    expect(lines.extra).toBe('Color: Tricolor · Esterilizado · Microchip 985112003456789');
  });

  it('una persona muestra parentesco y documento', () => {
    const lines = dependentLines({ kind: 'child', species: null, breed: null, sex: 'Masculino', age: '8 meses', relationship: 'Hijo(a)', document: '78945612', sterilized: null });
    expect(lines.main).toBe('Hijo(a) · Masculino · 8 meses');
    expect(lines.extra).toBe('Documento 78945612');
  });

  it('sin detalle usa la especie que venga y no deja segunda línea', () => {
    expect(dependentLines(null, 'Gato')).toEqual({ main: 'Gato', extra: '' });
    expect(dependentLines({ kind: 'pet', species: null, breed: null, sex: null, age: null, sterilized: false })).toEqual({ main: '', extra: 'Sin esterilizar' });
  });
});

describe('fecha sugerida de la próxima visita', () => {
  it('con los días del servicio dice en cuántos días', () => {
    const text = nextVisitHint({ suggested_from: 'service', suggested_days: 21, suggested_date: '2026-12-23' });
    expect(text.startsWith(' Lo ideal es que vuelva el ')).toBe(true);
    expect(text).toContain('23 de diciembre');
    expect(text.endsWith('(en 21 días).')).toBe(true);
  });

  it('con la costumbre de la clienta dice cada cuánto suele volver', () => {
    const text = nextVisitHint({ suggested_from: 'history', suggested_days: 28, suggested_date: '2026-12-30' });
    expect(text.startsWith(' Suele volver cada 28 días: lo ideal sería el ')).toBe(true);
    expect(text).toContain('30 de diciembre');
  });

  it('sin fecha no agrega nada', () => {
    expect(nextVisitHint({ suggested_from: null, suggested_days: null, suggested_date: null })).toBe('');
  });
});
