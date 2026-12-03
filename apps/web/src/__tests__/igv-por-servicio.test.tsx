import { useState } from 'react';
import { describe, expect, it } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import TaxRows, { taxBreakdown } from '@/features/sales/components/TaxRows';
import TaxModeField from '@/features/services/components/TaxModeField';
import { taxBadge, taxChoiceOf, taxNote, taxPayload, type TaxChoice } from '@/features/services/services';

const rules = { 'pos.tax_rate': 18, 'pos.prices_include_tax': true };

describe('IGV de cada servicio o producto', () => {
  it('sin elegir nada sigue a la empresa', () => {
    expect(taxChoiceOf({})).toEqual({ mode: 'company', rate: '' });
    expect(taxNote(rules, {})).toBe('IGV 18 % incluido');
    expect(taxBadge({})).toBeNull();
  });

  it('exonerado, inafecto y otra tasa se leen claro', () => {
    expect(taxNote(rules, { tax_mode: 'exonerated' })).toBe('exonerado de IGV');
    expect(taxBadge({ tax_mode: 'unaffected' })).toBe('Inafecto');
    expect(taxBadge({ tax_mode: 'custom', tax_rate: '10.00' })).toBe('IGV 10 %');
    expect(taxPayload({ mode: 'custom', rate: '10' })).toEqual({ tax_mode: 'custom', tax_rate: 10 });
    expect(taxPayload({ mode: 'company', rate: '10' })).toEqual({ tax_mode: 'company', tax_rate: null });
  });

  it('el campo pide la tasa solo cuando se elige «Otra tasa»', async () => {
    function Probe() {
      const [value, setValue] = useState<TaxChoice>({ mode: 'company', rate: '' });
      return <TaxModeField value={value} onChange={setValue} companyRate={18} what="este servicio" />;
    }
    const { container } = render(<Probe />);

    expect(container.querySelector('input[name="tax_rate"]')).toBeNull();
    await userEvent.click(screen.getByRole('combobox', { name: 'IGV' }));
    expect(screen.queryByText('Seleccione una opción...')).toBeNull();
    await userEvent.click(screen.getByRole('option', { name: 'Otra tasa' }));

    expect(container.querySelector('input[name="tax_rate"]')).not.toBeNull();
    expect(screen.getByText(/Confírmala con tu contador/)).toBeTruthy();
  });
});

describe('Totales con IGV mixto', () => {
  it('sin desglose muestra lo de siempre', () => {
    const { container } = render(<div><TaxRows total={118} tax={18} taxRate={18} included /></div>);

    expect(container.querySelectorAll('[data-tax-row]')).toHaveLength(2);
    expect(container.textContent).toContain('Op. gravada');
    expect(container.textContent).toContain('IGV 18% (incluido en el precio)');
  });

  it('con exonerado e inafecto agrega sus filas y la gravada no los incluye', () => {
    const detail = { exonerated: 130, unaffected: 50, rates: [{ rate: 18, base: 50.85, tax: 9.15 }] };
    const { container } = render(<div><TaxRows total={240} tax={9.15} taxRate={18} detail={detail} /></div>);

    expect(taxBreakdown({ total: 240, tax: 9.15, taxRate: 18, detail }).taxed).toBe(50.85);
    expect(container.querySelector('[data-tax-row="exonerated"]')!.textContent).toContain('130.00');
    expect(container.querySelector('[data-tax-row="unaffected"]')!.textContent).toContain('50.00');
  });

  it('con varias tasas no muestra una sola', () => {
    const detail = { exonerated: 0, unaffected: 0, rates: [{ rate: 18, base: 100, tax: 18 }, { rate: 10, base: 100, tax: 10 }] };

    expect(taxBreakdown({ total: 228, tax: 28, taxRate: 18, detail }).label).toBe('IGV');
  });
});
