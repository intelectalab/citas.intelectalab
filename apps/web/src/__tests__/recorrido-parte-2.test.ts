import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';

const read = (path: string) => readFileSync(fileURLToPath(new URL(path, import.meta.url)), 'utf8');

describe('portal de la clienta', () => {
  it('apenas se guarda una reserva o un cambio de fecha, el portal vuelve a leer sus citas', () => {
    const flow = read('../features/portal/components/BookingFlow.tsx');
    const portal = read('../features/portal/components/Portal.tsx');
    expect(flow).toMatch(/setDone\(res\.data\);\s*onSaved\?\.\(\);/);
    expect(portal).toMatch(/onSaved=\{refresh\}/);
  });

  it('la hora que se guarda el horario no termina con dos puntos', () => {
    const hora = new Date(2026, 11, 12, 1, 10).toLocaleTimeString('es-PE', { hour: '2-digit', minute: '2-digit' }).replace(/\.$/, '');
    expect(`hasta las ${hora}. Termina`).not.toContain('..');
    expect(read('../features/portal/components/BookingFlow.tsx')).toContain(".replace(/\\.$/, '')}. Termina tu reserva");
  });
});
