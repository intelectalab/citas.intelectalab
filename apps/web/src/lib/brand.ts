export const FONTS = [
  { id: 'jakarta', name: 'Plus Jakarta Sans', hint: 'Moderna y clara', stack: 'var(--font-jakarta)' },
  { id: 'franklin', name: 'Libre Franklin', hint: 'Sobria', stack: 'var(--font-franklin)' },
  { id: 'nunito', name: 'Nunito', hint: 'Redondeada y amable', stack: 'var(--font-nunito)' },
  { id: 'lora', name: 'Lora', hint: 'Clásica, con remates', stack: 'var(--font-lora), Georgia, serif' },
  { id: 'sistema', name: 'La de cada dispositivo', hint: 'La que ya trae la computadora o el celular', stack: "-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto" },
] as const;

export type FontId = (typeof FONTS)[number]['id'];

export const cleanFont = (value: string | null | undefined): FontId | null => FONTS.find((font) => font.id === value)?.id ?? null;

export const fontStack = (id: FontId): string => `${FONTS.find((font) => font.id === id)!.stack}, system-ui, sans-serif`;

export interface BrandColors {
  primary: string;
  accent: string;
  menu: string;
  pair?: boolean;
  font?: string | null;
}

export interface TenantBranding {
  primary: string | null;
  accent: string | null;
  menu: string | null;
  short_name: string | null;
  logo_url: string | null;
  logo_dark_url: string | null;
  pair?: boolean;
  font?: string | null;
  colors?: BrandColors & { soft?: string; source?: string };
}

export const DEFAULT_BRAND: BrandColors = { primary: '#031B4E', accent: '#00BDE0', menu: '#031B4E', pair: true };

const HEX = /^#[0-9a-f]{6}$/i;

export const cleanHex = (value: string): string | null => {
  const raw = value.trim().replace(/^#?/, '#');
  const full = /^#[0-9a-f]{3}$/i.test(raw) ? `#${[...raw.slice(1)].map((c) => c + c).join('')}` : raw;
  return HEX.test(full) ? full.toUpperCase() : null;
};

export const isHex = (value: string | null | undefined): value is string => Boolean(value && HEX.test(value));

type Rgb = [number, number, number];

const toRgb = (hex: string): Rgb => [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16)) as Rgb;

const toHex = ([r, g, b]: Rgb) =>
  `#${[r, g, b].map((v) => Math.round(Math.min(255, Math.max(0, v))).toString(16).padStart(2, '0')).join('')}`.toUpperCase();

export const mix = (hex: string, other: string, amount: number): string => {
  const a = toRgb(hex);
  const b = toRgb(other);
  return toHex([0, 1, 2].map((i) => a[i] + (b[i] - a[i]) * amount) as Rgb);
};

const luminance = (hex: string) => {
  const [r, g, b] = toRgb(hex).map((v) => {
    const c = v / 255;
    return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
  });
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
};

export const contrast = (a: string, b: string) => {
  const [hi, lo] = [luminance(a), luminance(b)].sort((x, y) => y - x);
  return (hi + 0.05) / (lo + 0.05);
};

export const isLight = (hex: string) => contrast(hex, '#000000') > contrast(hex, '#FFFFFF');

export const darkenUntil = (hex: string, against: string, ratio: number): string => {
  let color = hex;
  for (let step = 0; step < 40 && contrast(color, against) < ratio; step++) color = mix(color, '#000000', 0.06);
  return color;
};

export const lightenUntil = (hex: string, against: string, ratio: number): string => {
  let color = hex;
  for (let step = 0; step < 40 && contrast(color, against) < ratio; step++) color = mix(color, '#FFFFFF', 0.06);
  return contrast(color, against) >= ratio || contrast('#FFFFFF', against) < contrast(color, against) ? color : '#FFFFFF';
};

export const INK_DARK = '#0F172A';

export const onColor = (background: string): string =>
  contrast(background, '#FFFFFF') >= contrast(background, INK_DARK) ? '#FFFFFF' : INK_DARK;

export const inkOn = (background: string | null | undefined): string => (isHex(background) ? onColor(background) : '#FFFFFF');

export interface TextOnColor {
  color: string;
  ratio: number;
  whiteRatio: number;
  auto: boolean;
  ok: boolean;
}

export const textOn = (background: string, min = 4.5): TextOnColor => {
  const color = onColor(background);
  const whiteRatio = contrast(background, '#FFFFFF');
  const ratio = contrast(background, color);
  return { color, ratio, whiteRatio, auto: color !== '#FFFFFF', ok: ratio >= min };
};

export const PRIMARY_MIN = 4.5;
export const ACCENT_MIN = 4.5;

export interface ColorCheck {
  ok: boolean;
  ratio: number;
  suggestion: string;
}

export const checkPrimary = (hex: string): ColorCheck => {
  const ratio = contrast(hex, '#FFFFFF');
  return { ok: ratio >= PRIMARY_MIN, ratio, suggestion: darkenUntil(hex, '#FFFFFF', PRIMARY_MIN) };
};

export const checkAccent = (hex: string): ColorCheck => {
  const ratio = contrast(hex, onColor(hex));
  return { ok: ratio >= ACCENT_MIN, ratio, suggestion: darkenUntil(hex, '#FFFFFF', ACCENT_MIN) };
};

export const resolveColors = (branding: Partial<TenantBranding> | null | undefined, base: BrandColors = DEFAULT_BRAND): BrandColors => {
  const source = branding?.colors ?? branding;
  const pick = (key: 'primary' | 'accent' | 'menu') => (isHex(source?.[key]) ? source![key]! : null);
  const primary = pick('primary') ?? base.primary;
  const menu = pick('menu') ?? (pick('primary') ? primary : base.menu);
  const font = cleanFont(source?.font);
  return { primary, accent: pick('accent') ?? base.accent, menu, pair: source?.pair ?? menu.toUpperCase() === primary.toUpperCase(), ...(font && { font }) };
};

export const APART_MIN = 1.6;

export const tooSimilar = (colors: Pick<BrandColors, 'primary' | 'accent'>) => contrast(colors.primary, colors.accent) < APART_MIN;

export const inkOver = (background: string, dark: string): string =>
  [dark, '#FFFFFF', INK_DARK].find((ink) => contrast(background, ink) >= 4.5) ?? '#000000';

export const isCustom = (branding: Partial<TenantBranding> | null | undefined) =>
  isHex(branding?.primary) || isHex(branding?.accent) || isHex(branding?.menu);

const MENU_INK = '#90A1B9';

export const menuTokens = (menu: string) => {
  const active = mix(menu, '#FFFFFF', 0.1);
  const ground = contrast(active, '#FFFFFF') >= 4.5 || contrast(menu, '#FFFFFF') < 4.5 ? active : mix(menu, '#000000', 0.2);

  return { '--brand-menu': menu, '--brand-menu-ink': lightenUntil(MENU_INK, menu, 4.5), '--brand-menu-active': ground };
};

const ctaTokens = (solid: string, hover: string, on: string) => ({ '--brand-cta': solid, '--brand-cta-hover': hover, '--brand-cta-on': on });

const LIGHT_BG = '#E2E8F0';

const DARK_BG = '#08131F';

const DARK_CARD = '#0E1C2C';

const DEFAULT_LIGHT = {
  '--brand-solid': '#031B4E',
  '--brand-solid-hover': '#0A2C70',
  '--brand-ink': '#031B4E',
  '--brand-link': '#00647A',
  '--brand-accent-solid': '#00BDE0',
  '--brand-accent-hover': '#00A9C9',
  '--brand-soft': '#E3F7FC',
  '--brand-soft-tone': '#00BDE0',
  '--brand-soft-ink': '#005A6E',
  '--brand-solid-soft': '#00BDE0',
  ...menuTokens('#031B4E'),
  '--brand-on': '#FFFFFF',
  '--brand-accent-on': '#031B4E',
  ...ctaTokens('#00BDE0', '#00A9C9', '#031B4E'),
};

const DEFAULT_DARK = {
  '--brand-solid': '#2A4F9E',
  '--brand-solid-hover': '#345DB5',
  '--brand-ink': '#EAF2F9',
  '--brand-link': '#6FD9F0',
  '--brand-soft': '#00BDE026',
  '--brand-soft-tone': '#00BDE0',
  '--brand-soft-ink': '#A6E8F6',
  '--brand-dark-tint': '#00BDE01F',
  '--brand-dark-border': '#00BDE0',
  '--brand-on': '#FFFFFF',
  '--brand-solid-soft': '#A6E8F6',
  ...ctaTokens('#00BDE0', '#00A9C9', '#031B4E'),
};

export const softOn = (background: string, soft: string, min = 3): string => (contrast(soft, background) >= min ? soft : onColor(background));

export const sameColors = (a: BrandColors, b: BrandColors) =>
  a.primary.toUpperCase() === b.primary.toUpperCase() && a.accent.toUpperCase() === b.accent.toUpperCase() && a.menu.toUpperCase() === b.menu.toUpperCase();

const pairTokens = (chosen: string, accent: string) => {
  const primary = darkenUntil(chosen, '#FFFFFF', PRIMARY_MIN);
  const soft = mix(accent, '#FFFFFF', 0.92);
  const tone = lightenUntil(mix(accent, '#FFFFFF', 0.45), primary, 4.5);
  const darkSolid = lightenUntil(primary, DARK_BG, 2.2);

  return {
    light: {
      '--brand-solid': primary,
      '--brand-solid-hover': mix(primary, '#FFFFFF', 0.12),
      '--brand-ink': [LIGHT_BG, soft, tone].reduce((ink, ground) => darkenUntil(ink, ground, 4.5), primary),
      '--brand-link': darkenUntil(primary, LIGHT_BG, 4.5),
      '--brand-accent-solid': accent,
      '--brand-accent-hover': mix(accent, '#000000', 0.1),
      '--brand-soft': soft,
      '--brand-soft-tone': tone,
      '--brand-soft-ink': darkenUntil(primary, soft, 4.5),
      '--brand-solid-soft': softOn(primary, tone, 4.5),
      ...menuTokens(primary),
      '--brand-on': inkOver(primary, INK_DARK),
      '--brand-accent-on': inkOver(accent, primary),
      ...ctaTokens(accent, mix(accent, '#000000', 0.1), inkOver(accent, primary)),
    },
    dark: {
      '--brand-solid': darkSolid,
      '--brand-solid-hover': mix(darkSolid, '#FFFFFF', 0.12),
      '--brand-ink': mix(primary, '#FFFFFF', 0.88),
      '--brand-link': lightenUntil(accent, DARK_CARD, 4.6),
      '--brand-soft': `${mix(accent, '#FFFFFF', 0.2)}26`,
      '--brand-soft-tone': tone,
      '--brand-soft-ink': lightenUntil(accent, DARK_CARD, 7),
      '--brand-dark-tint': `${tone}1F`,
      '--brand-dark-border': lightenUntil(accent, DARK_BG, 3),
      '--brand-on': onColor(darkSolid),
      '--brand-solid-soft': softOn(darkSolid, tone, 4.5),
      ...ctaTokens(accent, mix(accent, '#000000', 0.1), inkOver(accent, primary)),
    },
    menuDark: mix(primary, '#000000', 0.25),
  };
};

export const tokens = (colors: BrandColors, force = false) => {
  const { primary, accent, menu } = colors;
  const darkSolid = lightenUntil(primary, DARK_BG, 2.2);

  if (sameColors(colors, DEFAULT_BRAND)) {
    return force ? { light: DEFAULT_LIGHT, dark: DEFAULT_DARK, menuDark: '#04143A' } : null;
  }

  if (colors.pair) return pairTokens(primary, accent);

  const soft = mix(accent, '#FFFFFF', 0.45);

  return {
    light: {
      '--brand-solid-soft': softOn(primary, soft),
      '--brand-solid': primary,
      '--brand-solid-hover': mix(primary, '#FFFFFF', 0.12),
      '--brand-ink': darkenUntil(primary, '#FFFFFF', 7),
      '--brand-link': darkenUntil(accent, '#F4F7FA', 5.2),
      '--brand-accent-solid': accent,
      '--brand-accent-hover': mix(accent, '#000000', 0.1),
      '--brand-soft': mix(accent, '#FFFFFF', 0.86),
      '--brand-soft-tone': soft,
      '--brand-soft-ink': darkenUntil(accent, '#FFFFFF', 6.5),
      ...menuTokens(menu),
      '--brand-on': onColor(primary),
      '--brand-accent-on': onColor(accent),
      ...ctaTokens(primary, mix(primary, '#FFFFFF', 0.12), onColor(primary)),
    },
    dark: {
      '--brand-solid-soft': softOn(darkSolid, soft),
      ...ctaTokens(darkSolid, mix(darkSolid, '#FFFFFF', 0.12), onColor(darkSolid)),
      '--brand-solid': darkSolid,
      '--brand-solid-hover': mix(darkSolid, '#FFFFFF', 0.12),
      '--brand-ink': mix(primary, '#FFFFFF', 0.86),
      '--brand-link': lightenUntil(accent, DARK_CARD, 4.6),
      '--brand-soft': `${mix(accent, '#FFFFFF', 0.2)}26`,
      '--brand-soft-tone': soft,
      '--brand-soft-ink': lightenUntil(accent, DARK_CARD, 7),
      '--brand-dark-tint': `${mix(accent, '#FFFFFF', 0.45)}1F`,
      '--brand-dark-border': lightenUntil(primary, DARK_BG, 3),
      '--brand-on': onColor(darkSolid),
    },
    menuDark: menu,
  };
};

export const previewStyle = (colors: BrandColors, dark: boolean): Record<string, string> => {
  const vars = tokens(colors, true)!;
  const font = cleanFont(colors.font);
  return { ...vars.light, ...(dark && vars.dark), ...(font && { '--font-sans': fontStack(font), fontFamily: 'var(--font-sans)' }) };
};

export const styleText = (vars: Record<string, string>) =>
  Object.entries(vars).map(([key, value]) => `${key}:${value}`).join(';');

export const initials = (name: string) =>
  name.split(/\s+/).filter((word) => word.length > 2 || /^[A-ZÁÉÍÓÚÑ]/.test(word)).slice(0, 3).map((word) => word[0]).join('').toUpperCase().slice(0, 4);

export interface LogoPalette {
  colors: BrandColors | null;
  found: string[];
  mono: boolean;
}

const hue = ([r, g, b]: Rgb) => {
  const max = Math.max(r, g, b);
  const min = Math.min(r, g, b);
  if (max === min) return 0;
  const d = max - min;
  const h = max === r ? ((g - b) / d) % 6 : max === g ? (b - r) / d + 2 : (r - g) / d + 4;
  return (h * 60 + 360) % 360;
};

const saturation = ([r, g, b]: Rgb) => {
  const max = Math.max(r, g, b) / 255;
  const min = Math.min(r, g, b) / 255;
  const l = (max + min) / 2;
  if (max === min) return 0;
  return l > 0.5 ? (max - min) / (2 - max - min) : (max - min) / (max + min);
};

export const paletteFromImage = (image: HTMLImageElement): LogoPalette => {
  const size = 64;
  const canvas = document.createElement('canvas');
  canvas.width = size;
  canvas.height = size;
  const context = canvas.getContext('2d', { willReadFrequently: true });
  if (!context) return { colors: null, found: [], mono: false };

  const scale = Math.min(size / image.naturalWidth, size / image.naturalHeight);
  const w = Math.max(1, Math.round(image.naturalWidth * scale));
  const h = Math.max(1, Math.round(image.naturalHeight * scale));
  context.drawImage(image, 0, 0, w, h);
  const data = context.getImageData(0, 0, w, h).data;

  const groups = new Map<number, { count: number; exact: Map<string, number>; samples: Map<string, Map<string, number>> }>();
  let total = 0;

  for (let i = 0; i < data.length; i += 4) {
    if (data[i + 3] < 200) continue;
    const rgb: Rgb = [data[i], data[i + 1], data[i + 2]];
    const max = Math.max(...rgb);
    const min = Math.min(...rgb);
    if (min > 235 || max < 25 || saturation(rgb) < 0.18) continue;

    const bucket = Math.round(hue(rgb) / 24) % 15;
    const key = toHex(rgb.map((v) => Math.round(v / 8) * 8) as Rgb);
    const group = groups.get(bucket) ?? { count: 0, exact: new Map(), samples: new Map() };
    group.count++;
    group.exact.set(key, (group.exact.get(key) ?? 0) + 1);
    const sample = group.samples.get(key) ?? new Map<string, number>();
    const exact = toHex(rgb);
    sample.set(exact, (sample.get(exact) ?? 0) + 1);
    group.samples.set(key, sample);
    groups.set(bucket, group);
    total++;
  }

  if (total === 0) return { colors: null, found: [], mono: false };

  const ranked = [...groups.entries()]
    .sort((a, b) => b[1].count - a[1].count)
    .map(([bucket, group]) => {
      const key = [...group.exact.entries()].sort((a, b) => b[1] - a[1])[0][0];
      const color = [...group.samples.get(key)!.entries()].sort((a, b) => b[1] - a[1])[0][0];
      return { bucket, share: group.count / total, color };
    });

  const main = ranked[0];
  const distance = (a: number, b: number) => Math.min(Math.abs(a - b), 15 - Math.abs(a - b));
  const second = ranked.slice(1).filter((r) => r.share >= 0.05).sort((a, b) => distance(b.bucket, main.bucket) - distance(a.bucket, main.bucket))[0];
  const mono = !second;
  const accentBase = second?.color ?? mix(main.color, '#FFFFFF', 0.35);

  return {
    found: ranked.slice(0, 4).map((r) => r.color),
    mono,
    colors: {
      primary: main.color,
      accent: accentBase,
      menu: mix(darkenUntil(main.color, '#FFFFFF', 12), '#000000', 0.35),
    },
  };
};

export const PRODUCT_NAME = 'CitasPro360';

export const PRODUCT_LOGO = {
  light: '/marca/citaspro360.png',
  dark: '/marca/citaspro360-oscuro.png',
  icon: '/marca/icono.png',
  iconDark: '/marca/icono-oscuro.png',
  share: '/marca/compartir.png',
};

export const shareImages = (productName: string) => (productName === PRODUCT_NAME ? [{ url: PRODUCT_LOGO.share, width: 1200, height: 630, alt: PRODUCT_NAME }] : undefined);

export const withProductLogo = <T extends { logo_url: string | null; logo_dark_url: string | null }>(brand: T, productName: string): T =>
  brand.logo_url || brand.logo_dark_url || productName !== PRODUCT_NAME ? brand : { ...brand, logo_url: PRODUCT_LOGO.light, logo_dark_url: PRODUCT_LOGO.dark };

export type Hsv = [number, number, number];

export const toHsv = (hex: string): Hsv => {
  const rgb = toRgb(hex);
  const max = Math.max(...rgb);
  return [hue(rgb), max === 0 ? 0 : (max - Math.min(...rgb)) / max, max / 255];
};

export const fromHsv = ([h, s, v]: Hsv): string => {
  const part = (n: number) => {
    const k = (n + h / 60) % 6;
    return 255 * (v - v * s * Math.max(0, Math.min(k, 4 - k, 1)));
  };
  return toHex([part(5), part(3), part(1)]);
};
