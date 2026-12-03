import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, readdirSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const contracts = join(root, 'packages', 'contracts');
const check = process.argv.includes('--check');
const cli = join(root, 'apps', 'web', 'node_modules', 'openapi-typescript', 'bin', 'cli.js');

const jobs = [
  [join(root, 'apps', 'api', 'openapi', 'openapi.yaml'), join(contracts, 'src', 'api-v1.ts')],
  [join(contracts, 'openapi', 'panel.yaml'), join(contracts, 'src', 'panel.ts')],
];

const modules = join(contracts, 'openapi', 'panel');
if (existsSync(modules)) {
  mkdirSync(join(contracts, 'src', 'panel'), { recursive: true });
  for (const file of readdirSync(modules).filter((f) => f.endsWith('.yaml')).sort()) {
    jobs.push([join(modules, file), join(contracts, 'src', 'panel', file.replace(/\.yaml$/, '.ts'))]);
  }
}

let failed = false;
for (const [input, output] of jobs) {
  try {
    execFileSync(process.execPath, [cli, input, '-o', output, ...(check ? ['--check'] : [])], { stdio: 'inherit' });
  } catch {
    failed = true;
  }
}

if (failed) {
  console.error(check ? 'Hay tipos del contrato sin regenerar: corre npm run contracts.' : 'No se pudieron generar todos los tipos.');
  process.exit(1);
}
