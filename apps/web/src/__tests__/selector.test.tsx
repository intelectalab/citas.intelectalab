import { describe, expect, it, vi } from 'vitest';
import { useState } from 'react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import Select from '@/app/components/common/Select';

const OPTIONS = [
  { value: 'lima', label: 'Lima' },
  { value: 'cusco', label: 'Cusco' },
  { value: 'piura', label: 'Piura' },
];

function Harness({ onPick, error }: { onPick?: (value: string | number) => void; error?: string }) {
  const [value, setValue] = useState<string | number>('');
  return <Select label="Sede" options={OPTIONS} value={value} error={error} onChange={(e) => { setValue(e.target.value); onPick?.(e.target.value); }} />;
}

describe('Selector propio', () => {
  it('se abre con el ratón y elige una opción', async () => {
    const onPick = vi.fn();
    render(<Harness onPick={onPick} />);
    await userEvent.click(screen.getByRole('combobox', { name: 'Sede' }));
    await userEvent.click(screen.getByRole('option', { name: 'Cusco' }));
    expect(onPick).toHaveBeenCalledWith('cusco');
    expect(screen.getByRole('combobox', { name: 'Sede' }).textContent).toContain('Cusco');
  });

  it('se usa solo con teclado: Tab, flechas y Enter', async () => {
    const onPick = vi.fn();
    render(<Harness onPick={onPick} />);
    await userEvent.tab();
    const combo = screen.getByRole('combobox', { name: 'Sede' });
    expect(document.activeElement).toBe(combo);
    await userEvent.keyboard('{ArrowDown}');
    expect(combo.getAttribute('aria-expanded')).toBe('true');
    await userEvent.keyboard('{ArrowDown}{ArrowDown}{Enter}');
    expect(onPick).toHaveBeenCalledWith('cusco');
    expect(document.activeElement).toBe(combo);
  });

  it('marca el error para lectores de pantalla', () => {
    render(<Harness error="Elige una sede." />);
    expect(screen.getByRole('combobox', { name: 'Sede' }).getAttribute('aria-invalid')).toBe('true');
    expect(screen.getByText('Elige una sede.')).toBeTruthy();
  });
});
