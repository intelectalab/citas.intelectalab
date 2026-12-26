import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { describe, expect, it } from 'vitest';

const src = join(__dirname, '..');
const COLOR = /['"[ (`]#(?:[0-9a-f]{6}|[0-9a-f]{3})\b|rgba?\((?!0[ ,]+0[ ,]+0)/i;

const SOURCES = [
  'lib/brand.ts',
  'app/components/ui/table/ExportMenu.tsx',
  'app/components/ui/table/exportTable.ts',
  'features/personalization/components/ColorField.tsx',
  'features/personalization/components/ColorPair.tsx',
  'features/personalization/components/ColorPicker.tsx',
  'features/platform/components/look/PlatformPersonalization.tsx',
  'features/platform/loginPatterns.ts',
  'features/records/components/CustomerSignaturePad.tsx',
  'features/records/components/Odontogram.tsx',
  'features/settings/components/BookingPageSettings.tsx',
  'features/services/services.ts',
  'features/tenants/components/TenantDetail.tsx',
  'hooks/usePlatform.tsx',
  'proxy.ts',
];

const PENDING = [
  'features/appointments/components/AgendaDay.tsx',
  'features/appointments/components/AgendaRange.tsx',
  'features/appointments/components/AppointmentDetail.tsx',
  'features/appointments/components/DayBoard.tsx',
  'features/campaigns/components/Unsubscribe.tsx',
  'features/customers/components/CustomerStage.tsx',
  'features/plans/components/PlanDetail.tsx',
  'features/reports/components/ReportParts.tsx',
  'features/sales/components/SaleReceipt.tsx',
  'features/services/components/ServicesTable.tsx',
];

const files = (dir: string): string[] =>
  readdirSync(dir).flatMap((name) => {
    const path = join(dir, name);
    if (statSync(path).isDirectory()) return name === '__tests__' ? [] : files(path);
    return /\.(tsx?|module\.css)$/.test(name) ? [path] : [];
  });

describe('colores escritos a mano', () => {
  it('ningún componente nuevo lleva un color suelto: salen de globals.css y de lib/brand', () => {
    const allowed = new Set([...SOURCES, ...PENDING]);
    const found = files(src)
      .map((path) => [relative(src, path).replaceAll('\\', '/'), readFileSync(path, 'utf8')] as const)
      .filter(([name, text]) => !allowed.has(name) && COLOR.test(text))
      .map(([name]) => name);
    expect(found).toEqual([]);
  });

  it('la hoja de estilos no conserva los colores de la paleta anterior', () => {
    const css = readFileSync(join(src, 'app/globals.css'), 'utf8');
    for (const old of ['#002D5A', '#01C6BC', '#001F3E', '#016F6A', '#00417F', '#0B6B70']) expect(css.toUpperCase()).not.toContain(old);
  });
});
