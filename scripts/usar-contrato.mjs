import { readFileSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const ts = createRequire(join(root, 'apps', 'web', 'package.json'))('typescript');

const [group, ...args] = process.argv.slice(2);
if (!group || !args.length) {
  console.error('Uso: node scripts/usar-contrato.mjs AgendaSchemas archivo.tsx:Tipo,Tipo[=Esquema] ...');
  process.exit(1);
}

for (const arg of args) {
  const at = arg.lastIndexOf(':');
  const file = resolve(arg.slice(0, at));
  const map = new Map(arg.slice(at + 1).split(',').filter(Boolean).map((item) => {
    const [name, schema] = item.split('=');
    return [name, schema || name];
  }));
  let text = readFileSync(file, 'utf8');
  const source = ts.createSourceFile(file, text, ts.ScriptTarget.Latest, true);
  const edits = [];
  source.forEachChild((node) => {
    if (!(ts.isInterfaceDeclaration(node) || ts.isTypeAliasDeclaration(node)) || !map.has(node.name.text)) return;
    const exported = node.modifiers?.some((m) => m.kind === ts.SyntaxKind.ExportKeyword);
    edits.push([node.getStart(source), node.getEnd(), `${exported ? 'export ' : ''}type ${node.name.text} = ${group}['${map.get(node.name.text)}'];`]);
    map.delete(node.name.text);
  });
  if (map.size) {
    console.error(`En ${file} no encontré: ${[...map.keys()].join(', ')}`);
    process.exit(1);
  }
  for (const [start, end, value] of edits.sort((a, b) => b[0] - a[0])) text = text.slice(0, start) + value + text.slice(end);
  if (!new RegExp(`import type \\{[^}]*\\b${group}\\b[^}]*\\} from '@/types/panel'`).test(text)) {
    const imports = [...text.matchAll(/^import[\s\S]*?;\s*$/gm)];
    const last = imports.length ? imports[imports.length - 1] : null;
    const line = `import type { ${group} } from '@/types/panel';\n`;
    const directive = text.match(/^(['"]use client['"];?\s*\n)/);
    if (last) text = text.slice(0, last.index + last[0].length) + '\n' + line.trimEnd() + text.slice(last.index + last[0].length);
    else if (directive) text = directive[0] + line + text.slice(directive[0].length);
    else text = line + text;
  }
  writeFileSync(file, text);
  console.log(`${file}: ${edits.length} tipos`);
}
