import { expect, type Page, test } from '@playwright/test';
import { data, login } from './support';

async function demoRow(page: Page) {
  await page.locator('[data-company-row]').first().waitFor();
  const row = page.locator('[data-company-row]', { hasText: data.tenant.name });
  const next = page.getByRole('button', { name: 'Página siguiente' });
  for (let i = 0; i < 5 && (await row.count()) === 0 && (await next.isEnabled()); i++) await next.click();
  return row;
}

test('el superadmin ve la empresa demo, hace un respaldo de la plataforma y lo descarga', async ({ page }) => {
  await login(page, 'platform');
  await page.goto('/admin/respaldos');
  await expect(page.getByRole('heading', { name: 'Respaldos', exact: true })).toBeVisible();

  await expect(await demoRow(page)).toBeVisible();

  await page.getByRole('tab', { name: 'Plataforma' }).click();
  await page.getByRole('button', { name: 'Hacer respaldo' }).click();
  const first = page.locator('[data-backup-row]').first();
  await expect(first.locator('[data-backup-status]')).toHaveText('Listo', { timeout: 60_000 });
  await expect(first).toContainText('Manual');

  const [download] = await Promise.all([page.waitForEvent('download'), first.getByRole('button', { name: 'Descargar' }).click()]);
  expect(download.suggestedFilename()).toMatch(/\.(xlsx|zip)$/);
});

test('al abrir una empresa se ve su lista de respaldos y se pide su nombre para restaurar', async ({ page }) => {
  await login(page, 'platform');
  await page.goto('/admin/respaldos');

  await (await demoRow(page)).getByRole('link', { name: data.tenant.name }).click();
  await expect(page).toHaveURL(new RegExp(`/admin/respaldos/${data.tenant.id}$`));
  await expect(page.getByRole('heading', { name: data.tenant.name })).toBeVisible();

  await page.getByRole('button', { name: 'Hacer respaldo' }).click();
  const first = page.locator('[data-backup-row]').first();
  await expect(first.locator('[data-backup-status]')).toHaveText('Listo', { timeout: 60_000 });

  await first.getByRole('button', { name: 'Restaurar' }).click();
  const panel = page.locator('[data-restore-panel]');
  const confirm = panel.getByRole('button', { name: 'Restaurar', exact: true });
  await expect(confirm).toBeDisabled();
  await panel.getByLabel('Nombre de la empresa').fill(data.tenant.name);
  await panel.getByLabel('Tu contraseña').fill('clave-equivocada');
  await expect(confirm).toBeEnabled();
  await confirm.click();
  await expect(panel.getByRole('alert')).toContainText('Contraseña incorrecta');
  await panel.getByRole('button', { name: 'Cancelar' }).click();

  const id = await first.getAttribute('data-backup-row');
  await first.getByRole('button', { name: 'Borrar' }).click();
  await page.locator('[data-delete-panel]').getByRole('button', { name: 'Borrar respaldo' }).click();
  await expect(page.locator(`[data-backup-row="${id}"]`)).toHaveCount(0);
});

test('sin copia fuera del servidor sale el aviso ámbar', async ({ page }) => {
  await login(page, 'platform');

  await page.route(/\/api\/admin\/backups\?scope=tenant$/, async (route) => {
    const response = await route.fetch();
    const body = await response.json();
    await route.fulfill({ response, json: { ...body, offsite: { enabled: false, last_push_at: null, key_notice: null } } });
  });

  await page.goto('/admin/respaldos');
  await expect(page.locator('[data-offsite-off]')).toContainText('Tus respaldos solo están en este servidor. Si el servidor se daña, se pierden. Activa la copia fuera del servidor en Integraciones.');
});

test('con la copia fuera del servidor encendida se ve la última copia y el aviso de la clave', async ({ page }) => {
  await login(page, 'platform');

  await page.route(/\/api\/admin\/backups\?scope=tenant$/, async (route) => {
    const response = await route.fetch();
    const body = await response.json();
    await route.fulfill({ response, json: { ...body, offsite: { enabled: true, last_push_at: new Date().toISOString(), key_notice: 'Guarda la clave de la aplicación fuera del servidor.' } } });
  });

  await page.goto('/admin/respaldos');
  await expect(page.locator('[data-offsite-on]')).toContainText('Última copia');
  await expect(page.locator('[data-offsite-on]')).toContainText('Guarda la clave de la aplicación fuera del servidor.');
  await expect(page.locator('[data-offsite-off]')).toHaveCount(0);
});
