import { describe, expect, it, vi } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import QuickCreate from '@/app/components/layout/QuickCreate';

vi.mock('next/navigation', () => ({
  usePathname: () => '/agenda',
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
}));

vi.mock('@/hooks/useAuth', () => ({
  useAuth: () => ({ user: { id: 1, tenant: { id: 't', rules: {} } }, can: () => true, hasModule: () => true }),
}));

vi.mock('@/hooks/useVocabulary', () => ({
  useVocabulary: () => ({ client: 'Paciente', pick: (_: string, a: string) => a }),
}));

describe('Menús y avisos que no se salen de la pantalla del celular', () => {
  it('el menú «Crear» ocupa el ancho de la pantalla en celular y en computadora sigue alineado al botón', async () => {
    render(<QuickCreate />);
    await userEvent.click(screen.getByRole('button', { name: 'Crear' }));
    const menu = screen.getByRole('menu');

    expect(menu.className).toContain('absolute right-0 top-full mt-2 w-64');
    expect(menu.className).toContain('max-sm:fixed');
    expect(menu.className).toContain('max-sm:left-3');
    expect(menu.className).toContain('max-sm:right-3');
  });

  it('el motivo del botón principal apagado se ancla a los bordes de la pantalla solo en celular', () => {
    const css = readFileSync(resolve(__dirname, '../app/components/ui/table/DataTable.module.css'), 'utf8');
    const celular = css.slice(css.indexOf('@media (max-width: 640px)'));
    const regla = celular.slice(celular.indexOf('.blockedReason {'), celular.indexOf('}', celular.indexOf('.blockedReason {')));

    expect(regla).toContain('position: fixed');
    expect(regla).toContain('left: 1rem');
    expect(regla).toContain('right: 1rem');
    expect(css.slice(0, css.indexOf('@media'))).toMatch(/\.blockedReason \{[^}]*right: 0;[^}]*width: 18rem;/);
  });
});
