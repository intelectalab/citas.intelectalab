import { describe, expect, it } from 'vitest';
import { markedTeeth, teethByLine, teethInZone, zoneFromTeeth } from './teeth';

describe('piezas dentales del presupuesto', () => {
  it('lee las piezas escritas en la línea y descarta números que no son piezas', () => {
    expect(teethInZone('Piezas 36, 37')).toEqual(['36', '37']);
    expect(teethInZone('Pieza 24 y 19, 2024')).toEqual(['24']);
    expect(teethInZone('Orden 1123')).toEqual([]);
    expect(teethInZone('Rostro completo')).toEqual([]);
    expect(teethInZone(null)).toEqual([]);
  });

  it('escribe las piezas elegidas en el orden de la boca', () => {
    expect(zoneFromTeeth(['21', '11'])).toBe('Piezas 11, 21');
    expect(zoneFromTeeth(['46'])).toBe('Pieza 46');
    expect(zoneFromTeeth([])).toBe('');
  });

  it('marca cada pieza con los tratamientos que la incluyen', () => {
    const lines = teethByLine([
      { description: 'Curación con resina', zone: 'Piezas 16, 17' },
      { description: 'Corona', zone: null, teeth: ['16'] },
      { description: 'Limpieza', zone: 'Boca completa' },
    ]);

    expect(lines.map((line) => line.item.description)).toEqual(['Curación con resina', 'Corona']);
    const marked = markedTeeth(lines);
    expect(marked.get('16')).toEqual(['Curación con resina', 'Corona']);
    expect(marked.get('17')).toEqual(['Curación con resina']);
    expect(marked.has('11')).toBe(false);
  });
});
