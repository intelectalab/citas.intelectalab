export const slugify = (text: string) => text.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 80);

export const EMPTY_POST = { title: '', slug: '', excerpt: '', body: '', business_type: '', seo_title: '', seo_description: '', author: '', keyword: '', status: 'draft' as 'draft' | 'published' };

export type PostForm = typeof EMPTY_POST;

const plainText = (html: string) => html.replace(/<[^>]+>/g, ' ').replace(/&nbsp;/g, ' ').replace(/\s+/g, ' ').trim();
const fold = (text: string) => text.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

export function liveWarnings(form: PostForm, hasCover: boolean, platform: boolean): string[] {
  const out: string[] = [];
  if (!form.seo_title.trim()) out.push('Falta el título para buscadores.');
  else if (form.seo_title.length > 65) out.push(`El título para buscadores pasa de 65 caracteres (${form.seo_title.length}): Google lo cortará.`);
  if (!form.seo_description.trim()) out.push('Falta la descripción para buscadores.');
  else if (form.seo_description.length > 160) out.push(`La descripción para buscadores pasa de 160 caracteres (${form.seo_description.length}).`);
  if (!hasCover) out.push('No tiene portada: al compartirlo saldrá sin imagen.');
  const text = plainText(form.body);
  const words = text ? text.split(' ').length : 0;
  if (!form.excerpt.trim()) out.push('Falta el resumen: es lo que se ve en la lista del blog.');
  if (words < 300) out.push(`El artículo es corto (${words} palabras): a Google le van mejor los de 300 palabras o más.`);
  if (!/<h[23][\s>]/i.test(form.body)) out.push('No tiene subtítulos: divide el texto con al menos un subtítulo.');
  if (/<img\b(?![^>]*\balt="[^"]+")[^>]*>/i.test(form.body)) out.push('Hay imágenes sin texto alternativo: descríbelas para buscadores y lectores de pantalla.');
  if (platform && !/href="\/(register|precios|rubros|blog|demostracion)/i.test(form.body)) out.push('No enlaza a otras páginas del sitio (por ejemplo a Precios o a la prueba gratis).');
  const keyword = fold(form.keyword.trim());
  if (!keyword) {
    out.push('Falta la palabra clave: la frase que la gente escribiría en Google para encontrarlo.');
  } else {
    if (!fold(form.title).includes(keyword) && !fold(form.seo_title).includes(keyword)) out.push('La palabra clave no está en el título.');
    if (form.seo_description.trim() && !fold(form.seo_description).includes(keyword)) out.push('La palabra clave no está en la descripción para buscadores.');
    if (!fold(text.slice(0, 600)).includes(keyword)) out.push('La palabra clave no aparece al comienzo del texto.');
    if (!form.slug.includes(slugify(keyword))) out.push('La dirección del artículo no lleva la palabra clave.');
  }
  return out;
}
