import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { api } from '@/lib/axios';
import DemoForm from '@/features/web/components/demo/DemoForm';
import RubroView from '@/features/web/components/rubro/RubroView';
import PostView from '@/features/web/components/blog/PostView';
import SiteHomePage from '@/features/web/admin/SiteHomePage';
import BlogEditor, { AUTOSAVE_MS } from '@/features/web/admin/BlogEditor';
import LeadSettings from '@/features/web/admin/crm/LeadSettings';

const push = vi.fn();
vi.mock('next/navigation', () => ({ useRouter: () => ({ push, replace: vi.fn(), refresh: vi.fn() }), useSearchParams: () => new URLSearchParams(), usePathname: () => '/' }));
vi.mock('@/app/components/common/RichTextEditor', () => ({ default: ({ value, onChange }: { value: string; onChange: (html: string) => void }) => <textarea aria-label="Contenido" value={value} onChange={(e) => onChange(e.target.value)} /> }));

const DAYS = [
  { date: '2026-12-29', slots: [{ value: 'morning', label: '9 a 12', spoken: 'en la mañana' }, { value: 'afternoon', label: '3 a 6', spoken: 'en la tarde' }] },
  { date: '2027-01-02', slots: [{ value: 'morning', label: '9 a 12', spoken: 'en la mañana' }] },
];

const TYPE = {
  slug: 'barber', name: 'Barbería', short_name: 'Barbería', group: 'Belleza', description: null, tagline: 'Sin sillas vacías', own_name: 'tu barbería', tones: null,
  vocabulary: { client: 'Cliente' }, modules_off: [],
  categories: [{ name: 'Cortes', services: [{ name: 'Corte clásico', minutes: 30, price: 25 }, { name: 'Corte y barba', minutes: 60, price: 60 }] }],
  record: { name: 'Ficha', fields: ['Tipo de cabello'] },
  content: { h1: 'Menos espera en tu barbería', sub: 'Todo en orden', plan: null, pains: [{ before: 'Cuaderno', after: 'Agenda' }], feats: [{ title: 'Uno', text: 'Texto uno' }, { title: 'Dos', text: 'Texto dos' }, { title: 'Tres', text: 'Texto tres' }], faq: [{ q: '¿Sirve?', a: 'Sí' }] },
};
const SITE = { product_name: 'CitasPro360', allow_signup: true, contact_form: false, texts: { cta_title: 'Pruébalo', cta_text: null } };

beforeEach(() => { push.mockReset(); sessionStorage.clear(); });
afterEach(() => { vi.restoreAllMocks(); vi.useRealTimers(); });

describe('pedir una demostración', () => {
  const fill = () => {
    fireEvent.change(screen.getByLabelText('Tu nombre'), { target: { value: 'Rosa Huamán' } });
    fireEvent.change(screen.getByLabelText('Tu celular'), { target: { value: '987654321' } });
    fireEvent.click(screen.getByRole('checkbox'));
  };

  it('el sábado ofrece solo las partes del día que se atienden y manda el día elegido', async () => {
    const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { message: 'Gracias' } });
    render(<DemoForm days={DAYS} types={[{ value: 'barber', label: 'Barbería' }]} />);
    fireEvent.click(screen.getByRole('button', { name: /en la tarde/ }));
    fireEvent.click(screen.getByRole('button', { name: /sábado/ }));

    expect(screen.queryByRole('button', { name: /en la tarde/ })).toBeNull();
    expect(screen.getByRole('button', { name: /en la mañana/ }).getAttribute('aria-pressed')).toBe('true');
    fill();
    fireEvent.click(screen.getByRole('button', { name: 'Pedir mi demostración' }));
    await waitFor(() => expect(post).toHaveBeenCalledWith('/web/leads', expect.objectContaining({ form: 'demo', preferred_on: '2027-01-02', preferred_slot: 'morning' })));
    expect(await screen.findByText(/Todavía no es una cita confirmada/)).toBeTruthy();
  });

  it('si falla el envío conserva lo escrito', async () => {
    vi.spyOn(api, 'post').mockRejectedValue(new Error('sin red'));
    render(<DemoForm days={DAYS} types={[]} />);
    fill();
    fireEvent.click(screen.getByRole('button', { name: 'Pedir mi demostración' }));
    expect(await screen.findByRole('alert')).toBeTruthy();
    expect((screen.getByLabelText('Tu nombre') as HTMLInputElement).value).toBe('Rosa Huamán');
  });
});

describe('página de un rubro', () => {
  const view = (type: unknown) => render(<RubroView data={{ business_type: type, posts: [], testimonials: [], image: null } as never} site={SITE as never} plans={[]} all={[]} />);

  it('nombra el negocio en cada título y suma los servicios que se tocan', () => {
    view(TYPE);
    expect(screen.getByRole('heading', { name: 'Lo que tu barbería necesita' })).toBeTruthy();
    const box = document.querySelector('[data-example-services]') as HTMLElement;
    expect(within(box).getByRole('status').textContent).toContain('1 servicio, 30 min');
    fireEvent.click(within(box).getByRole('button', { name: /Corte y barba/ }));
    expect(within(box).getByRole('status').textContent).toContain('2 servicios');
    expect(within(box).getByRole('status').textContent).toContain('85');
  });

  it('un rubro sin contenido no deja títulos vacíos', () => {
    view({ ...TYPE, content: null, categories: [], record: null });
    expect(screen.getAllByRole('heading').every((heading) => heading.textContent?.trim())).toBe(true);
    expect(document.querySelector('[data-before-after], [data-business-benefits], [data-business-record], [data-example-services], [data-business-faq]')).toBeNull();
  });
});

describe('artículo del blog', () => {
  it('invita al rubro del artículo y no deja pasar código', () => {
    const post = { id: '1', slug: 'a', title: 'Corte', excerpt: 'Resumen', body: '<p>Hola</p><script>alert(1)</script>', business_type: 'barber', business_type_name: 'Barbería', cover_url: null, published_at: '2026-12-01T00:00:00Z', reading_minutes: 2, author: null };
    const { container } = render(<PostView data={{ post, related: [], business_type: TYPE } as never} site={SITE as never} />);
    expect(screen.getByText('Mira cómo funciona para tu barbería')).toBeTruthy();
    expect(screen.queryByText('Sigue leyendo')).toBeNull();
    expect(container.querySelector('article script')).toBeNull();
  });
});

const HOME = {
  values: { landing: { title: 'Hola', highlight: null, description: null, primary_button: 'Empieza', secondary_button: 'Demo' }, promo_enabled: false, promo_text: null, promo_coupon: null, sections: [{ id: 'rubros', on: true }, { id: 'agenda', on: true }], big_rubros: [], rubros_title: 'Rubros', rubros_text: null, pricing_title: 'Precios', pricing_text: null, home_texts: { agenda: { title: 'Agenda', text: null } } },
  has_draft: false, draft_at: null, rubros: [], token: 'abc', versions: [],
  sections: [{ id: 'rubros', label: 'Rubros', hint: 'Fotos', filled: true, texts: false }, { id: 'agenda', label: 'Agenda del equipo', hint: 'Ejemplo', filled: false, texts: true }],
};

describe('página de inicio en la consola', () => {
  it('mueve, oculta y avisa que falta publicar', async () => {
    vi.spyOn(api, 'get').mockResolvedValue({ data: HOME });
    const put = vi.spyOn(api, 'put').mockImplementation(async (_url, values) => ({ data: { ...HOME, values, has_draft: true } }) as never);
    render(<SiteHomePage />);
    expect((await screen.findByRole('button', { name: 'Publicar' }) as HTMLButtonElement).disabled).toBe(true);
    expect(screen.getByText(/Sin contenido/)).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Subir Agenda del equipo' }));
    await waitFor(() => expect(put).toHaveBeenCalledWith('/admin/site/home', expect.objectContaining({ sections: [{ id: 'agenda', on: true }, { id: 'rubros', on: true }] })));
    fireEvent.click(await screen.findByRole('switch', { name: 'Mostrar Rubros' }));
    expect(await screen.findByText('1 de 2 visibles')).toBeTruthy();
    expect((screen.getByRole('button', { name: 'Publicar' }) as HTMLButtonElement).disabled).toBe(false);
  });
});

describe('horario de atención en Interesados', () => {
  it('cada día guarda su propia hora y se puede cerrar', async () => {
    const attention = [{ day: 1, from: '09:00', to: '18:00' }, { day: 6, from: '09:00', to: '13:00' }];
    const settings = { points: { demo: 1, trial: 1, responded: 1, team: 1, plan: 1, idle: -1 }, team_min: 3, plan_min: null, idle_days: 7, hot_from: 60, warm_from: 35, lost_reasons: [], lost_reminder_days: 60, proposal_days: 15, proposal_task_days: 2, demo_wait_hours: 2, templates: [], attention };
    vi.spyOn(api, 'get').mockResolvedValue({ data: { settings, recipients: null, team: [] } });
    const put = vi.spyOn(api, 'put').mockResolvedValue({ data: {} });
    const { container } = render(<LeadSettings mode="settings" onSaved={() => {}} />);
    fireEvent.click(await screen.findByRole('switch', { name: 'Atienden el lunes' }));
    expect((screen.getByRole('switch', { name: 'Atienden el sábado' }) as HTMLButtonElement).disabled).toBe(true);
    fireEvent.click(screen.getByRole('switch', { name: 'Atienden el martes' }));
    fireEvent.submit(container.querySelector('form')!);
    await waitFor(() => expect(put).toHaveBeenCalledWith('/admin/web/leads/settings', { settings: expect.objectContaining({ attention: [{ day: 2, from: '09:00', to: '13:00' }, { day: 6, from: '09:00', to: '13:00' }] }) }));
  });
});

describe('editor del blog', () => {
  const item = { id: 'p1', slug: 'hola', title: 'Hola mundo', excerpt: '', body: '<p>Texto</p>', business_type: null, business_type_name: null, seo_title: null, seo_description: null, author: null, keyword: null, cover_url: null, status: 'published', state: 'published', published_at: '2026-12-01T00:00:00Z', updated_at: '2026-12-01', reading_minutes: 1, views: 0, seo_warnings: [], revision: null };
  const data = { item, business_types: [], ai: false, token: 'tok' };

  it('guarda solo cada 20 segundos aunque se siga escribiendo', async () => {
    vi.spyOn(api, 'get').mockResolvedValue({ data });
    const put = vi.spyOn(api, 'put').mockResolvedValue({ data });
    render(<BlogEditor id="p1" />);
    const title = await screen.findByLabelText('Título');
    vi.useFakeTimers();
    fireEvent.change(title, { target: { value: 'Hola a todos' } });
    vi.advanceTimersByTime(AUTOSAVE_MS / 2);
    fireEvent.change(title, { target: { value: 'Hola a todas' } });
    expect(put).not.toHaveBeenCalled();
    await vi.advanceTimersByTimeAsync(AUTOSAVE_MS / 2);
    expect(put).toHaveBeenCalledTimes(1);
    expect(put).toHaveBeenCalledWith('/admin/web/posts/p1/autosave', expect.objectContaining({ title: 'Hola a todas' }));
    expect((title as HTMLInputElement).value).toBe('Hola a todas');
  });

  it('lo publicado se actualiza y la IA sin conectar queda apagada', async () => {
    vi.spyOn(api, 'get').mockResolvedValue({ data });
    render(<BlogEditor id="p1" />);
    expect(await screen.findByRole('button', { name: 'Actualizar' })).toBeTruthy();
    expect((screen.getByRole('button', { name: /IA proponga/ }) as HTMLButtonElement).disabled).toBe(true);
  });
});
