import { expect, test, type Page } from '@playwright/test';
import { login } from './support';

const shot = async (page: Page, name: string) => {
  if (process.env.E2E_CAPTURAS) await page.screenshot({ path: `${process.env.E2E_CAPTURAS}/${test.info().project.name}-${name}.png`, fullPage: true });
};

const fits = async (page: Page) => expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);

test('las reglas de la plataforma se cambian desde la consola y se quedan guardadas', async ({ page }) => {
  await login(page, 'platform');
  await page.goto('/admin/configuration#reglas');
  const months = page.getByLabel('Guardar las conversaciones de venta (meses)');
  await expect(months).toBeVisible();
  const save = page.locator('[data-platform-rules-save]');
  await expect(save).toBeDisabled();
  await fits(page);
  await shot(page, 'r1-reglas-plataforma');

  const next = (await months.inputValue()) === '18' ? '24' : '18';
  await months.fill(next);
  const table = page.getByRole('switch', { name: 'El reporte por correo lleva la tabla' });
  const before = await table.getAttribute('aria-checked');
  await table.click();
  await save.click();
  await expect(page.getByText('Listo: las reglas ya valen.')).toBeVisible();
  await page.reload();
  await expect(months).toHaveValue(next);
  await expect(table).toHaveAttribute('aria-checked', before === 'true' ? 'false' : 'true');

  await months.fill('500');
  await save.click();
  await expect(page.getByText('escribe 120 o menos')).toBeVisible();
  await shot(page, 'r2-reglas-error');
});

test('el negocio elige qué abre «Mensajes» y el menú lo sigue', async ({ page }) => {
  await login(page, 'owner');
  await page.goto('/settings/reglas');
  await page.locator('[data-rule-search]').fill('Mensajes');
  await page.locator('[data-rule-edit="crm.messages_open"]').click();
  const drawer = page.getByRole('dialog');
  await expect(drawer).toBeVisible();
  await drawer.getByRole('combobox').or(drawer.locator('button[aria-haspopup]')).first().click();
  await page.getByRole('option', { name: 'Las conversaciones', exact: true }).click();
  await shot(page, 'r3-regla-mensajes');
  await drawer.getByRole('button', { name: 'Guardar' }).click();
  await expect(page.getByText(/Se guardó/)).toBeVisible();
  await page.reload();
  await expect(page.locator('a[href="/messages/whatsapp"]').first()).toBeAttached();
  await fits(page);
});

test('el ícono de la app del panel existe y se puede cambiar en Fotos', async ({ page, request }) => {
  const icon = await request.get('/panel-icono/192');
  expect(icon.ok()).toBeTruthy();
  expect(icon.headers()['content-type']).toContain('image/png');
  expect((await request.get('/panel-icono/77')).status()).toBe(404);
  expect(await (await request.get('/panel.webmanifest')).text()).toContain('/panel-icono/512');
  await login(page, 'platform');
  await page.goto('/admin/site/images');
  await expect(page.getByText('Ícono de la app del panel')).toBeVisible();
  await shot(page, 'r4-fotos');
});
