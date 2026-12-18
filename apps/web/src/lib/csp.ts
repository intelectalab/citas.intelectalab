const origin = (value: string | undefined) => {
  try {
    return value ? new URL(value).origin : '';
  } catch {
    return '';
  }
};

export function buildCsp(nonce: string | null, isDev = process.env.NODE_ENV === 'development'): string {
  const api = origin(process.env.NEXT_PUBLIC_API_URL) || 'http://localhost:8000';
  const secure = !isDev && api.startsWith('https://');
  const extra = (process.env.CSP_EXTRA_ORIGINS ?? '').split(',').map((item) => item.trim()).filter((item) => /^https:\/\/[^\s;,'"]+$/.test(item)).join(' ');
  const analytics = 'https://www.googletagmanager.com https://*.google-analytics.com https://*.analytics.google.com https://connect.facebook.net https://www.facebook.com';
  const captcha = 'https://challenges.cloudflare.com';
  const scripts = nonce
    ? `'self' 'nonce-${nonce}' 'strict-dynamic' https: 'unsafe-inline'${isDev ? " 'unsafe-eval'" : ''}`
    : `'self' 'unsafe-inline'${isDev ? " 'unsafe-eval'" : ''} ${analytics} ${captcha} ${extra}`;

  return [
    "default-src 'self'",
    `script-src ${scripts}`,
    "style-src 'self' 'unsafe-inline'",
    `img-src 'self' data: blob: https: ${api}`,
    "font-src 'self' data:",
    `connect-src 'self' ${api} https:${isDev ? ' ws: http://localhost:*' : ''}`,
    `frame-src 'self' ${api} https:`,
    `media-src 'self' blob: data: ${api} https:`,
    "worker-src 'self' blob:",
    "object-src 'none'",
    "base-uri 'self'",
    `form-action 'self' ${api} https:`,
    "frame-ancestors 'self'",
    ...(secure ? ['upgrade-insecure-requests'] : []),
  ].map((item) => item.replace(/\s+/g, ' ').trim()).join('; ');
}

export function newNonce(): string {
  const bytes = new Uint8Array(16);
  crypto.getRandomValues(bytes);
  let text = '';
  bytes.forEach((byte) => { text += String.fromCharCode(byte); });
  return btoa(text);
}
