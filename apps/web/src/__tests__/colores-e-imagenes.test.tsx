import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import ColorPair from '@/features/personalization/components/ColorPair';
import { PostCards } from '@/features/web/components/Sections';
import SiteImage from '@/features/web/components/SiteImage';

const COMBOS = [
  { name: 'Marino y celeste', dark: '#031B4E', accent: '#00BDE0' },
  { name: 'Bosque y lima', dark: '#17402F', accent: '#A8D45A' },
];

afterEach(cleanup);

describe('Elegir los dos colores', () => {
  it('una combinación lista cambia los dos colores a la vez', () => {
    const onChange = vi.fn();
    render(<ColorPair value={COMBOS[0]} combos={COMBOS} onChange={onChange} />);

    fireEvent.click(screen.getByText('Bosque y lima'));

    expect(onChange).toHaveBeenCalledWith(expect.objectContaining({ dark: '#17402F', accent: '#A8D45A' }));
  });

  it('acepta el código corto y no manda un color mal escrito', () => {
    const onChange = vi.fn();
    render(<ColorPair value={COMBOS[0]} combos={COMBOS} onChange={onChange} />);
    const field = screen.getByLabelText('Color principal', { selector: 'input' });

    fireEvent.change(field, { target: { value: '#12' } });
    expect(onChange).not.toHaveBeenCalled();
    expect(screen.getByRole('alert').textContent).toContain('Escribe #');

    fireEvent.change(field, { target: { value: '#0af' } });
    expect(onChange).toHaveBeenCalledWith(expect.objectContaining({ dark: '#00AAFF', accent: '#00BDE0' }));
  });

  it('avisa que un principal muy claro se oscurecerá y que dos colores se parecen, sin bloquear', () => {
    const { container, rerender } = render(<ColorPair value={{ dark: '#FFEE88', accent: '#00BDE0' }} combos={COMBOS} onChange={() => {}} />);

    expect(container.querySelector('[data-color-adjusted]')).not.toBeNull();

    rerender(<ColorPair value={{ dark: '#222222', accent: '#2A2A2A' }} combos={COMBOS} onChange={() => {}} />);
    expect(container.querySelector('[data-color-adjusted]')).toBeNull();
    expect(container.querySelector('[data-color-similar]')).not.toBeNull();
  });
});

describe('Fotos del sitio', () => {
  it('respeta el encuadre, ofrece la copia chica y sin foto no pinta nada', () => {
    const { container, rerender } = render(<SiteImage image={{ url: '/a.webp', srcset: '/a-480.webp 480w, /a.webp 1600w', focus_x: 90, focus_y: 20, alt: 'Estilista' }} sizes="50vw" />);
    const image = container.querySelector('img')!;

    expect(image.style.objectPosition).toBe('90% 20%');
    expect(image.getAttribute('srcset')).toContain('480w');
    expect(image.getAttribute('alt')).toBe('Estilista');

    rerender(<SiteImage image={null} />);
    expect(container.querySelector('img')).toBeNull();
  });

  it('un artículo sin portada usa la foto de su rubro y con portada usa la suya', () => {
    const post = { id: '1', slug: 'a', title: 'Corte', excerpt: null, business_type: 'barber', business_type_name: 'Barbería', cover_url: null, published_at: '2026-12-01T00:00:00Z', reading_minutes: 2 };
    const images = { 'rubro:barber': { url: '/barberia.webp' } };
    const { container, rerender } = render(<PostCards posts={[post] as never} images={images} />);

    expect(container.querySelector('[data-post-rubro-image]')?.getAttribute('src')).toBe('/barberia.webp');

    rerender(<PostCards posts={[{ ...post, cover_url: '/propia.webp' }] as never} images={images} />);
    expect(container.querySelector('[data-post-rubro-image]')).toBeNull();
    expect(container.querySelector('img')?.getAttribute('src')).toBe('/propia.webp');
  });
});
