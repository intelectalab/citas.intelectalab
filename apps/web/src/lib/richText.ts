const HTML_TAG = /<(p|br|strong|b|em|i|u|h[1-6]|ul|ol|li|a|div|img)\b[^>]*>/i;

export const BLOG_IMAGE = /^(https?:\/\/[^\s"<>/]+)?\/api\/blog-images\/[a-f0-9-]{36}\.(jpg|png|webp)$/i;

export const WEB_IMAGE = /^https:\/\/[^\s"<>]+$/i;

const escape = (text: string) => text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

export const isHtml = (text: string | null | undefined) => HTML_TAG.test(text ?? '');

export const textToHtml = (text: string) => {
  const clean = text.replace(/\r\n?/g, '\n').trim();
  if (!clean) return '';
  return clean.split('\n\n').map((part) => part.replace(/^\n+|\n+$/g, '')).map((part) => `<p>${escape(part).replace(/\n/g, '<br>')}</p>`).join('');
};

const KEEP = new Set(['p', 'br', 'strong', 'b', 'em', 'i', 'u', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'a', 'mark', 'div', 'span']);

const SAFE_HREF = /^(https?:\/\/|mailto:|tel:|\/(?!\/)|#|\[[^\]\s]+\]$)/i;

const quoteAttr = (text: string) => text.replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

const attribute = (attrs: string, name: string) => {
  const found = new RegExp(`\\b${name}\\s*=\\s*("([^"]*)"|'([^']*)'|([^\\s>]+))`, 'i').exec(attrs);
  return found ? (found[2] ?? found[3] ?? found[4] ?? '') : null;
};

export const sanitizeHtml = (html: string) => html
  .replace(/<!--[\s\S]*?-->/g, '')
  .replace(/<(script|style|iframe|object|embed|svg|math|template|noscript|textarea|title|select|button|form)\b[\s\S]*?<\/\1\s*>/gi, '')
  .replace(/<\/?([a-zA-Z][a-zA-Z0-9]*)\b([^>]*)>/g, (tag: string, rawName: string, attrs: string) => {
    const name = rawName.toLowerCase();
    if (name === 'img') {
      const src = (attribute(attrs, 'src') ?? '').trim();
      return BLOG_IMAGE.test(src) || WEB_IMAGE.test(src) ? `<img src="${quoteAttr(src)}" alt="${quoteAttr(attribute(attrs, 'alt') ?? '')}">` : '';
    }
    if (!KEEP.has(name)) return '';
    if (tag.startsWith('</')) return name === 'br' ? '' : `</${name}>`;
    if (name !== 'a') return `<${name}>`;
    const href = attribute(attrs, 'href');
    const title = attribute(attrs, 'title');
    const safeHref = href !== null && SAFE_HREF.test(href.trim()) ? ` href="${quoteAttr(href.trim())}"` : '';
    return `<a${safeHref}${title ? ` title="${quoteAttr(title)}"` : ''}>`;
  });

export const toHtml = (body: string | null | undefined) => (isHtml(body) ? sanitizeHtml(body ?? '') : textToHtml(body ?? ''));

export const htmlToText = (body: string | null | undefined) => {
  if (!isHtml(body)) return body ?? '';
  const text = (body ?? '')
    .replace(/<br\s*\/?>/gi, '\n')
    .replace(/<li[^>]*>/gi, '• ')
    .replace(/<\/(p|h[1-6]|li|ul|ol|div)>/gi, '\n')
    .replace(/<[^>]+>/g, '')
    .replace(/&nbsp;/g, ' ')
    .replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&amp;/g, '&');
  return text.replace(/\n{3,}/g, '\n\n').trim();
};

const URL_IN_TEXT = /\bhttps?:\/\/[^\s<>"']+[^\s<>"'.,;:!?)\]]/g;

export const linkifyHtml = (html: string) => {
  let inLink = 0;
  return html.split(/(<[^>]+>)/g).map((part) => {
    if (part.startsWith('<')) {
      if (/^<a\b/i.test(part)) inLink += 1;
      else if (/^<\/a>/i.test(part)) inLink = Math.max(0, inLink - 1);
      return part;
    }
    return inLink > 0 ? part : part.replace(URL_IN_TEXT, (url) => `<a href="${url}">${url}</a>`);
  }).join('');
};
