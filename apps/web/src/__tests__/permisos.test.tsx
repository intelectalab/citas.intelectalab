import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import Can, { noPermission } from '@/app/components/common/Can';

const allowed = new Set<string>();

vi.mock('@/hooks/useAuth', () => ({
  useAuth: () => ({ can: (permission: string) => allowed.has(permission), user: null, hasModule: () => true }),
}));

describe('Botón según permisos', () => {
  beforeEach(() => allowed.clear());

  it('con permiso el botón funciona normal', async () => {
    allowed.add('agenda.create');
    const onClick = vi.fn();
    render(<Can permission="agenda.create" what="agendar citas"><button type="button" onClick={onClick}>Nueva cita</button></Can>);
    const button = screen.getByRole('button', { name: 'Nueva cita' });
    expect(button.getAttribute('aria-disabled')).toBeNull();
    await userEvent.click(button);
    expect(onClick).toHaveBeenCalled();
  });

  it('sin permiso se ve deshabilitado, no hace nada y explica el motivo', async () => {
    const onClick = vi.fn();
    render(<Can permission="agenda.create" what="agendar citas"><button type="button" onClick={onClick}>Nueva cita</button></Can>);
    const button = screen.getByRole('button', { name: 'Nueva cita' });
    expect(button.getAttribute('aria-disabled')).toBe('true');
    await userEvent.click(button);
    expect(onClick).not.toHaveBeenCalled();
    expect(screen.getByRole('tooltip').textContent).toContain(noPermission('agendar citas'));
  });

  it('el motivo también se lee con teclado', async () => {
    render(<Can permission="blocks.create" what="bloquear horarios"><button type="button">Bloquear horario</button></Can>);
    await userEvent.tab();
    const button = screen.getByRole('button', { name: 'Bloquear horario' });
    expect(document.activeElement).toBe(button);
    const describedBy = button.getAttribute('aria-describedby')!;
    expect(document.getElementById(describedBy)?.textContent).toContain('bloquear horarios');
  });

  it('puede ocultarse cuando la pantalla lo pide', () => {
    render(<Can permission="x.y" hide><button type="button">Oculto</button></Can>);
    expect(screen.queryByRole('button')).toBeNull();
  });
});
