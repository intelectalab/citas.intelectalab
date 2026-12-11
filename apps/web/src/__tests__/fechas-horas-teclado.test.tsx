import { describe, expect, it, vi } from 'vitest';
import { useState } from 'react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import DateField from '@/app/components/common/DateField';
import TimeField from '@/app/components/common/TimeField';
import { parseTypedDate, parseTypedTime } from '@/lib/typedDateTime';

function DateHarness({ initial = '', onChange, min, max }: { initial?: string; onChange?: (v: string) => void; min?: string; max?: string }) {
  const [value, setValue] = useState(initial);
  return <DateField ariaLabel="Fecha" value={value} min={min} max={max} onChange={(v) => { setValue(v); onChange?.(v); }} />;
}

function TimeHarness({ initial = '', onChange }: { initial?: string; onChange?: (v: string) => void }) {
  const [value, setValue] = useState(initial);
  return <TimeField ariaLabel="Hora" value={value} onChange={(v) => { setValue(v); onChange?.(v); }} />;
}

describe('Lectura de lo que se escribe', () => {
  it('entiende la fecha como dd/mm/aaaa y variantes', () => {
    expect(parseTypedDate('15/12/2026')).toBe('2026-12-15');
    expect(parseTypedDate('15122026')).toBe('2026-12-15');
    expect(parseTypedDate('5/1/27')).toBe('2027-01-05');
    expect(parseTypedDate('31/02/2026')).toBeNull();
    expect(parseTypedDate('hola')).toBeNull();
  });

  it('entiende la hora como 10:12, 1012 o 9', () => {
    expect(parseTypedTime('10:12')).toBe('10:12');
    expect(parseTypedTime('1012')).toBe('10:12');
    expect(parseTypedTime('912')).toBe('09:12');
    expect(parseTypedTime('9')).toBe('09:00');
    expect(parseTypedTime('25:00')).toBeNull();
    expect(parseTypedTime('10:75')).toBeNull();
  });
});

describe('Fecha con teclado', () => {
  it('se escribe la fecha y Enter la elige', async () => {
    const onChange = vi.fn();
    render(<DateHarness onChange={onChange} />);
    const trigger = screen.getByRole('button', { name: 'Fecha' });
    trigger.focus();
    await userEvent.keyboard('15/12/2026');
    expect(trigger.textContent).toContain('15/12/2026');
    await userEvent.keyboard('{Enter}');
    expect(onChange).toHaveBeenLastCalledWith('2026-12-15');
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('una fecha imposible no se guarda y avisa', async () => {
    const onChange = vi.fn();
    render(<DateHarness onChange={onChange} />);
    screen.getByRole('button', { name: 'Fecha' }).focus();
    await userEvent.keyboard('31/02/2026{Enter}');
    expect(onChange).not.toHaveBeenCalled();
    expect(screen.getByRole('status').textContent).toContain('Fecha no válida');
  });

  it('respeta el mínimo al escribir', async () => {
    const onChange = vi.fn();
    render(<DateHarness onChange={onChange} min="2026-12-10" />);
    screen.getByRole('button', { name: 'Fecha' }).focus();
    await userEvent.keyboard('01/12/2026{Enter}');
    expect(onChange).not.toHaveBeenCalled();
    expect(screen.getByRole('status').textContent).toContain('no se puede elegir');
  });

  it('la flecha abre el calendario y las flechas se mueven por días', async () => {
    const onChange = vi.fn();
    render(<DateHarness initial="2026-12-15" onChange={onChange} />);
    screen.getByRole('button', { name: 'Fecha' }).focus();
    await userEvent.keyboard('{ArrowDown}');
    expect(screen.getByRole('dialog', { name: 'Calendario: Fecha' })).toBeTruthy();
    expect((document.activeElement as HTMLElement).dataset.day).toBe('2026-12-15');
    await userEvent.keyboard('{ArrowRight}{ArrowDown}');
    expect((document.activeElement as HTMLElement).dataset.day).toBe('2026-12-23');
    await userEvent.keyboard('{PageDown}');
    expect((document.activeElement as HTMLElement).dataset.day).toBe('2027-01-23');
    await userEvent.keyboard('{Enter}');
    expect(onChange).toHaveBeenLastCalledWith('2027-01-23');
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Fecha' }));
  });

  it('Escape cierra el calendario y vuelve al campo', async () => {
    render(<DateHarness initial="2026-12-15" />);
    const trigger = screen.getByRole('button', { name: 'Fecha' });
    trigger.focus();
    await userEvent.keyboard('{ArrowDown}');
    await userEvent.keyboard('{Escape}');
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(document.activeElement).toBe(trigger);
  });

  it('cada día dice su fecha completa', async () => {
    render(<DateHarness initial="2026-12-15" />);
    await userEvent.click(screen.getByRole('button', { name: 'Fecha' }));
    expect(screen.getByRole('button', { name: /martes, 15 de diciembre de 2026/ }).getAttribute('aria-pressed')).toBe('true');
  });
});

describe('Hora con teclado', () => {
  it('se escribe 1012 y Enter la elige', async () => {
    const onChange = vi.fn();
    render(<TimeHarness onChange={onChange} />);
    const trigger = screen.getByRole('button', { name: 'Hora' });
    trigger.focus();
    await userEvent.keyboard('1012');
    expect(trigger.textContent).toContain('1012');
    await userEvent.keyboard('{Enter}');
    expect(onChange).toHaveBeenLastCalledWith('10:12');
    expect(trigger.textContent).toContain('10:12');
  });

  it('también con dos puntos, y al salir del campo se guarda', async () => {
    const onChange = vi.fn();
    render(<><TimeHarness onChange={onChange} /><button type="button">Otro</button></>);
    screen.getByRole('button', { name: 'Hora' }).focus();
    await userEvent.keyboard('9:45');
    await userEvent.tab();
    expect(onChange).toHaveBeenLastCalledWith('09:45');
  });

  it('una hora imposible no se guarda', async () => {
    const onChange = vi.fn();
    render(<TimeHarness onChange={onChange} />);
    screen.getByRole('button', { name: 'Hora' }).focus();
    await userEvent.keyboard('2599{Enter}');
    expect(onChange).not.toHaveBeenCalled();
    expect(screen.getByRole('status').textContent).toContain('Hora no válida');
  });

  it('con flechas se elige hora y minutos de la lista', async () => {
    const onChange = vi.fn();
    render(<TimeHarness initial="10:00" onChange={onChange} />);
    screen.getByRole('button', { name: 'Hora' }).focus();
    await userEvent.keyboard('{ArrowDown}');
    expect((document.activeElement as HTMLElement).dataset.hour).toBe('10');
    await userEvent.keyboard('{ArrowDown}{Enter}');
    expect(onChange).toHaveBeenLastCalledWith('11:00');
    expect((document.activeElement as HTMLElement).dataset.minute).toBe('00');
    await userEvent.keyboard('{ArrowDown}{ArrowDown}{Enter}');
    expect(onChange).toHaveBeenLastCalledWith('11:10');
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('las listas tienen nombre y opciones', async () => {
    render(<TimeHarness initial="10:00" />);
    await userEvent.click(screen.getByRole('button', { name: 'Hora' }));
    expect(screen.getByRole('listbox', { name: 'Hora' })).toBeTruthy();
    expect(screen.getByRole('listbox', { name: 'Minutos' })).toBeTruthy();
    expect(screen.getAllByRole('option', { selected: true }).map((o) => o.textContent)).toEqual(['10', '00']);
  });
});
