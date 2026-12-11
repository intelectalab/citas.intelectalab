import { describe, expect, it } from 'vitest';
import { sanitizeHtml, toHtml } from '@/lib/richText';

const subida = 'https://api.citas.pe/api/blog-images/0f8e2b1a-1111-4222-8333-944455556666.jpg';

describe('imágenes dentro del texto del blog', () => {
  it('deja la imagen subida y la puesta por enlace https, con su descripción', () => {
    const html = sanitizeHtml(`<p>Hola</p><img src="${subida}" alt="Sillón"><img src="https://fotos.ejemplo.pe/barba.jpg" alt="Barba">`);
    expect(html).toBe(`<p>Hola</p><img src="${subida}" alt="Sillón"><img src="https://fotos.ejemplo.pe/barba.jpg" alt="Barba">`);
  });

  it('quita las imágenes sin https, con javascript o incrustadas', () => {
    const html = sanitizeHtml('<p>Hola</p><img src="http://inseguro.pe/a.png"><img src="javascript:alert(1)"><img src="data:image/png;base64,AAAA"><img src="x" onerror="alert(1)">');
    expect(html).toBe('<p>Hola</p>');
  });

  it('un texto que solo tiene una imagen se sigue leyendo como texto con formato al abrirlo en el editor', () => {
    expect(toHtml(`<img src="${subida}" alt="">`)).toBe(`<img src="${subida}" alt="">`);
  });
});
