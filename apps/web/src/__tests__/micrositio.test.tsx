import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

const apiGet = vi.fn();
const apiPost = vi.fn();
const apiPut = vi.fn();
const permisos = { lista: null as string[] | null };

vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ user: { tenant: { vocabulary: { pros: 'Estilistas' } } }, can: (p: string) => permisos.lista === null || permisos.lista.includes(p), hasModule: () => true }) }));
vi.mock('@/lib/axios', () => ({ api: { get: (...a: unknown[]) => apiGet(...a), post: (...a: unknown[]) => apiPost(...a), put: (...a: unknown[]) => apiPut(...a), delete: vi.fn() } }));
vi.mock('@/features/customers/components/CustomerPicker', () => ({ default: () => null }));
vi.mock('@/features/web/components/SiteExtras', () => ({ default: () => null }));

const { default: SiteView } = await import('@/features/microsite/SiteView');
const { default: MicrositeEditor } = await import('@/features/microsite/panel/MicrositeEditor');
const { default: WorkForm } = await import('@/features/works/WorkForm');
const { default: InstallApp } = await import('@/features/microsite/InstallApp');
const { businessManifest } = await import('@/features/microsite/manifest');
const { agoText } = await import('@/features/microsite/when');

const comentario = (id: string, stars: number, comment: string) => ({ id, author: 'Rosa H.', stars, comment, service: 'Corte', date: '2026-12-20', reply: null, photo: null });
const info = {
  name: 'Salón Violeta', open: true, captcha_site_key: null, initials: 'SV', blog: false, contact: null,
  brand: { primary: null, accent: null, logo: null },
  page: { title: 'Salón Violeta', description: 'Reserva en línea', cover_url: null, show_policies: false, socials: { instagram: null, facebook: null, tiktok: null, whatsapp: '987654321' } },
  branches: [{ id: 'b1', name: 'Centro', address: 'Av. Ejemplo 123', phone: null, map_url: null, hours: { 1: [{ opens: '09:00', closes: '19:00' }] }, state: { open: true, text: 'Abierto ahora' } }],
};
const contenido = {
  about: 'Somos tres', team: [{ id: 'p1', name: 'Carla Medina', role: 'Color', bio: null, photo: null }], photos: [{ id: 'f1', url: '/f1', small: '/f1s', caption: 'Así atendemos' }], works: [],
  reviews: { average: 3.5, comments: 2, ratings: 5, stars: [5, 4, 3, 2, 1].map((stars) => ({ stars, count: stars === 5 || stars === 2 ? 1 : 0 })), items: [comentario('r1', 5, 'Excelente'), comentario('r2', 2, 'Llegaron tarde')], next_cursor: 'c2' },
  packages: [], faq: [{ q: '¿Cómo pago?', a: 'Con Yape' }],
};
const sitio = { ...contenido, active: true, canonical_url: 'https://x/reservar/violeta', schema_type: 'salon', app: null, offer: null, can_ask_review: true, sections: ['photos', 'about', 'reviews', 'faq'] };

beforeEach(() => { [apiGet, apiPost, apiPut].forEach((f) => f.mockReset()); permisos.lista = null; });

describe('página pública por secciones', () => {
  const ver = (cambios = {}) => render(<SiteView info={info as never} site={{ ...sitio, ...cambios } as never} slug="violeta" booking={<p>Reserva aquí</p>} />);
  const orden = () => Array.from(document.querySelectorAll('[data-site-section]')).map((n) => n.getAttribute('data-site-section'));

  it('respeta el orden, no nombra a la plataforma y siempre muestra reserva y ubicación', () => {
    ver();
    expect(orden()).toEqual(['photos', 'about', 'reviews', 'faq']);
    expect(document.body.textContent).toContain('Reserva aquí');
    expect(document.body.textContent).toContain('Av. Ejemplo 123');
    expect(document.body.textContent).toContain('Abierto ahora');
    expect(document.body.innerHTML).not.toMatch(/citaspro360/i);
  });

  it('con las reservas cerradas no ofrece reservar', () => {
    render(<SiteView info={{ ...info, open: false } as never} site={sitio as never} slug="violeta" booking={<p>Cerrado</p>} />);
    expect(screen.queryByText('Reservar')).toBeNull();
    expect(screen.getByText('Escribir por WhatsApp')).toBeTruthy();
  });

  it('muestra también los comentarios bajos y dice cuántos permitieron publicarse', () => {
    ver();
    expect(screen.getByText('Llegaron tarde')).toBeTruthy();
    expect(document.querySelector('[data-site-consent-note]')!.textContent).toContain('De 5 personas que calificaron, 2 permitieron');
  });

  it('filtra por estrellas y trae más sin repetir', async () => {
    apiGet.mockResolvedValueOnce({ data: { items: [comentario('r3', 4, 'Otro más')], next_cursor: null } }).mockResolvedValueOnce({ data: { items: [comentario('r2', 2, 'Llegaron tarde')], next_cursor: null } });
    ver();
    fireEvent.click(screen.getByText('Ver más comentarios'));
    await screen.findByText('Otro más');
    expect(apiGet.mock.calls[0][1]).toEqual({ params: { cursor: 'c2' } });
    expect(screen.getByText('Excelente')).toBeTruthy();
    fireEvent.click(document.querySelector('[data-site-stars="2"]')!);
    await waitFor(() => expect(screen.queryByText('Excelente')).toBeNull());
    expect(apiGet.mock.calls[1][1]).toEqual({ params: { stars: 2 } });
  });

  it('pide el enlace para comentar con el contacto', async () => {
    apiPost.mockResolvedValue({ data: { message: 'Si te atendiste aquí, te llegará un enlace.' } });
    ver();
    fireEvent.click(screen.getByText('Dejar un comentario'));
    fireEvent.change(screen.getByPlaceholderText('Tu celular o correo'), { target: { value: '987654321' } });
    fireEvent.submit(document.querySelector('[data-ask-review]')!);
    await screen.findByText(/te llegará un enlace/);
    expect(apiPost.mock.calls[0]).toEqual(['/public/booking/violeta/review-link', { contact: '987654321', turnstile_token: '' }]);
  });
});

describe('editor del micrositio', () => {
  const secciones = ['about', 'team', 'photos', 'works', 'reviews', 'packages', 'faq'].map((key) => ({ key, on: key !== 'packages' }));
  const datos = {
    active: true, published: true, open: true, url: 'https://x/reservar/violeta', slug: 'violeta', info, preview: contenido, photos: [{ id: 'f1', caption: 'Así atendemos' }], photos_limit: 10, reviews_count: 2, works_count: 0, services: [],
    site: { about: 'Somos tres', offer: { on: false, title: null, text: null, until: null, service_id: null }, sections: secciones, faq: contenido.faq },
    checklist: [{ key: 'about', done: true, text: 'Cuenta quiénes son', href: null }, { key: 'cover', done: false, text: 'Sube una foto de portada', href: null }], progress: 50,
    app: { available: false, on: false, identity: { slug: 'violeta', name: 'Salón Violeta', short_name: 'Salón', color: 'navy', background: 'white', initials: 'SV', icon: null, own_icon: false } },
  };
  const abrir = async () => { apiGet.mockResolvedValue({ data: datos }); render(<MicrositeEditor />); await screen.findByText('Tu página está al 50 %'); };
  const filas = () => Array.from(document.querySelectorAll('[data-site-row]')).map((n) => n.getAttribute('data-site-row'));

  it('ordena con las flechas, guarda y deja el foco en la misma sección', async () => {
    await abrir();
    apiPut.mockImplementation((_url: string, body: { sections: unknown }) => Promise.resolve({ data: { ...datos, site: { ...datos.site, sections: body.sections }, message: 'Tu página quedó guardada.' } }));
    fireEvent.click(screen.getByLabelText('Bajar Quiénes somos'));
    await screen.findByText('Tu página quedó guardada.');
    expect(filas()).toEqual(['team', 'about', 'photos', 'works', 'reviews', 'packages', 'faq']);
    expect(apiPut.mock.calls[0][1].sections).toHaveLength(7);
    await waitFor(() => expect(document.activeElement).toBe(screen.getByLabelText('Bajar Quiénes somos')));
    expect(screen.getByRole('status').textContent).toBe('Quiénes somos pasó al lugar 2 de 7.');
  });

  it('apagar una sección la quita de la vista previa', async () => {
    await abrir();
    const vista = document.querySelector('[data-site-preview]')!;
    expect(vista.querySelector('[data-site-section="faq"]')).toBeTruthy();
    apiPut.mockReturnValue(new Promise(() => undefined));
    fireEvent.click(screen.getByLabelText('Mostrar Preguntas frecuentes'));
    expect(vista.querySelector('[data-site-section="faq"]')).toBeNull();
  });

  it('lo que se escribe en el panel lateral se ve al costado y al cancelar vuelve', async () => {
    await abrir();
    const vista = document.querySelector('[data-site-preview]') as HTMLElement;
    fireEvent.click(screen.getByLabelText('Editar Quiénes somos'));
    const formulario = document.querySelector('[data-site-form="about"]') as HTMLElement;
    fireEvent.change(within(formulario).getByRole('textbox'), { target: { value: 'Desde 1998' } });
    expect(vista.textContent).toContain('Desde 1998');
    fireEvent.click(within(formulario).getByText('Cancelar'));
    expect(vista.textContent).toContain('Somos tres');
  });

  it('sin permiso no se puede cambiar, y sin la app en el plan no se enciende', async () => {
    permisos.lista = ['settings.view'];
    await abrir();
    expect((screen.getByLabelText('Mostrar Fotos') as HTMLButtonElement).disabled).toBe(true);
    expect(screen.queryByLabelText('Editar la portada')).toBeNull();
    expect((screen.getByLabelText('Ofrecer tu app') as HTMLButtonElement).disabled).toBe(true);
  });
});

describe('fotos de trabajos', () => {
  const pagina = { items: [], meta: { page: 1, pages: 1, total: 0, per_page: 12 }, used: 0, max: 2000, public_limit: 24, sensitive: false, own_professional_id: 'p1', site_active: true, professionals: [{ id: 'p1', name: 'Carla' }], services: [] };
  const foto = { id: 'w1', professional: { id: 'p1', name: 'Carla' }, service: null, customer: null, caption: null, consent: true, consent_at: null, consent_by: null, published: true, after: '/a', before: null, created_at: '' };
  const abrir = (page = {}, photo: unknown = null) => render(<WorkForm page={{ ...pagina, ...page } as never} photo={photo as never} onClose={vi.fn()} onSaved={vi.fn()} />);
  const publicar = () => screen.getByRole('switch', { name: 'Mostrar en tu página' }) as HTMLButtonElement;

  it('sin permiso no deja publicar y quitarlo la despublica', async () => {
    abrir();
    expect(publicar().disabled).toBe(true);
    document.body.innerHTML = '';
    apiPut.mockResolvedValue({ data: {} });
    abrir({}, foto);
    fireEvent.click(screen.getByRole('switch', { name: 'La persona dio su permiso' }));
    expect(publicar().getAttribute('aria-checked')).toBe('false');
    fireEvent.submit(document.querySelector('[data-work-form]')!);
    await waitFor(() => expect(apiPut.mock.calls[0][1]).toMatchObject({ consent: false, published: false }));
  });

  it('en salud pide de quién es antes de publicar', () => {
    abrir({ sensitive: true });
    fireEvent.click(screen.getByRole('switch', { name: 'La persona dio su permiso' }));
    expect(publicar().disabled).toBe(true);
  });

  it('exige la foto del resultado', () => {
    abrir();
    fireEvent.submit(document.querySelector('[data-work-form]')!);
    expect(screen.getByRole('alert').textContent).toBe('Sube la foto del resultado.');
    expect(apiPost).not.toHaveBeenCalled();
  });
});

describe('app de cada negocio', () => {
  const app = { slug: 'violeta', name: 'Salón Violeta', short_name: 'Salón', color: 'navy', background: 'white', initials: 'SV', icon: null, own_icon: false };

  it('se instala con el nombre, color e ícono del negocio y abre en su reserva', () => {
    const m = businessManifest(app, false);
    expect(m).toMatchObject({ id: '/reservar/violeta', start_url: '/reservar/violeta', name: 'Salón Violeta', theme_color: 'navy', display: 'standalone', lang: 'es' });
    expect(m.icons.map((i) => `${i.sizes} ${i.purpose}`)).toEqual(['192x192 any', '192x192 maskable', '512x512 any', '512x512 maskable']);
    expect(JSON.stringify(m)).not.toMatch(/citaspro360/i);
    expect(businessManifest(app, true).start_url).toBe('/');
  });

  it('solo ofrece instalar cuando el navegador lo permite y nunca sin el módulo', async () => {
    vi.stubGlobal('matchMedia', () => ({ matches: false }));
    render(<InstallApp app={null} />);
    render(<InstallApp app={app} />);
    expect(document.querySelector('[data-install-app]')).toBeNull();
    const prompt = vi.fn().mockResolvedValue(undefined);
    fireEvent(window, Object.assign(new Event('beforeinstallprompt'), { prompt, userChoice: Promise.resolve({ outcome: 'accepted' }) }));
    fireEvent.click(await screen.findByText('Instalar'));
    expect(prompt).toHaveBeenCalled();
    await waitFor(() => expect(document.querySelector('[data-install-app]')).toBeNull());
    vi.unstubAllGlobals();
  });
});

it('dice hace cuánto fue el comentario', () => {
  const hoy = new Date(2026, 11, 26);
  expect(['2026-12-26', '2026-12-25', '2026-12-20', '2026-10-20', '2025-01-01'].map((d) => agoText(d, hoy))).toEqual(['hoy', 'ayer', 'hace 6 días', 'hace 2 meses', 'hace 1 año']);
});

it('la ficha del negocio usa los colores del negocio y no los de la plataforma', async () => {
  const { default: ListingShell } = await import('@/features/marketplace/public/ListingShell');
  const ver = (brand: unknown) => render(<ListingShell site={{ analytics: {}, cookie_banner: false, cookie_text: '' } as never} slug="violeta" name="Salón Violeta" identity={{ code: null, initials: 'SV', brand } as never} bookingPath="/reservar/violeta"><p>Ficha</p></ListingShell>);
  const violeta = `#${'3D203F'}`;
  ver({ primary: violeta, accent: null, logo: null });
  expect((document.querySelector('[data-listing-shell]') as HTMLElement).style.getPropertyValue('--brand-solid').toUpperCase()).toBe(violeta);
  document.body.innerHTML = '';
  ver(null);
  expect((document.querySelector('[data-listing-shell]') as HTMLElement).style.getPropertyValue('--brand-solid')).toBe('');
});
