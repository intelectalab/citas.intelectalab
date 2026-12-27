import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, waitFor } from '@testing-library/react';

const apiGet = vi.fn();
const estado = { user: null as unknown, permisos: true };

vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ user: estado.user, can: () => estado.permisos, hasModule: () => true }) }));
vi.mock('@/lib/axios', () => ({ api: { get: (...a: unknown[]) => apiGet(...a), post: vi.fn(), delete: vi.fn() } }));

const { AGENDA_COPY_KEY, agendaRows, localDay, readAgendaCopy, savePref } = await import('@/features/device/agendaCopy');
const { useAgendaCopy } = await import('@/features/device/useAgendaCopy');

const publico = (name: string) => readFileSync(join(__dirname, '../../public', name), 'utf8');
const hoy = localDay();
const cita = (extra = {}) => ({
  id: 'c1', starts_at: `${hoy}T10:00:00`, status: 'confirmed', status_name: 'Confirmada', price: 80, notes: 'Alergia', customer: { id: 'x', name: 'Rosa Huamán', phone: '987654321' }, dependent: null,
  service: { id: 's', name: 'Corte' }, professional: { id: 'p', display_name: 'Carla' }, branch: { id: 'b', name: 'Centro' }, ...extra,
});
const persona = { id: 'u1', tenant: { name: 'Salón Violeta' }, impersonator: null, idle_minutes: 15 };
const instalada = (si: boolean) => vi.stubGlobal('matchMedia', () => ({ matches: si }));

beforeEach(() => { localStorage.clear(); localStorage.setItem('auth_token', 't'); apiGet.mockReset(); estado.user = persona; estado.permisos = true; instalada(true); });

describe('trabajador de la app', () => {
  const cargar = (red: () => Promise<unknown>) => {
    const oyentes: Record<string, (event: never) => void> = {};
    const guardados: string[][] = [];
    const abrir = vi.fn();
    const mostrar = vi.fn();
    const caches = { open: async () => ({ addAll: async (files: string[]) => { guardados.push(files); } }), match: async (url: string) => `copia ${url}`, keys: async () => [], delete: vi.fn() };
    const self = { addEventListener: (name: string, fn: never) => { oyentes[name] = fn; }, skipWaiting: vi.fn(), location: { origin: 'https://citas.test' }, registration: { showNotification: mostrar }, clients: { claim: vi.fn(), matchAll: async () => [], openWindow: abrir } };
    new Function('self', 'caches', 'fetch', publico('sw.js'))(self, caches, red);
    const pedir = (url: string, mode = 'cors') => { let respuesta: unknown = null; oyentes.fetch({ request: { url, method: 'GET', mode }, respondWith: (r: unknown) => { respuesta = r; } } as never); return respuesta; };
    const esperar = async (name: string, event: object) => { let tarea: unknown; oyentes[name]({ ...event, waitUntil: (t: unknown) => { tarea = t; } } as never); await tarea; };
    return { guardados, abrir, mostrar, pedir, esperar };
  };

  it('guarda solo la página sin conexión y nunca toca las respuestas de la API', async () => {
    const sw = cargar(() => Promise.reject(new Error('sin red')));
    await sw.esperar('install', {});
    expect(sw.guardados).toEqual([['/sin-conexion.html', '/sin-conexion.js']]);
    expect(sw.pedir('https://citas.test/api/appointments')).toBeNull();
    expect(sw.pedir('https://api.otro.test/appointments')).toBeNull();
    expect(sw.pedir('https://citas.test/reservar/violeta', 'navigate')).toBeNull();
    expect(await sw.pedir('https://citas.test/agenda', 'navigate')).toBe('copia /sin-conexion.html');
    expect(publico('sw.js')).not.toMatch(/cache\.put|cache\.add\(/);
  });

  it('el toque abre solo rutas internas', async () => {
    const sw = cargar(() => Promise.resolve('ok'));
    for (const [link, abre] of [['/agenda?cita=1', '/agenda?cita=1'], ['https://malo.test', '/notifications'], ['//malo.test', '/notifications'], ['/\\malo.test', '/notifications'], [undefined, '/notifications']]) {
      await sw.esperar('push', { data: { json: () => ({ title: 'Nueva cita', body: 'Rosa', link }) } });
      const { data } = sw.mostrar.mock.lastCall![1];
      await sw.esperar('notificationclick', { notification: { close: vi.fn(), data } });
      expect(sw.abrir).toHaveBeenLastCalledWith(abre);
    }
  });
});

describe('agenda de hoy sin internet', () => {
  const Usa = () => { useAgendaCopy(); return null; };
  const responder = (offline = { allowed: true, default: true, sensitive: false }) => apiGet.mockImplementation((url: string) => Promise.resolve({ data: url === '/push' ? { offline } : [cita(), cita({ status: 'cancelled' }), cita({ status: 'no_show' })] }));

  it('guarda solo hora, nombre, servicio, profesional y estado', () => {
    const filas = agendaRows([cita(), cita({ status: 'cancelled' }), cita({ status: 'no_show' })], hoy);
    expect(filas).toEqual([{ time: '10:00', client: 'Rosa Huamán', service: 'Corte', pro: 'Carla', branch: null, status: 'Confirmada' }]);
    expect(agendaRows([cita(), cita({ branch: { id: 'b2', name: 'Norte' } })], hoy).map((r) => r.branch)).toEqual(['Centro', 'Norte']);
  });

  it('con la app instalada copia lo de hoy, sin teléfonos, notas ni precios', async () => {
    responder();
    render(<Usa />);
    await waitFor(() => expect(readAgendaCopy()?.items).toHaveLength(1));
    expect(readAgendaCopy()).toMatchObject({ owner: 'u1', day: hoy, idle_minutes: 15 });
    expect(JSON.stringify(readAgendaCopy()!.items)).not.toMatch(/987654321|Alergia|80/);
  });

  it('no guarda sin instalar, en soporte, sin permiso, apagada ni en salud de fábrica', async () => {
    responder({ allowed: true, default: false, sensitive: true });
    render(<Usa />);
    await waitFor(() => expect(apiGet).toHaveBeenCalledTimes(1));
    responder();
    instalada(false);
    render(<Usa />);
    instalada(true);
    estado.user = { ...persona, impersonator: { name: 'Soporte' } };
    render(<Usa />);
    estado.user = persona;
    estado.permisos = false;
    render(<Usa />);
    expect(apiGet).toHaveBeenCalledTimes(1);
    estado.permisos = true;
    savePref('u1', false);
    render(<Usa />);
    await act(async () => { await new Promise((r) => setTimeout(r, 20)); });
    expect(apiGet.mock.calls.every(([url]) => url === '/push')).toBe(true);
    expect(readAgendaCopy()).toBeNull();
  });

  it('si la sesión se cierra mientras copia, no vuelve a guardar', async () => {
    localStorage.setItem('auth_token', 'uno');
    let soltar: (v: unknown) => void = () => undefined;
    apiGet.mockImplementation((url: string) => (url === '/push' ? Promise.resolve({ data: { offline: { allowed: true, default: true } } }) : new Promise((r) => { soltar = r; })));
    render(<Usa />);
    await waitFor(() => expect(apiGet).toHaveBeenCalledTimes(2));
    localStorage.removeItem('auth_token');
    await act(async () => { soltar({ data: [cita()] }); });
    expect(readAgendaCopy()).toBeNull();
  });
});

describe('página sin conexión', () => {
  const guardar = (extra = {}) => localStorage.setItem(AGENDA_COPY_KEY, JSON.stringify({ owner: 'u1', business: 'Salón <b>V</b>', day: hoy, saved_at: Date.now(), idle_minutes: 30, items: agendaRows([cita()], hoy), ...extra }));
  const sesion = (id = 'u1') => { localStorage.setItem('auth_token', 't'); localStorage.setItem('user', JSON.stringify({ id })); localStorage.setItem('last_activity', String(Date.now())); };
  const abrir = () => {
    document.body.innerHTML = publico('sin-conexion.html').match(/<body>([\s\S]*)<\/body>/)![1].replace(/<script[\s\S]*?<\/script>/, '');
    vi.useFakeTimers({ toFake: ['setInterval'] });
    new Function(publico('sin-conexion.js'))();
    vi.useRealTimers();
    return { visible: !(document.getElementById('agenda') as HTMLElement).hidden, texto: document.body.textContent! };
  };

  it('muestra la copia con su hora y sin interpretar texto como código', () => {
    sesion(); guardar();
    const { visible, texto } = abrir();
    expect(visible).toBe(true);
    expect(texto).toContain('Rosa Huamán');
    expect(texto).toMatch(/Última copia: \d\d:\d\d/);
    expect(document.querySelector('#titulo b')).toBeNull();
  });

  it('borra lo guardado si es de otra cuenta, de otro día o no hay sesión', () => {
    sesion('otra'); guardar();
    expect(abrir().visible).toBe(false);
    expect(readAgendaCopy()).toBeNull();
    sesion(); guardar({ day: '2020-01-01' });
    expect(abrir().visible).toBe(false);
    expect(readAgendaCopy()).toBeNull();
    localStorage.removeItem('auth_token'); guardar();
    expect(abrir().visible).toBe(false);
    expect(readAgendaCopy()).toBeNull();
  });

  it('se oculta tras el tiempo sin actividad y fuera de la app instalada', () => {
    sesion(); guardar();
    localStorage.setItem('last_activity', String(Date.now() - 31 * 60_000));
    const { visible, texto } = abrir();
    expect(visible).toBe(false);
    expect(texto).not.toContain('Rosa');
    sesion(); instalada(false);
    expect(abrir().visible).toBe(false);
  });
});
