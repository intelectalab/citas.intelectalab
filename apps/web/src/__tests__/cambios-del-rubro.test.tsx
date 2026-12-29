import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const get = vi.fn();
vi.mock('@/lib/axios', () => ({ api: { get: (...args: unknown[]) => get(...args), post: vi.fn() } }));

import BusinessTypeTenants from '@/features/business-types/components/BusinessTypeTenants';

const change = (key: string, label: string, before: string, after: string, effect: string) => ({ part: 'default_rules', key, label, before, after, effect });
const tenant = (changes: unknown[]) => [{ id: 't1', name: 'Barbería Don Filo', status: 'active', synced_at: '2026-10-20T12:00:00Z', outdated: ['default_rules'], changes }];
const show = () => render(<BusinessTypeTenants businessTypeId="b1" businessTypeName="Barbería" refreshKey={0} onApplied={() => {}} />);

describe('cambios del rubro por empresa', () => {
  beforeEach(() => get.mockReset());

  it('muestra el valor de hoy, el nuevo y lo que la empresa conserva', async () => {
    get.mockResolvedValue({ data: tenant([
      change('a', 'Cancelación sin penalidad', '12', '2', 'changes'),
      change('b', 'Permitir propinas', 'Sí', 'No', 'own'),
      change('c', 'Cargo por no asistir', '0', '0', 'none'),
    ]) });
    show();

    expect((await screen.findByText(/Cancelación sin penalidad/)).textContent).toMatch(/12.*2/);
    expect(screen.getByText(/conserva lo que eligió la empresa \(Sí\); el rubro trae No/)).toBeTruthy();
    expect(screen.getByText(/Cargo por no asistir: sigue en 0/)).toBeTruthy();
  });

  it('sin cambios reales la empresa sale al día y no se ofrece aplicar', async () => {
    get.mockResolvedValue({ data: [{ ...tenant([])[0], outdated: [] }] });
    show();
    expect(await screen.findByText('Al día')).toBeTruthy();
    expect(screen.queryByText(/Aplicar a/)).toBeNull();
  });

  it('guarda los que sobran detrás de «Ver más»', async () => {
    get.mockResolvedValue({ data: tenant(['a', 'b', 'c', 'd', 'e', 'f'].map((k) => change(k, `Regla ${k}`, '1', '2', 'changes'))) });
    show();
    fireEvent.click(await screen.findByText('Ver 2 más'));
    expect(screen.getByText(/Regla f/)).toBeTruthy();
    fireEvent.click(screen.getByText('Ver menos'));
    expect(screen.queryByText(/Regla f/)).toBeNull();
  });
});
