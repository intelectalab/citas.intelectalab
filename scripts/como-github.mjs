import { spawnSync } from 'node:child_process';
import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const api = join(root, 'apps', 'api');
const web = join(root, 'apps', 'web');
const e2e = join(root, 'e2e');
const args = process.argv.slice(2);
const withBrowser = !args.includes('--sin-navegador');
const CI_DB = 'erp_saas_ci_test';
const CONTAINER = process.env.E2E_PG_CONTAINER || 'erp_postgres';
const results = [];

function step(name, cmd, cmdArgs, cwd, env = {}) {
  console.log(`\n=== ${name}`);
  const started = Date.now();
  const result = spawnSync(cmd, cmdArgs, { cwd, stdio: 'inherit', shell: process.platform === 'win32', env: { ...process.env, ...env } });
  const ok = result.status === 0;
  results.push({ name, ok, seconds: Math.round((Date.now() - started) / 1000) });
  if (!ok) finish(1);
}

function finish(code) {
  console.log('\n=== Resumen');
  for (const r of results) console.log(`${r.ok ? 'BIEN ' : 'FALLA'}  ${r.name} (${r.seconds} s)`);
  console.log(code === 0 ? '\nTodo pasa como en GitHub.' : '\nAlgo falla: GitHub también fallaría.');
  process.exit(code);
}

function files(dir) {
  return readdirSync(dir).flatMap((name) => {
    const path = join(dir, name);
    return statSync(path).isDirectory() ? files(path) : [path];
  });
}

function localOnlyReads() {
  console.log('\n=== Pruebas que leen carpetas que no se suben');
  const local = /(Correcciones|Actualizaciones|PROTOTIPO|Documentaci[oó]n|Respaldos)\//;
  const found = [...files(join(api, 'tests')), ...files(join(e2e, 'tests'))]
    .filter((path) => /\.(php|ts)$/.test(path))
    .filter((path) => {
      const text = readFileSync(path, 'utf8');
      return local.test(text) && !/is_file|file_exists|existsSync/.test(text);
    });
  for (const path of found) console.log(`  ${relative(root, path)} lee una carpeta local sin revisar si existe`);
  results.push({ name: 'Pruebas que leen carpetas que no se suben', ok: found.length === 0, seconds: 0 });
  if (found.length) finish(1);
}

function leftovers() {
  console.log('\n=== Restos de compilaciones y pruebas temporales');
  const found = [];
  for (const name of readdirSync(web)) {
    if (/^\.next-/.test(name)) found.push(`apps/web/${name} (carpeta de una compilación aparte)`);
  }
  for (const name of readdirSync(api)) {
    if (/^phpunit\..+\.xml$/.test(name)) found.push(`apps/api/${name} (configuración de pruebas temporal)`);
  }
  for (const name of ['tsconfig.json', 'next-env.d.ts', 'next.config.ts']) {
    const path = join(web, name);
    if (existsSync(path) && /\.next-|NEXT_DIST_DIR/.test(readFileSync(path, 'utf8'))) found.push(`apps/web/${name} apunta a una compilación aparte`);
  }
  const untracked = spawnSync('git', ['ls-files', '--others', '--exclude-standard'], { cwd: root, encoding: 'utf8', maxBuffer: 1 << 28 }).stdout.split('\n').filter(Boolean);
  if (untracked.length > 300) {
    const byFolder = {};
    for (const path of untracked) {
      const folder = path.split('/').slice(0, 3).join('/');
      byFolder[folder] = (byFolder[folder] || 0) + 1;
    }
    const top = Object.entries(byFolder).sort((a, b) => b[1] - a[1]).slice(0, 5).map(([f, n]) => `${f} (${n})`).join(', ');
    found.push(`${untracked.length} archivos nuevos sin subir, demasiados: ${top}`);
  }
  for (const line of found) console.log(`  ${line}`);
  results.push({ name: 'Restos de compilaciones y pruebas temporales', ok: found.length === 0, seconds: 0 });
  if (found.length) finish(1);
}

function psql(sql) {
  return spawnSync('docker', ['exec', CONTAINER, 'psql', '-U', 'postgres', '-c', sql], { stdio: 'pipe', encoding: 'utf8' });
}

leftovers();
localOnlyReads();

step('API: paquetes sin fallas de seguridad', 'composer', ['audit', '--locked', '--abandoned=ignore'], api);
step('API: análisis estático (PHPStan)', 'composer', ['analyse'], api);
step('API: aislamiento entre empresas', 'php', ['vendor/bin/pest', 'tests/Feature/Seguridad/AislamientoReglasDelCodigoTest.php'], api);

psql(`DROP DATABASE IF EXISTS ${CI_DB} WITH (FORCE)`);
psql(`CREATE DATABASE ${CI_DB}`);
const migrations = { DB_DATABASE: CI_DB };
step('API: migraciones desde cero', 'php', ['artisan', 'migrate:fresh', '--force', '--seed'], api, migrations);
step('API: vuelta atrás de 10 migraciones', 'php', ['artisan', 'migrate:rollback', '--step=10', '--force'], api, migrations);
step('API: migraciones de nuevo', 'php', ['artisan', 'migrate', '--force'], api, migrations);
psql(`DROP DATABASE IF EXISTS ${CI_DB} WITH (FORCE)`);

step('API: limpiar configuración', 'php', ['artisan', 'config:clear'], api);
step('API: todas las pruebas (Pest)', 'php', ['-d', 'memory_limit=3G', 'vendor/bin/pest'], api);

step('Web: paquetes sin fallas altas ni críticas', 'npm', ['audit', '--omit=dev', '--audit-level=high'], web);
step('Web: tipos del contrato de la API al día', 'npm', ['run', 'contract:check'], web);
step('Web: revisar tipos', 'npx', ['tsc', '--noEmit', '-p', '.'], web);
step('Web: pruebas (Vitest)', 'npm', ['test'], web);
step('Web: construir', 'npm', ['run', 'build'], web);

if (withBrowser) {
  step('Playwright con la web construida, como en GitHub', 'node', ['run.mjs'], e2e, { CI: '1' });
}

finish(0);
