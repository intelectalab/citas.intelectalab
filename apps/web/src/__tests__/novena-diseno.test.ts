import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';
import { contrast, inkOn } from '@/lib/brand';

const read = (path: string) => readFileSync(fileURLToPath(new URL(path, import.meta.url)), 'utf8');

const split = (css: string) => {
  const blocks: string[] = [];
  let at = css.indexOf('@media (max-width: 640px)');
  while (at >= 0) {
    let depth = 0;
    let end = css.indexOf('{', at);
    for (let i = end; i < css.length; i++) {
      if (css[i] === '{') depth++;
      if (css[i] === '}') depth--;
      if (depth === 0) { end = i; break; }
    }
    blocks.push(css.slice(at, end + 1));
    at = css.indexOf('@media (max-width: 640px)', end);
  }
  return { mobile: blocks.join(' '), desktop: blocks.reduce((rest, block) => rest.replace(block, ''), css) };
};

describe('texto sobre el color de la empresa', () => {
  it('pone texto oscuro sobre colores claros y blanco sobre oscuros', () => {
    expect(inkOn('#FDE68A')).toBe('#0F172A');
    expect(inkOn('#022340')).toBe('#FFFFFF');
    expect(contrast('#FACC15', inkOn('#FACC15'))).toBeGreaterThanOrEqual(4.5);
  });

  it('si el color no es válido deja el texto blanco de siempre', () => {
    expect(inkOn(null)).toBe('#FFFFFF');
    expect(inkOn(undefined)).toBe('#FFFFFF');
    expect(inkOn('rojo')).toBe('#FFFFFF');
  });
});

describe('áreas táctiles de 44 px solo en celular', () => {
  it('los botones de ícono, cierres y paginación crecen solo bajo 640 px', () => {
    const { mobile, desktop } = split(read('../app/globals.css'));
    expect(mobile).toContain('min-height: 44px');
    expect(mobile).toContain("button[aria-label='Cerrar']");
    expect(mobile).toContain('[data-page]');
    expect(desktop).not.toContain('min-height: 44px');
  });

  it('los controles compartidos de la tabla crecen solo bajo 640 px', () => {
    const { mobile, desktop } = split(read('../app/components/ui/table/DataTable.module.css'));
    expect(mobile).toMatch(/\.pageBtn \{\s*width: 2\.75rem;\s*height: 2\.75rem;/);
    expect(mobile).toContain('.viewToggleBtn');
    expect(desktop).not.toContain('2.75rem');
  });
});
