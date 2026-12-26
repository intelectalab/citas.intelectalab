import { describe, expect, it } from 'vitest';
import { DEFAULT_BRAND, checkPrimary, cleanHex, contrast, fromHsv, menuTokens, onColor, resolveColors, textOn, toHsv, tokens, tooSimilar } from '@/lib/brand';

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
      const vars = tokens({ primary, accent: primary, menu: '#001F3E', pair: false }, true)!;
      expect(contrast(vars.light['--brand-solid'], vars.light['--brand-on'])).toBeGreaterThanOrEqual(4.5);
      expect(contrast(primary, vars.light['--brand-accent-on'])).toBeGreaterThanOrEqual(4.5);
      expect(contrast(vars.dark['--brand-solid'], vars.dark['--brand-on'])).toBeGreaterThanOrEqual(4.5);
    }
  });

  it('los títulos y enlaces de marca se leen sobre el fondo de cada tema', () => {
    for (const primary of SAMPLES) {
      const vars = tokens({ primary, accent: primary, menu: '#001F3E', pair: false }, true)!;
      expect(contrast(vars.light['--brand-ink'], '#FFFFFF')).toBeGreaterThanOrEqual(7);
      expect(contrast(vars.dark['--brand-link'], '#0E1C2C')).toBeGreaterThanOrEqual(4.5);
    }
  });

  it('los colores de fábrica cumplen AA en ambos temas', () => {
    const light = tokens(DEFAULT_BRAND, true)!.light;
    expect(contrast(light['--brand-solid'], '#FFFFFF')).toBeGreaterThanOrEqual(4.5);
    expect(contrast(light['--brand-ink'], '#FFFFFF')).toBeGreaterThanOrEqual(7);
    expect(contrast(light['--brand-link'], '#FFFFFF')).toBeGreaterThanOrEqual(4.5);
    expect(contrast('#475569', '#FFFFFF')).toBeGreaterThanOrEqual(4.5);
    expect(contrast('#64748B', '#FFFFFF')).toBeGreaterThanOrEqual(4.5);
    expect(contrast(light['--brand-accent-on'], light['--brand-accent-solid'])).toBeGreaterThanOrEqual(4.5);
    expect(contrast(light['--brand-soft-ink'], '#FFFFFF')).toBeGreaterThanOrEqual(4.5);
    expect(contrast(light['--brand-soft-ink'], light['--brand-soft'])).toBeGreaterThanOrEqual(4.5);
    const dark = tokens(DEFAULT_BRAND, true)!.dark;
    expect(contrast(dark['--brand-on'], dark['--brand-solid'])).toBeGreaterThanOrEqual(4.5);
    expect(contrast(dark['--brand-link'], '#0E1C2C')).toBeGreaterThanOrEqual(4.5);
    expect(contrast(dark['--brand-soft-ink'], '#0E1C2C')).toBeGreaterThanOrEqual(4.5);
    expect(contrast('#A3B5C9', '#0E1C2C')).toBeGreaterThanOrEqual(4.5);
    expect(contrast('#EAF2F9', '#08131F')).toBeGreaterThanOrEqual(7);
  });

  const PAIRS = [
    ['#031B4E', '#00BDE0'], ['#30266D', '#F9669D'], ['#30266D', '#96B5D6'], ['#0A3365', '#F46700'], ['#0A3365', '#FFCD37'], ['#0A3365', '#D99A45'],
    ['#0A5CF4', '#18D3DB'], ['#0A5CF4', '#F5E739'], ['#11516A', '#1DA8A3'], ['#11516A', '#2BD4BD'], ['#11516A', '#8BC34A'], ['#0B3B81', '#2062C5'],
    ['#3D203F', '#DB479D'], ['#3D203F', '#B9A7E0'], ['#183B70', '#F05C89'], ['#183B70', '#FC9078'], ['#2A2D3A', '#E8645A'],
    ['#FFEE88', '#FFEE88'], ['#FFFFFF', '#FFFFFF'], ['#000000', '#000000'], ['#808080', '#808080'],
  ];

  it('con dos colores, todo el texto cumple AA en claro y oscuro, incluso con un principal ilegible', () => {
    for (const [dark, accent] of PAIRS) {
      const { light, dark: night, menuDark } = tokens({ primary: dark, accent, menu: dark, pair: true }, true)!;
      const name = `${dark} ${accent}`;
      expect(contrast(light['--brand-solid'], light['--brand-on']), name).toBeGreaterThanOrEqual(4.5);
      expect(contrast(light['--brand-ink'], '#FFFFFF'), name).toBeGreaterThanOrEqual(4.5);
      expect(contrast(light['--brand-link'], '#F1F4F8'), name).toBeGreaterThanOrEqual(4.5);
      expect(contrast(light['--brand-accent-on'], light['--brand-accent-solid']), name).toBeGreaterThanOrEqual(4.5);
      expect(contrast(light['--brand-cta'], light['--brand-cta-on']), name).toBeGreaterThanOrEqual(4.5);
      expect(light['--brand-cta'], name).toBe(accent);
      expect(contrast(light['--brand-soft-ink'], light['--brand-soft']), name).toBeGreaterThanOrEqual(4.5);
      expect(contrast(night['--brand-solid'], night['--brand-on']), name).toBeGreaterThanOrEqual(4.5);
      expect(contrast(night['--brand-ink'], '#0E1C2C'), name).toBeGreaterThanOrEqual(4.5);
      expect(contrast(night['--brand-link'], '#0E1C2C'), name).toBeGreaterThanOrEqual(4.5);
      expect(contrast(night['--brand-soft-ink'], '#0E1C2C'), name).toBeGreaterThanOrEqual(4.5);
      for (const menu of [light, menuTokens(menuDark)]) {
        expect(contrast(menu['--brand-menu'], menu['--brand-menu-ink']), name).toBeGreaterThanOrEqual(4.5);
        expect(contrast(menu['--brand-menu-active'], '#FFFFFF'), name).toBeGreaterThanOrEqual(4.5);
      }
      for (const ground of ['#E2E8F0', light['--brand-soft-tone']]) expect(contrast(light['--brand-ink'], ground), name).toBeGreaterThanOrEqual(4.5);
      expect(contrast(light['--brand-solid-soft'], light['--brand-solid']), name).toBeGreaterThanOrEqual(4.5);
      expect(contrast(menuDark, '#FFFFFF'), name).toBeGreaterThanOrEqual(4.5);
    }
  });

  it('con otra paleta no queda ningún color de la original', () => {
    const custom = tokens({ primary: '#1B4332', accent: '#95D5B2', menu: '#1B4332', pair: true }, true)!;
    const original = tokens(DEFAULT_BRAND, true)!;
    expect(Object.keys(custom.light).sort()).toEqual(Object.keys(original.light).sort());
    expect(Object.keys(custom.dark).sort()).toEqual(Object.keys(original.dark).sort());
    for (const key of Object.keys(custom.light).filter((k) => !['--brand-on', '--brand-menu-ink', '--brand-cta-on'].includes(k))) expect(custom.light[key as keyof typeof custom.light]).not.toBe(original.light[key as keyof typeof original.light]);
  });

  it('un negocio que ya tenía sus colores conserva la fórmula de antes', () => {
    const colors = resolveColors({ primary: '#0A5D3B', accent: null, menu: null, colors: { primary: '#0A5D3B', accent: '#01C6BC', menu: '#001F3E', pair: false } });
    expect(colors).toEqual({ primary: '#0A5D3B', accent: '#01C6BC', menu: '#001F3E', pair: false });
    expect(tokens(colors, true)!.light['--brand-menu']).toBe('#001F3E');
    expect(tokens(colors, true)!.light['--brand-cta']).toBe('#0A5D3B');
  });

  it('acepta códigos cortos, avisa si se parecen y la paleta va y vuelve sin cambiar el color', () => {
    expect(cleanHex('0af')).toBe('#00AAFF');
    expect(cleanHex('#12345')).toBeNull();
    expect(checkPrimary('#FFEE88').ok).toBe(false);
    expect(tooSimilar({ primary: '#222222', accent: '#2A2A2A' })).toBe(true);
    expect(tooSimilar({ primary: '#031B4E', accent: '#00BDE0' })).toBe(false);
    for (const color of [...PAIRS.flat(), ...SAMPLES]) expect(fromHsv(toHsv(color))).toBe(color);
  });
});
