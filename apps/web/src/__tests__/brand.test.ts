import { describe, expect, it } from 'vitest';
import { DEFAULT_BRAND, contrast, onColor, textOn, tokens } from '@/lib/brand';

const SAMPLES = ['#022340', '#1D4F91', '#0F766E', '#15803D', '#9F1239', '#7C3AED', '#B45309', '#334155', '#FFD400', '#84D0D9', '#F472B6', '#FFFFFF', '#808080', '#22C55E'];

describe('colores de marca y contraste', () => {
  it('elige texto blanco sobre colores oscuros y oscuro sobre colores claros', () => {
    expect(onColor('#022340')).toBe('#FFFFFF');
    expect(onColor('#FFD400')).toBe('#0F172A');
    expect(textOn('#FFD400').auto).toBe(true);
    expect(textOn('#022340').auto).toBe(false);
  });

  it('el texto encima de cualquier color de marca cumple AA (4.5:1) en tema claro y oscuro', () => {
    for (const primary of SAMPLES) {
      const vars = tokens({ ...DEFAULT_BRAND, primary, accent: primary }, true)!;
      expect(contrast(vars.light['--brand-solid'], vars.light['--brand-on'])).toBeGreaterThanOrEqual(4.5);
      expect(contrast(primary, vars.light['--brand-accent-on'])).toBeGreaterThanOrEqual(4.5);
      expect(contrast(vars.dark['--brand-solid'], vars.dark['--brand-on'])).toBeGreaterThanOrEqual(4.5);
    }
  });

  it('los títulos y enlaces de marca se leen sobre el fondo de cada tema', () => {
    for (const primary of SAMPLES) {
      const vars = tokens({ ...DEFAULT_BRAND, primary, accent: primary }, true)!;
      expect(contrast(vars.light['--brand-ink'], '#FFFFFF')).toBeGreaterThanOrEqual(7);
      expect(contrast(vars.dark['--brand-link'], '#0A1626')).toBeGreaterThanOrEqual(4.5);
    }
  });

  it('los colores de fábrica cumplen AA en ambos temas', () => {
    const light = tokens(DEFAULT_BRAND, true)!.light;
    expect(contrast(light['--brand-solid'], '#FFFFFF')).toBeGreaterThanOrEqual(4.5);
    expect(contrast(light['--brand-ink'], '#FFFFFF')).toBeGreaterThanOrEqual(7);
    expect(contrast(light['--brand-link'], '#FFFFFF')).toBeGreaterThanOrEqual(4.5);
    expect(contrast('#475569', '#FFFFFF')).toBeGreaterThanOrEqual(4.5);
    expect(contrast('#64748B', '#FFFFFF')).toBeGreaterThanOrEqual(4.5);
    expect(contrast('#2F6F9F', '#FFFFFF')).toBeGreaterThanOrEqual(4.5);
    expect(contrast('#84D0D9', '#101F33')).toBeGreaterThanOrEqual(4.5);
    expect(contrast('#98ABC1', '#101F33')).toBeGreaterThanOrEqual(4.5);
    expect(contrast('#DBE3EC', '#0A1626')).toBeGreaterThanOrEqual(7);
  });
});
