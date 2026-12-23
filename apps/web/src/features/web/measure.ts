export const CONSENT_KEY = 'cookie_consent';

export const PLAN_MEASURED = 'plan_measured';

export type Consent = 'all' | 'necessary' | null;

export type SiteAnalytics = { ga4_id: string | null; meta_pixel_id: string | null };

export type SiteEvent = 'view_pricing' | 'start_signup' | 'sign_up' | 'chat_lead' | 'purchase';

export type SiteEventData = Partial<{ plan: string; business_type: string; billing_cycle: string; transaction_id: string; value: number; currency: string }>;

type Win = Window & {
  __ga4Loaded?: string;
  __pixelLoaded?: string;
  dataLayer?: unknown[];
  gtag?: (...args: unknown[]) => void;
  fbq?: any;
  _fbq?: unknown;
};

const META: Record<SiteEvent, string> = { view_pricing: 'ViewContent', start_signup: 'InitiateCheckout', sign_up: 'CompleteRegistration', chat_lead: 'Lead', purchase: 'Purchase' };
const ALLOWED = ['plan', 'business_type', 'billing_cycle', 'transaction_id', 'value', 'currency'] as const;
const WAIT = 1000;

const win = () => window as unknown as Win;

export function readConsent(): Consent {
  try {
    const value = localStorage.getItem(CONSENT_KEY);
    return value === 'all' || value === 'necessary' ? value : null;
  } catch {
    return null;
  }
}

export const trackersLoaded = () => Boolean(win().__ga4Loaded || win().__pixelLoaded);

export function loadAnalytics({ ga4_id: ga4, meta_pixel_id: pixel }: SiteAnalytics, pageView = true) {
  if (readConsent() !== 'all') return;
  const w = win();
  if (ga4 && !w.__ga4Loaded) {
    w.__ga4Loaded = ga4;
    const script = document.createElement('script');
    script.async = true;
    script.src = `https://www.googletagmanager.com/gtag/js?id=${encodeURIComponent(ga4)}`;
    script.dataset.analytics = 'ga4';
    document.head.appendChild(script);
    w.dataLayer = w.dataLayer || [];
    w.gtag = w.gtag || function gtag() { w.dataLayer?.push(arguments); };
    w.gtag('js', new Date());
    w.gtag('config', ga4, pageView ? {} : { send_page_view: false });
  }
  if (pixel && !w.__pixelLoaded) {
    w.__pixelLoaded = pixel;
    const fbq: any = function (...args: unknown[]) { fbq.callMethod ? fbq.callMethod(...args) : fbq.queue.push(args); };
    fbq.queue = [];
    fbq.loaded = true;
    fbq.version = '2.0';
    w.fbq = w.fbq || fbq;
    w._fbq = w._fbq || fbq;
    const script = document.createElement('script');
    script.async = true;
    script.src = 'https://connect.facebook.net/en_US/fbevents.js';
    script.dataset.analytics = 'meta';
    document.head.appendChild(script);
    w.fbq('set', 'autoConfig', false, pixel);
    w.fbq('init', pixel);
    if (pageView) w.fbq('trackSingle', pixel, 'PageView');
  }
}

export function measure(event: SiteEvent, data: SiteEventData = {}): Promise<void> {
  const w = win();
  if (readConsent() !== 'all' || !trackersLoaded()) return Promise.resolve();

  const clean = Object.fromEntries(ALLOWED.filter((key) => data[key] !== undefined && data[key] !== '').map((key) => [key, data[key]]));
  const { plan, transaction_id: id, value, currency } = data;

  if (w.__pixelLoaded && w.fbq) {
    w.fbq('trackSingle', w.__pixelLoaded, META[event], { ...(plan ? { content_name: plan } : {}), ...(value !== undefined ? { value, currency } : {}) }, ...(id ? [{ eventID: id }] : []));
  }
  if (!w.__ga4Loaded || !w.gtag) return Promise.resolve();

  return new Promise((resolve) => {
    const timer = setTimeout(resolve, WAIT);
    w.gtag?.('event', event, {
      ...clean,
      ...(event === 'purchase' && plan ? { items: [{ item_id: plan, item_name: plan, price: value, quantity: 1 }] } : {}),
      send_to: w.__ga4Loaded,
      event_callback: () => { clearTimeout(timer); resolve(); },
    });
  });
}

export function enterPanel(path: string, push: (path: string) => void) {
  if (trackersLoaded()) window.location.assign(path);
  else push(path);
}
