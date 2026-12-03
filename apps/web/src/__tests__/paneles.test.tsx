import { describe, expect, it, vi } from 'vitest';
import { useState } from 'react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { AppModal } from '@/app/components/ui/modals/AppModal';

function DrawerHarness({ onClose }: { onClose?: () => void }) {
  const [open, setOpen] = useState(false);
  return (
    <>
      <button type="button" onClick={() => setOpen(true)}>Abrir</button>
      <FormDrawer isOpen={open} onClose={() => { setOpen(false); onClose?.(); }} title="Nuevo cliente">
        <input aria-label="Nombre" />
        <button type="button">Guardar</button>
      </FormDrawer>
    </>
  );
}

describe('Panel lateral', () => {
  it('es un diálogo con nombre y toma el foco al abrir', async () => {
    render(<DrawerHarness />);
    await userEvent.click(screen.getByRole('button', { name: 'Abrir' }));
    const dialog = screen.getByRole('dialog', { name: 'Nuevo cliente' });
    expect(dialog.contains(document.activeElement)).toBe(true);
  });

  it('atrapa el foco: Tab desde el último vuelve al primero y Shift+Tab al revés', async () => {
    render(<DrawerHarness />);
    await userEvent.click(screen.getByRole('button', { name: 'Abrir' }));
    const close = screen.getByRole('button', { name: 'Cerrar' });
    const save = screen.getByRole('button', { name: 'Guardar' });
    save.focus();
    await userEvent.tab();
    expect(document.activeElement).toBe(close);
    await userEvent.tab({ shift: true });
    expect(document.activeElement).toBe(save);
  });

  it('se cierra con Escape y devuelve el foco al botón que lo abrió', async () => {
    const onClose = vi.fn();
    render(<DrawerHarness onClose={onClose} />);
    const opener = screen.getByRole('button', { name: 'Abrir' });
    await userEvent.click(opener);
    await userEvent.keyboard('{Escape}');
    expect(onClose).toHaveBeenCalled();
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(document.activeElement).toBe(opener);
  });
});

describe('Ventana de confirmación', () => {
  it('es un diálogo, cierra con Escape y no mientras procesa', async () => {
    const onClose = vi.fn();
    const { rerender } = render(<AppModal isOpen title="¿Anular la venta?" message="No se puede deshacer." variant="danger" onConfirm={() => {}} onClose={onClose} />);
    expect(screen.getByRole('alertdialog', { name: '¿Anular la venta?' })).toBeTruthy();
    await userEvent.keyboard('{Escape}');
    expect(onClose).toHaveBeenCalledTimes(1);
    rerender(<AppModal isOpen isLoading title="¿Anular la venta?" message="No se puede deshacer." variant="danger" onConfirm={() => {}} onClose={onClose} />);
    await userEvent.keyboard('{Escape}');
    expect(onClose).toHaveBeenCalledTimes(1);
  });
});
