import { expect, test, type APIRequestContext, type Page } from '@playwright/test';
import { randomUUID } from 'node:crypto';
import { API, data, nextLocalDay } from './support';

type Person = { id: string; name: string; email: string };
type Journey = {
  tenant: { id: string; slug: string; name: string; code: string };
  owner: { email: string };
  branch: { id: string; name: string };
  service: { id: string; name: string; price: string } | null;
  customers: Person[];
  professional?: { id: string; display_name: string } | null;
};
type Key = 'salon' | 'classes' | 'clinic';
type Headers = Record<string, string>;

const journeys = (data as unknown as { journeys: Partial<Record<Key, Journey | null>> }).journeys;

function need(key: Key): Journey {
  const j = journeys?.[key];
  test.skip(!j || !j.service || !j.customers.length, `La muestra no trae los datos del recorrido «${key}».`);

  return j!;
}

async function tokenFor(request: APIRequestContext, email: string): Promise<Headers> {
  const res = await request.post(`${API}/login`, { data: { email, password: data.password }, headers: { Accept: 'application/json' } });
  expect(res.ok(), await res.text()).toBeTruthy();

  return { Authorization: `Bearer ${(await res.json()).access_token}`, Accept: 'application/json' };
}

async function loginAs(page: Page, email: string) {
  await page.goto('/login');
  await page.getByPlaceholder('usuario@empresa.com').fill(email);
  await page.locator('input[type=password]').fill(data.password);
  await page.getByRole('button', { name: 'Ingresar al sistema' }).click();
  await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}

async function bookAndFinish(request: APIRequestContext, headers: Headers, j: Journey, customerId: string) {
  let cita: { id: string; code: string; status: string; price: string | number } | null = null;

  for (let day = 1; day < 15 && !cita; day++) {
    const date = nextLocalDay(day);
    const res = await request.get(`${API}/appointments/availability`, { headers, params: { service_id: j.service!.id, branch_id: j.branch.id, date } });
    expect(res.ok(), await res.text()).toBeTruthy();
    const options = (await res.json()).professionals.filter((p: { slots: string[] }) => p.slots.length);
    if (!options.length) continue;

    const pick = options[options.length - 1];
    const made = await request.post(`${API}/appointments`, {
      headers,
      data: { customer_id: customerId, service_id: j.service!.id, professional_id: pick.professional.id, branch_id: j.branch.id, starts_at: `${date}T${pick.slots[pick.slots.length - 1]}` },
    });
    if (made.status() === 409) continue;
    expect(made.status(), await made.text()).toBe(201);
    cita = await made.json();
  }

  expect(cita, 'Debe haber un horario libre en los próximos días').toBeTruthy();

  const move = async (status: string) => {
    let res = await request.post(`${API}/appointments/${cita!.id}/status`, { headers, data: { status } });

    if (res.status() === 422 && (await res.json()).code === 'PAYMENT_REQUIRED') {
      const paid = await request.post(`${API}/appointments/${cita!.id}/charge`, { headers, data: { method: 'card', amount: Number(cita!.price), reference: `OP-${Date.now()}` } });
      expect(paid.status(), await paid.text()).toBeLessThan(300);
      res = await request.post(`${API}/appointments/${cita!.id}/status`, { headers, data: { status } });
    }

    expect(res.status(), await res.text()).toBe(200);
  };

  if (cita!.status === 'pending') await move('confirmed');
  await move('in_progress');
  await move('completed');

  return cita! as { id: string; code: string };
}

test('16. Salón: cita atendida, encuesta enviada, respuesta del cliente y reseña publicada', async ({ page, request }) => {
  const j = need('salon');
  test.skip(j.customers.length < 4, 'Faltan clientes en la muestra del salón.');
  const headers = await tokenFor(request, j.owner.email);
  const clienta = j.customers[3];

  const cita = await bookAndFinish(request, headers, j, clienta.id);

  let token: string | undefined;
  for (let i = 0; i < 10 && !token; i++) {
    const res = await request.get(`${API}/messages`, { headers, params: { customer_id: clienta.id } });
    expect(res.ok(), await res.text()).toBeTruthy();
    const survey = (await res.json()).messages.find((m: { kind: string; body: string | null }) => m.kind === 'survey' && /encuesta\/[A-Za-z0-9]{20,}/.test(m.body ?? ''));
    token = survey?.body?.match(/encuesta\/([A-Za-z0-9]{20,64})/)?.[1];
    if (!token) await new Promise((r) => setTimeout(r, 1000));
  }
  expect(token, 'Al terminar la cita debe salir la encuesta con su enlace').toBeTruthy();

  const comment = `Me encantó el corte (${test.info().project.name})`;
  await page.goto(`/encuesta/${token}`);
  await expect(page.locator('body')).toContainText(j.tenant.name);
  const answered = await request.post(`${API}/public/surveys/${token}`, { headers: { Accept: 'application/json' }, data: { score: 10, comment, publish_consent: true } });
  expect(answered.status(), await answered.text()).toBe(200);
  const again = await request.post(`${API}/public/surveys/${token}`, { headers: { Accept: 'application/json' }, data: { score: 3 } });
  expect(again.status()).toBe(409);

  const list = await request.get(`${API}/surveys`, { headers, params: { period: 'custom', from: nextLocalDay(-1), to: nextLocalDay(14) } });
  expect(list.ok(), await list.text()).toBeTruthy();
  const row = (await list.json()).surveys.find((s: { appointment: { id: string } }) => s.appointment.id === cita.id);
  expect(row?.status).toBe('answered');
  expect(row?.score).toBe(10);

  const published = await request.put(`${API}/surveys/${row.id}/publish`, { headers, data: { published: true } });
  expect(published.status(), await published.text()).toBe(200);

  const pub = await request.get(`${API}/public/booking/${j.tenant.slug}`, { headers: { Accept: 'application/json' } });
  expect(pub.ok()).toBeTruthy();
  expect(JSON.stringify((await pub.json()).reviews ?? [])).toContain(comment);

  await loginAs(page, j.owner.email);
  await page.goto(`/surveys/${row.id}`);
  await expect(page.locator('main')).toContainText(comment);
});

test('17. Clases: programar una clase, inscripción desde la página pública y asistencia solo cuando empieza', async ({ page, request }, info) => {
  const j = need('classes');
  test.skip(!j.professional, 'La muestra no trae quién da la clase.');
  const headers = await tokenFor(request, j.owner.email);
  const hour = info.project.name === 'celular' ? '06:15' : '06:00';

  let created: { class: { id: string; title: string } } | null = null;
  for (let day = 3; day < 12 && !created; day++) {
    const res = await request.post(`${API}/classes`, {
      headers,
      data: { service_id: j.service!.id, professional_id: j.professional!.id, branch_id: j.branch.id, date: nextLocalDay(day), time: hour, capacity: 5, online_booking: true, force: true },
    });
    const body = await res.json();
    test.skip(res.status() === 403 && body.code === 'MODULE_DISABLED', 'La empresa de muestra no tiene el módulo de clases.');
    if (res.status() === 201) created = body;
    else expect([409, 422], JSON.stringify(body)).toContain(res.status());
  }
  expect(created, 'Debe poder programarse una clase en los próximos días').toBeTruthy();
  const clase = created!.class;

  const pub = await request.get(`${API}/public/booking/${j.tenant.slug}/classes`, { headers: { Accept: 'application/json' } });
  expect(pub.ok(), await pub.text()).toBeTruthy();
  expect((await pub.json()).classes.map((c: { id: string }) => c.id)).toContain(clase.id);

  const stamp = String(Date.now()).slice(-7);
  const enroll = await request.post(`${API}/public/booking/${j.tenant.slug}/classes/${clase.id}/enroll`, {
    headers: { Accept: 'application/json' },
    data: {
      first_name: 'Alumna', last_name: `Recorrido ${stamp}`, document_number: `7${stamp}`, phone: `9${stamp}1`,
      email: `alumna${stamp}@correo.test`, accept_privacy: true, request_key: randomUUID(),
    },
  });
  expect(enroll.status(), await enroll.text()).toBeLessThan(300);

  const detail = await (await request.get(`${API}/classes/${clase.id}`, { headers })).json();
  const inscrita = detail.enrollments.find((e: { customer: { name: string } | null }) => e.customer?.name.includes(stamp));
  expect(inscrita, 'La alumna debe aparecer inscrita').toBeTruthy();
  expect(detail.taken).toBe(1);

  const early = await request.post(`${API}/class-enrollments/${inscrita.id}/attendance`, { headers, data: { status: 'attended' } });
  expect(early.status(), 'La asistencia no se marca antes de que empiece la clase').toBe(422);
  expect(JSON.stringify(await early.json())).toMatch(/ya empez/);

  await loginAs(page, j.owner.email);
  await page.goto(`/classes/${clase.id}`);
  await expect(page.locator('main')).toContainText(`Recorrido ${stamp}`);
});

test('18. Asistente: una consulta de salud pasa a una persona y nunca se responde sola', async ({ page, request }) => {
  const j = need('clinic');
  const headers = await tokenFor(request, j.owner.email);

  const salud = await request.post(`${API}/assistant/simulate`, { headers, data: { text: 'Hola, tengo fiebre y dolor de cabeza, ¿qué medicamento tomo?' } });
  expect(salud.status(), await salud.text()).toBe(200);
  const body = await salud.json();
  expect(body.action).toBe('blocked');
  expect(body.done).toEqual([]);

  const normal = await request.post(`${API}/assistant/simulate`, { headers, data: { text: 'Hola, quisiera una cita para mañana' } });
  expect(normal.status(), await normal.text()).toBe(200);
  expect(['none', 'reply', 'handoff', 'booked', 'answer', 'tool']).toContain((await normal.json()).action);

  await loginAs(page, j.owner.email);
  await page.goto('/messages/assistant');
  await expect(page.locator('main')).toBeVisible();
});

test('19. Rubros: el registro los muestra por grupo, cada página de rubro abre y el sitemap no tiene rubros muertos', async ({ page, request }) => {
  const res = await request.get(`${API}/business-types`, { headers: { Accept: 'application/json' } });
  expect(res.ok(), await res.text()).toBeTruthy();
  const rubros = (await res.json()) as { slug: string; name: string; group: string | null }[];

  expect(rubros.map((r) => r.slug)).toContain('dog_training');
  expect(rubros.filter((r) => r.slug !== 'generic').every((r) => r.group), 'Cada rubro activo tiene su grupo').toBeTruthy();
  expect(rubros.at(-1)?.slug, 'El rubro genérico va al final').toBe('generic');

  await page.goto('/register');
  await page.getByRole('button', { name: /Elegir Plan y Registrarse/i }).first().click();
  await page.getByRole('combobox', { name: 'Rubro del negocio' }).click();
  const list = page.getByRole('listbox');

  for (const group of ['Belleza y cuidado personal', 'Salud y bienestar', 'Mascotas', 'Otro rubro']) {
    await expect(list.locator('[data-option-group]', { hasText: group })).toBeVisible();
  }

  await expect(list.getByRole('option')).toHaveCount(rubros.length);
  await list.getByRole('option', { name: 'Adiestramiento canino' }).click();
  await expect(page.getByText(/sesiones de obediencia/i).first()).toBeVisible();

  for (const rubro of rubros.filter((r) => r.slug !== 'generic')) {
    const visit = await page.request.get(`/rubros/${rubro.slug}`);
    expect(visit.status(), `/rubros/${rubro.slug}`).toBe(200);
  }

  expect((await page.request.get('/rubros/no-existe-este-rubro')).status()).toBe(404);

  const sitemap = await (await page.request.get('/sitemap.xml')).text();
  const listed = [...sitemap.matchAll(/\/rubros\/([a-z0-9_-]+)</g)].map((m) => m[1]);
  expect(listed.sort()).toEqual(rubros.filter((r) => r.slug !== 'generic').map((r) => r.slug).sort());
});
