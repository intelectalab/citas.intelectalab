import { expect, test } from '@playwright/test';
import { API, apiToken, data, login } from './support';

test('hacer un respaldo, perder un cliente y volver atrás restaurando', async ({ page, request }) => {
  const token = await apiToken(request, 'owner');
  const headers = { Authorization: `Bearer ${token}`, Accept: 'application/json' };

  await login(page, 'owner');
  await page.goto('/settings/respaldos');
  await expect(page.getByRole('heading', { name: 'Respaldos' })).toBeVisible();

  await page.getByRole('button', { name: 'Hacer respaldo' }).click();
  const first = page.locator('[data-backup-row]').first();
  await expect(first.locator('[data-backup-status]')).toHaveText('Listo', { timeout: 60_000 });
  await expect(first).toContainText('Manual');

  const stamp = Date.now();
  const created = await request.post(`${API}/customers`, { headers, data: { first_name: 'Respaldo', last_name: `Prueba${stamp}` } });
  expect(created.ok()).toBeTruthy();
  const customerId = (await created.json()).customer.id;
  expect((await request.get(`${API}/customers/${customerId}`, { headers })).ok()).toBeTruthy();

  await first.getByRole('button', { name: 'Restaurar' }).click();
  const panel = page.locator('[data-restore-panel]');
  await expect(panel).toContainText('Tu empresa volverá a como estaba el');
  const confirm = panel.getByRole('button', { name: 'Restaurar', exact: true });
  await expect(confirm).toBeDisabled();
  await panel.getByLabel('Nombre de la empresa').fill('Otra empresa');
  await panel.getByLabel('Tu contraseña').fill(data.password);
  await expect(confirm).toBeDisabled();
  await panel.getByLabel('Nombre de la empresa').fill(data.tenant.name);
  await expect(confirm).toBeEnabled();
  await confirm.click();

  await expect(page.locator('[data-restore-done]')).toContainText('Listo: tu empresa volvió al', { timeout: 60_000 });
  await expect(page.locator('[data-backup-row]', { hasText: 'Antes de restaurar' }).first()).toBeVisible();

  expect((await request.get(`${API}/customers/${customerId}`, { headers })).status()).toBe(404);
});

test('una contraseña equivocada no restaura y el respaldo se puede borrar', async ({ page }) => {
  await login(page, 'owner');
  await page.goto('/settings/respaldos');

  await page.getByRole('button', { name: 'Hacer respaldo' }).click();
  const first = page.locator('[data-backup-row]').first();
  await expect(first.locator('[data-backup-status]')).toHaveText('Listo', { timeout: 60_000 });

  await first.getByRole('button', { name: 'Restaurar' }).click();
  const panel = page.locator('[data-restore-panel]');
  await panel.getByLabel('Nombre de la empresa').fill(data.tenant.name);
  await panel.getByLabel('Tu contraseña').fill('clave-equivocada');
  await panel.getByRole('button', { name: 'Restaurar', exact: true }).click();
  await expect(panel.getByRole('alert')).toContainText('Contraseña incorrecta');
  await panel.getByRole('button', { name: 'Cancelar' }).click();

  const id = await first.getAttribute('data-backup-row');
  await first.getByRole('button', { name: 'Borrar' }).click();
  await page.locator('[data-delete-panel]').getByRole('button', { name: 'Borrar respaldo' }).click();
  await expect(page.locator('[data-delete-panel]')).toBeHidden();
  await expect(page.locator(`[data-backup-row="${id}"]`)).toHaveCount(0);
});

test('una restauración que falla se avisa como error y no como éxito', async ({ page }) => {
  await login(page, 'owner');

  const base = {
    id: '11111111-1111-4111-8111-111111111111', kind: 'manual', kind_label: 'Manual', by: 'Prueba', size: '1,0 MB', created_at: new Date().toISOString(),
    can_restore: false, can_delete: false, reason: null, download_url: null, result: null,
  };
  let calls = 0;

  await page.route(/\/api\/backups$/, async (route) => {
    if (route.request().method() !== 'GET') return route.continue();
    calls++;
    const row = calls === 1
      ? { ...base, status: 'restoring', status_label: 'Restaurando', error: null }
      : { ...base, status: 'ready', status_label: 'Listo', error: 'No se pudo restaurar el respaldo. Tu empresa quedó como estaba. Inténtalo de nuevo o escríbenos.' };
    await route.fulfill({ json: [row] });
  });

  await page.goto('/settings/respaldos');
  await expect(page.locator('[data-restoring-banner]')).toContainText('Estamos restaurando un respaldo');
  await expect(page.locator('[data-restore-failed]')).toContainText('Tu empresa quedó como estaba', { timeout: 20_000 });
  await expect(page.locator('[data-restore-done]')).toHaveCount(0);
  await expect(page.locator('[data-restoring-banner]')).toHaveCount(0);
});

test('Descargar baja el archivo del respaldo', async ({ page }) => {
  await login(page, 'owner');
  await page.goto('/settings/respaldos');

  await page.getByRole('button', { name: 'Hacer respaldo' }).click();
  const first = page.locator('[data-backup-row]').first();
  await expect(first.locator('[data-backup-status]')).toHaveText('Listo', { timeout: 60_000 });

  const [download] = await Promise.all([page.waitForEvent('download'), first.getByRole('button', { name: 'Descargar' }).click()]);
  expect(download.suggestedFilename()).toMatch(/^Respaldo de .+\.(xlsx|zip)$/);
});
