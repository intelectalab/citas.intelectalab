import { describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';
import { DEFAULT_BRAND, FONTS, cleanFont, fontStack, previewStyle, resolveColors } from '@/lib/brand';
import FontPicker from '@/features/personalization/components/FontPicker';

describe('letra de la marca', () => {
  it('acompaña a los colores y descarta la que no existe', () => {
    const colors = { ...DEFAULT_BRAND, font: 'nunito' };
    expect(resolveColors({ colors }).font).toBe('nunito');
    expect(previewStyle(resolveColors({ colors }), false)['--font-sans']).toBe(fontStack('nunito'));
    expect(cleanFont('comic')).toBeNull();
    expect(resolveColors({ colors: { ...DEFAULT_BRAND, font: 'x}body{display:none' } })).not.toHaveProperty('font');
    expect(previewStyle(DEFAULT_BRAND, false)).not.toHaveProperty('--font-sans');
  });

  it('muestra todas las letras, la heredada y avisa cuál se eligió', () => {
    const onChange = vi.fn();
    render(<FontPicker value={null} inherited="lora" onChange={onChange} />);
    expect(screen.getAllByRole('radio')).toHaveLength(FONTS.length + 1);
    expect(screen.getByRole('radio', { name: /La de la plataforma/ }).getAttribute('aria-checked')).toBe('true');
    expect(screen.getByText('Hoy es Lora')).toBeTruthy();
    fireEvent.click(screen.getByRole('radio', { name: /Nunito/ }));
    expect(onChange).toHaveBeenCalledWith('nunito');
  });
});
