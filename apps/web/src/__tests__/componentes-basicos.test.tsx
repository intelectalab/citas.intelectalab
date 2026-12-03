import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import Button from '@/app/components/common/Button';
import Switch from '@/app/components/common/Switch';
import Badge from '@/app/components/common/Badge';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { Pager } from '@/app/components/common/Pager';
import InfoTip from '@/app/components/common/InfoTip';

describe('Botón', () => {
  it('se acciona con clic y con teclado', async () => {
    const onClick = vi.fn();
    render(<Button variant="primary" onClick={onClick}>Guardar</Button>);
    const button = screen.getByRole('button', { name: 'Guardar' });
    await userEvent.click(button);
    button.focus();
    await userEvent.keyboard('{Enter}');
    expect(onClick).toHaveBeenCalledTimes(2);
    expect(button.className).toContain('bg-brand');
  });

  it('deshabilitado no responde', async () => {
    const onClick = vi.fn();
    render(<Button variant="secondary" disabled onClick={onClick}>Cancelar</Button>);
    await userEvent.click(screen.getByRole('button', { name: 'Cancelar' }));
    expect(onClick).not.toHaveBeenCalled();
  });
});

describe('Interruptor', () => {
  it('tiene nombre, estado y cambia con espacio', async () => {
    const onChange = vi.fn();
    render(<Switch checked={false} onChange={onChange} label="Recordatorios" />);
    const sw = screen.getByRole('switch', { name: 'Recordatorios' });
    expect(sw.getAttribute('aria-checked')).toBe('false');
    sw.focus();
    await userEvent.keyboard(' ');
    expect(onChange).toHaveBeenCalledWith(true);
  });
});

describe('Etiqueta de estado', () => {
  it('muestra el texto con el tono pedido', () => {
    render(<Badge tone="bg-emerald-50 text-emerald-700">Pagado</Badge>);
    expect(screen.getByText('Pagado').className).toContain('text-emerald-700');
  });
});

describe('Avisos', () => {
  it('el error se anuncia y no aparece vacío', () => {
    const { rerender } = render(<ErrorAlert message="" />);
    expect(screen.queryByRole('alert')).toBeNull();
    rerender(<ErrorAlert message="Falta el teléfono." />);
    expect(screen.getByRole('alert').textContent).toBe('Falta el teléfono.');
  });

  it('el aviso de éxito muestra el texto', () => {
    render(<SuccessAlert message="Guardado." />);
    expect(screen.getByText('Guardado.')).toBeTruthy();
  });
});

describe('Paginación', () => {
  it('desactiva la anterior en la primera página y avanza', async () => {
    const onChange = vi.fn();
    render(<Pager page={1} pages={3} onChange={onChange} />);
    expect((screen.getByRole('button', { name: 'Página anterior' }) as HTMLButtonElement).disabled).toBe(true);
    await userEvent.click(screen.getByRole('button', { name: 'Página siguiente' }));
    expect(onChange).toHaveBeenCalledWith(2);
    expect(screen.getByText('Página 1 de 3')).toBeTruthy();
  });
});

describe('Ayuda breve', () => {
  it('muestra el texto al pulsarla y se cierra con Escape', async () => {
    render(<InfoTip label="Qué es la seña" text="Es el adelanto que deja el cliente." />);
    await userEvent.click(screen.getByRole('button', { name: 'Qué es la seña' }));
    expect(screen.getByRole('tooltip').textContent).toContain('adelanto');
    await userEvent.keyboard('{Escape}');
    expect(screen.queryByRole('tooltip')).toBeNull();
  });
});
