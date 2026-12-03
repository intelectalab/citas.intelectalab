import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { describe, expect, it } from 'vitest';

const src = join(__dirname, '..');
const darkScreens = [/Sidebar\.tsx$/, /kiosko[\\/]\[code\][\\/]page\.tsx$/];
const darkLines = [/border-t border-white\/10/, /bg-white\/10 text-white/];
const lightGray = /(?<![\w:-])text-slate-400(?![\w/-])/;

const files = (dir: string): string[] =>
  readdirSync(dir).flatMap((name) => {
    const path = join(dir, name);
    if (statSync(path).isDirectory()) return name === '__tests__' ? [] : files(path);
    return /\.tsx?$/.test(name) ? [path] : [];
  });

describe('texto gris legible', () => {
  it('las pantallas claras no usan el gris claro que no pasa el contraste', () => {
    const found = files(src)
      .filter((path) => !darkScreens.some((r) => r.test(path)))
      .flatMap((path) =>
        readFileSync(path, 'utf8').split('\n').flatMap((line, index) =>
          lightGray.test(line) && !darkLines.some((r) => r.test(line)) ? [`${relative(src, path)}:${index + 1}`] : [],
        ),
      );
    expect(found).toEqual([]);
  });
});
