import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { changeOf, firstQuery, formatMetric, fromParams, highest, parseEmails, presetQuery, toBody, toParams, type BuilderOptions, type BuilderQuery } from '@/features/reports/builder';

const apiGet = vi.fn();
const apiPost = vi.fn();
const apiPut = vi.fn();
const apiDelete = vi.fn();
let allowed = (permission: string) => Boolean(permission);
let entering = false;

vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ loading: entering, user: { tenant: { vocabulary: {} } }, can: (permission: string) => allowed(permission), hasModule: () => true }) }));
vi.mock('@/lib/axios', () => ({ api: { get: (...args: unknown[]) => apiGet(...args), post: (...args: unknown[]) => apiPost(...args), put: (...args: unknown[]) => apiPut(...args), delete: (...args: unknown[]) => apiDelete(...args) } }));
vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn(), replace: vi.fn() }), usePathname: () => '/reports' }));

const { default: ReportsPage } = await import('@/features/reports/components/ReportsPage');

const PRO = '11111111-1111-4111-8111-111111111111';

const options = {
  unlocked: true,
  groups: [
    { value: 'day', label: 'Por día', title: 'Día', time: true },
    { value: 'service', label: 'Por servicio', title: 'Servicio', time: false },
    { value: 'hour', label: 'Por hora', title: 'Hora', time: true },
  ],
  metrics: [
    { key: 'sales', label: 'Ventas', type: 'money', better: 'up', hint: '' },
    { key: 'completed', label: 'Atendidas', type: 'count', better: 'up', hint: '' },
    { key: 'ticket', label: 'Ticket promedio', type: 'money', better: 'up', hint: '' },
    { key: 'no_show', label: 'Faltas', type: 'count', better: 'down', hint: '' },
    { key: 'no_show_rate', label: 'Por ciento de faltas', type: 'percent', better: 'down', hint: '' },
  ],
  periods: [{ value: '7', label: 'Últimos 7 días' }, { value: '30', label: 'Últimos 30 días' }, { value: 'custom', label: 'Elegir fechas' }],
  presets: [
    { key: 'sales_day', label: 'Ventas por día', group: 'day', metrics: ['sales', 'completed', 'ticket', 'no_show'], period: '30', locked: false },
    { key: 'services', label: 'Servicios que más venden', group: 'service', metrics: ['sales', 'completed'], period: '30', locked: false },
  ],
  professionals: [{ value: PRO, label: 'Ana' }, { value: '22222222-2222-4222-8222-222222222222', label: 'Beto' }],
  services: [{ value: 's1', label: 'Corte' }], categories: [], channels: [{ value: 'instagram', label: 'Instagram' }], payments: [{ value: 'cash', label: 'Efectivo' }], statuses: [],
  can_export: true, can_schedule: true,
} as unknown as BuilderOptions;

const payload = (tab: string, builder: BuilderOptions, extra = {}) => ({
  tab, tabs: [{ key: 'build', label: 'Arma tu reporte', locked: false }, { key: 'sales', label: 'Ventas', locked: false }], periods: [], branches: [], branch_id: null, branch_locked: false,
  range: { period: '30', from: '2026-11-27', to: '2026-12-26', prev_from: '2026-10-28', prev_to: '2026-11-26', days: 30 }, advanced: true, money: true, own_only: false, currency: 'PEN', locked: false,
  data: tab === 'build' ? { builder } : { summary: { income: 0, sales: 0, ticket: null, discount: 0, tips: 0, refunds: 0 }, previous: null, detail: {} }, ...extra,
});

const answer = (body: ReturnType<typeof toBody>) => ({
  rows: [
    { key: '2026-12-02', label: '2 de diciembre', values: { sales: '300.00', completed: '3', ticket: '100.00', no_show: '1' } },
    { key: '2026-12-03', label: '3 de diciembre', values: { sales: '50.00', completed: '1', ticket: null, no_show: '3' } },
  ],
  totals: { sales: '350.00', completed: '4', ticket: '87.50', no_show: '4' },
  previous: body.compare ? { sales: '700.00', completed: '2', ticket: '87.50', no_show: '2' } : null,
  count: 120, page: body.page, per_page: 50,
  chart: [{ key: '2026-12-02', label: '2 de diciembre', value: '300.00' }, { key: '2026-12-03', label: '3 de diciembre', value: '50.00' }],
  range: { from: '2026-11-27', to: '2026-12-26', prev_from: '2026-10-28', prev_to: '2026-11-26' }, missing: {}, query: body,
});

const queries = () => apiPost.mock.calls.filter(([url]) => url === '/reports/query').map(([, body]) => body as BuilderQuery);
const lastQuery = () => queries()[queries().length - 1];
let current = options;

beforeEach(() => {
  [apiGet, apiPost, apiPut, apiDelete].forEach((mock) => mock.mockReset());
  allowed = () => true;
  current = options;
  entering = false;
  window.history.replaceState(null, '', '/reports');
  apiGet.mockImplementation((url: string, config?: { params?: { tab: string } }) => Promise.resolve({ data: url === '/reports' ? payload(config?.params?.tab ?? '', current) : { items: [] } }));
  apiPost.mockImplementation((url: string, body: never) => Promise.resolve({ data: url === '/reports/query' ? answer(body) : url === '/reports/query/rows'
    ? { kind: 'payment', items: [{ type: 'payment', id: 'p1', at: '2026-12-02T15:00:00.000000Z', code: 'V-1', customer: 'Lucía', concept: 'Corte', professional: 'Ana', branch: 'Centro', channel: null, method: 'Efectivo', status: null, status_label: null, amount: '300.00', href: '/sales?venta=v1' }], next_cursor: null, summary: { count: 1, amount: '300.00' } }
    : { queued: false, export: { status: 'ready', url: null }, message: 'Listo', items: [] } }));
});

const abrir = async () => {
  render(<ReportsPage />);
  await screen.findByText('Total');
};

describe('dirección del reporte', () => {
  const base = presetQuery(options.presets[0], options);

  it('ida y vuelta con filtros, orden y página', () => {
    const query: BuilderQuery = { ...base, period: 'custom', from: '2026-12-01', to: '2026-12-10', filters: { professional_id: PRO, payment: 'cash' }, sort: 'sales', desc: true, page: 3 };
    expect(fromParams(toParams(query), options)).toEqual(query);
    expect(toParams(query)).toContain(`profesional=${PRO}`);
  });

  it('una dirección cambiada a mano no pide columnas ni agrupaciones fuera de la lista', () => {
    expect(fromParams('por=password&columnas=sales', options)).toBeNull();
    expect(fromParams('por=day&columnas=clave', options)).toBeNull();
    expect(fromParams('por=day&columnas=sales,clave&cifra=clave&periodo=9999&orden=-clave&pagina=-2&desde=hoy', options)).toMatchObject({ metrics: ['sales'], metric: 'sales', period: '30', sort: null, page: 1, from: null });
  });

  it('empieza por el primer reporte que el plan permite', () => {
    const first = { ...options, unlocked: false, presets: [{ ...options.presets[0], locked: true }, options.presets[1]] };
    expect(firstQuery(first)).toMatchObject({ group: 'service', compare: false });
    expect(firstQuery({ ...options, presets: [] })).toBeNull();
  });
});

describe('cifras y diferencias', () => {
  const [sales, , ticket, noShow, rate] = options.metrics;

  it('más faltas es peor y más ventas es mejor, siempre con texto', () => {
    expect(changeOf(sales, '110', '100')).toEqual({ text: '10 % más que el periodo anterior', tone: 'good' });
    expect(changeOf(noShow, '12', '10')).toEqual({ text: '20 % más que el periodo anterior', tone: 'bad' });
    expect(changeOf(noShow, '8', '10')?.tone).toBe('good');
    expect(changeOf(rate, '9', '8')).toEqual({ text: '1 punto más que el periodo anterior', tone: 'bad' });
    expect(changeOf(sales, '5', '0')?.text).toBe('En el periodo anterior no hubo');
    expect(changeOf(sales, '5', '5')?.tone).toBe('same');
    expect(changeOf(ticket, null, '5')?.text).toBe('Sin datos para comparar');
  });

  it('sin ventas dice «Sin datos» y no cero', () => {
    expect(formatMetric(ticket, null)).toBe('Sin datos');
    expect(formatMetric(rate, '12')).toBe('12 %');
  });

  it('el máximo no cuenta los días en negativo y los correos salen limpios', () => {
    expect(highest([{ key: 'a', label: 'a', value: '-5' }, { key: 'b', label: 'b', value: '2' }])?.key).toBe('b');
    expect(highest([{ key: 'a', label: 'a', value: '-5' }])).toBeNull();
    expect(parseEmails(' A@x.pe, b@x.pe;a@x.pe\n')).toEqual(['a@x.pe', 'b@x.pe']);
  });
});

describe('pantalla «Arma tu reporte»', () => {
  it('es la primera pestaña y muestra cifras, máximo, filas y total', async () => {
    await abrir();
    expect(document.querySelector('[data-tab="build"]')?.getAttribute('aria-selected')).toBe('true');
    expect(document.querySelectorAll('[data-figure]')).toHaveLength(4);
    expect(document.querySelector('[data-figure="no_show"] [data-figure-change]')?.getAttribute('data-figure-change')).toBe('bad');
    expect(document.querySelector('[data-chart-top]')?.textContent).toContain('2 de diciembre');
    expect(document.querySelector('[data-builder-total]')?.textContent).toContain('350.00');
    expect(document.querySelector('[data-builder-row="2026-12-03"]')?.textContent).toContain('Sin datos');
    expect(window.location.search).toContain('por=day');
  });

  it('el gráfico dice qué es cada barra, cuánto mide y el monto de la que se toca', async () => {
    await abrir();
    expect(document.querySelector('[data-chart-help]')?.textContent).toContain('Cada barra es un día');
    expect([...document.querySelectorAll('[data-chart-tick]')].map((item) => item.textContent)).toEqual(['S/ 300', 'S/ 150', 'S/ 0']);
    fireEvent.click(document.querySelector('[data-chart-bar="2026-12-03"]') as HTMLElement);
    expect(document.querySelector('[data-chart-top]')?.textContent).toBe('3 de diciembre: S/ 50.00');
  });

  it('cada control cambia lo que se pide y la dirección', async () => {
    const user = userEvent.setup();
    await abrir();

    await user.click(document.querySelector('[data-figure="no_show"]') as HTMLElement);
    await waitFor(() => expect(lastQuery().metric).toBe('no_show'));

    await user.click(document.querySelector('[data-sort="completed"]') as HTMLElement);
    await waitFor(() => expect(lastQuery()).toMatchObject({ sort: 'completed', desc: true }));
    await user.click(document.querySelector('[data-sort="completed"]') as HTMLElement);
    await waitFor(() => expect(lastQuery().desc).toBe(false));

    await user.click(screen.getByRole('button', { name: 'Página siguiente' }));
    await waitFor(() => expect(lastQuery().page).toBe(2));

    await user.click(document.querySelector('[data-columns-open]') as HTMLElement);
    await user.click(document.querySelector('[data-column="completed"]') as HTMLElement);
    await waitFor(() => expect(lastQuery()).toMatchObject({ metrics: ['sales', 'ticket', 'no_show'], sort: null, page: 1 }));

    await user.click(screen.getByRole('switch', { name: 'Comparar con el periodo anterior' }));
    await waitFor(() => expect(lastQuery().compare).toBe(false));
    await waitFor(() => expect(document.querySelector('[data-figure-change]')).toBeNull());

    await user.click(document.querySelector('[data-preset="services"]') as HTMLElement);
    await waitFor(() => expect(lastQuery().group).toBe('service'));
    expect(window.location.search).toContain('por=service');
  });

  it('abre desde una dirección compartida con sus filtros y deja quitarlos', async () => {
    window.history.replaceState(null, '', `/reports?por=service&columnas=sales&cifra=sales&periodo=7&profesional=${PRO}`);
    await abrir();
    expect(queries()[0]).toMatchObject({ group: 'service', period: '7', filters: { professional_id: PRO } });
    fireEvent.click(document.querySelector('[data-clear-filters]') as HTMLElement);
    await waitFor(() => expect(lastQuery().filters).toEqual({}));
  });

  it('tocar una fila abre lo que la forma con su enlace', async () => {
    await abrir();
    fireEvent.click(screen.getByRole('button', { name: '2 de diciembre' }));
    const panel = await screen.findByRole('dialog');
    await within(panel).findByText(/1 cobro o devolución/);
    expect(panel.querySelector('[data-detail-link]')?.getAttribute('href')).toBe('/sales?venta=v1');
    expect(apiPost).toHaveBeenCalledWith('/reports/query/rows', expect.objectContaining({ key: '2026-12-02', cursor: null }));
  });

  it('descargar manda el mismo reporte que se ve', async () => {
    await abrir();
    fireEvent.click(document.querySelector('[data-download-open]') as HTMLElement);
    fireEvent.click(document.querySelector('[data-download="csv-detail"]') as HTMLElement);
    await waitFor(() => expect(apiPost).toHaveBeenCalledWith('/reports/export', { query: lastQuery(), kind: 'detail', format: 'csv' }));
  });

  it('guardar manda el reporte sin la página y lo deja en la lista', async () => {
    await abrir();
    apiPost.mockResolvedValueOnce({ data: { id: 'g1', name: 'Mis ventas', shared: true, mine: true, by: null, definition: lastQuery() } });
    fireEvent.click(document.querySelector('[data-save-open]') as HTMLElement);
    fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Mis ventas' } });
    fireEvent.click(screen.getByRole('switch', { name: 'Compartir con mi equipo' }));
    fireEvent.submit(document.querySelector('[data-save-report]') as HTMLFormElement);
    await waitFor(() => expect(document.querySelector('[data-saved="g1"]')).not.toBeNull());
    const body = apiPost.mock.calls.find(([url]) => url === '/reports/saved')?.[1];
    expect(body).toMatchObject({ name: 'Mis ventas', shared: true });
    expect(body.definition).not.toHaveProperty('page');
  });

  it('un correo de fuera pide confirmación antes de programar', async () => {
    const guardado = { id: 'g1', name: 'Mis ventas', shared: false, mine: true, by: null, definition: { group: 'day', metrics: ['sales'], period: '7' } };
    apiGet.mockImplementation((url: string) => Promise.resolve({ data: url === '/reports' ? payload('build', options) : { items: url === '/reports/saved' ? [guardado] : [] } }));
    await abrir();
    fireEvent.click(await screen.findByRole('button', { name: 'Mis ventas' }));
    fireEvent.click(document.querySelector('[data-schedule-open]') as HTMLElement);
    fireEvent.change(await screen.findByLabelText(/^Correos/), { target: { value: 'fuera@otro.pe' } });
    apiPost.mockRejectedValueOnce({ response: { data: { errors: { confirm_external: ['Estos correos no son de tu equipo: fuera@otro.pe.'] } } } });
    fireEvent.submit(document.querySelector('[data-schedule-form]') as HTMLFormElement);
    await screen.findByText(/no son de tu equipo/);
    apiPost.mockResolvedValueOnce({ data: { ...guardado, active: true, next_run_at: '2026-12-28T13:00:00Z' } });
    fireEvent.click(screen.getByRole('button', { name: 'Sí, enviar' }));
    await waitFor(() => expect(apiPost).toHaveBeenLastCalledWith('/reports/schedules', expect.objectContaining({ saved_report_id: 'g1', recipients: ['fuera@otro.pe'], confirm_external: true })));
  });

  it('sin Analítica avanzada quedan los listos, sin filtros ni guardar', async () => {
    current = { ...options, unlocked: false, can_schedule: false, presets: [options.presets[0], { ...options.presets[1], locked: true }] };
    await abrir();
    expect(document.querySelector('[data-save-open]')).toBeNull();
    expect(document.querySelector('[data-more-filters]')).toBeNull();
    const before = queries().length;
    fireEvent.click(document.querySelector('[data-preset="services"]') as HTMLElement);
    expect(await screen.findByText('Este reporte viene con el módulo Analítica avanzada.')).not.toBeNull();
    expect(queries()).toHaveLength(before);
  });

  it('espera a conocer la cuenta antes de elegir la pestaña', async () => {
    entering = true;
    allowed = () => false;
    const { rerender } = render(<ReportsPage />);
    expect(apiGet).not.toHaveBeenCalled();
    entering = false;
    allowed = () => true;
    rerender(<ReportsPage />);
    await screen.findByText('Total');
    expect(document.querySelector('[data-tab="build"]')?.getAttribute('aria-selected')).toBe('true');
  });

  it('quien solo ve lo suyo empieza en Mis números y las pestañas de siempre siguen ahí', async () => {
    allowed = (permission) => permission !== 'reports.view';
    render(<ReportsPage />);
    await waitFor(() => expect(apiGet).toHaveBeenCalledWith('/reports', expect.objectContaining({ params: expect.objectContaining({ tab: 'mine' }) })));
    cleanupAndOpenSales();
    await waitFor(() => expect(apiGet).toHaveBeenCalledWith('/reports', expect.objectContaining({ params: expect.objectContaining({ tab: 'sales' }) })));
  });
});

const cleanupAndOpenSales = () => {
  allowed = () => true;
  window.history.replaceState(null, '', '/reports?pestana=sales');
  render(<ReportsPage />);
};
