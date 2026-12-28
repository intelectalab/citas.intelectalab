import { expect, test, type Page } from '@playwright/test';
import { acceptPrivacyIfAsked, API, apiToken, data, login } from './support';

const shot = async (page: Page, name: string) => {
  if (process.env.E2E_CAPTURAS) await page.screenshot({ path: `${process.env.E2E_CAPTURAS}/${test.info().project.name}-${name}.png`, fullPage: true });
};

const fits = async (page: Page) => expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);

test('encender la venta, regalar una gift card, pagarla y abrirla desde el correo', async ({ page: panel, request, browser }) => {
  test.skip(!process.env.E2E_API_DIR, 'Solo con pagos y correos de prueba');

  const headers = { Authorization: `Bearer ${await apiToken(request, 'owner')}`, Accept: 'application/json' };
  const friend = `Lucía ${test.info().project.name}${Date.now() % 1000}`.replace(/\d/g, '');
  const email = `regalo.${Date.now()}@correo.test`;

  const { viewport, userAgent, isMobile, hasTouch, deviceScaleFactor, locale, timezoneId, baseURL } = test.info().project.use;
  let page = panel;
  await login(page, 'owner');
  await page.goto('/loyalty/gift-cards');
  await page.locator('[data-online-gift-open]').click();
  const settings = page.locator('[data-online-gift-form]');
  await expect(settings).toBeVisible();
  await expect(page.locator('[data-online-gift-blocker]')).toHaveCount(0);
  const toggle = settings.getByRole('switch', { name: 'Vender gift cards en línea' });
  if ((await toggle.getAttribute('aria-checked')) === 'false') await toggle.click();
  await shot(page, '1-ajustes');
  await settings.getByRole('button', { name: 'Guardar' }).click();
  await expect(page.getByText('tus clientes ya pueden regalar')).toBeVisible();

  const visitor = await browser.newContext({ viewport, userAgent, isMobile, hasTouch, deviceScaleFactor, locale, timezoneId, baseURL });
  page = await visitor.newPage();
  await page.goto('/login?regalar=1');
  await expect(page.locator('[data-buying-package]').first()).toContainText('regalar tu gift card');
  await login(page, 'customer');
  await expect(page).toHaveURL(/\/portal/);
  await acceptPrivacyIfAsked(page, data.customer.first_name);
  await page.getByRole('navigation', { name: 'Secciones del portal' }).getByRole('button', { name: 'Regalar' }).or(page.locator('[data-action="gift-start"]')).first().click();
  if (!(await page.locator('[data-gift-form]').isVisible())) await page.locator('[data-action="gift-start"]').click();

  const form = page.locator('[data-gift-form]');
  await form.getByRole('radio').first().click();
  await form.getByLabel('¿Para quién es?').fill(friend);
  await form.getByLabel('Su correo').fill(email);
  await form.getByLabel('Mensaje (opcional)').fill('Feliz cumpleaños');
  await fits(page);
  await shot(page, '2-comprar');
  await form.getByRole('button', { name: /^Pagar/ }).click();

  await expect(page).toHaveURL(/\/pay\//);
  await page.locator('[data-simulate-result="approved"]').click();
  await expect(page.getByText('Tu gift card está lista')).toBeVisible();
  await shot(page, '3-pagada');

  await page.goto('/portal');
  await page.getByRole('navigation', { name: 'Secciones del portal' }).first().waitFor();
  await shot(page, '4-portal');

  const messages = await (await request.get(`${API}/messages?search=${encodeURIComponent(email)}`, { headers })).json();
  const link = JSON.stringify(messages).match(/regalo\\?\/([A-Za-z0-9]{48})/)?.[1];
  expect(link).toBeTruthy();
  await page.goto(`/regalo/${link}`);
  await expect(page.locator('[data-gift-code]')).toHaveText(/^GC-/);
  await expect(page.getByText(/Vence el \d/)).toBeVisible();
  await fits(page);
  await shot(page, '5-regalo');

  await visitor.close();
  page = panel;
  await page.reload();
  await expect(page.getByText(friend).first()).toBeVisible();
  await shot(page, '6-panel');
});
