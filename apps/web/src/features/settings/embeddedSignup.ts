import type { CanalesSchemas } from '@/types/panel';

export type SignupSession = CanalesSchemas['WhatsAppSignup'];

export type SignupMessage =
  | { kind: 'done'; waba_id: string; phone_number_id: string | null }
  | { kind: 'cancel' }
  | { kind: 'error'; message: string };

type LoginAnswer = { authResponse?: { code?: string } | null };

type FacebookSdk = {
  init: (options: Record<string, unknown>) => void;
  login: (done: (answer: LoginAnswer) => void, options: Record<string, unknown>) => void;
};

declare global {
  interface Window {
    FB?: FacebookSdk;
  }
}

export const SDK_URL = 'https://connect.facebook.net/en_US/sdk.js';

export const CLOSED = 'Cerraste la ventana de Meta antes de terminar. No cambió nada: puedes intentarlo otra vez.';

const DATA_WAIT = 8000;

export function fromFacebook(origin: string): boolean {
  try {
    const url = new URL(origin);
    return url.protocol === 'https:' && (url.hostname === 'facebook.com' || url.hostname.endsWith('.facebook.com'));
  } catch {
    return false;
  }
}

const text = (value: unknown) => (typeof value === 'string' || typeof value === 'number' ? String(value) : '');
const first = (value: unknown) => (Array.isArray(value) ? text(value[0]) : '');

export function readSignupMessage(origin: string, raw: unknown): SignupMessage | null {
  if (!fromFacebook(origin)) return null;
  let message: { type?: string; event?: string; data?: Record<string, unknown> } | null;
  try {
    message = typeof raw === 'string' ? JSON.parse(raw) : (raw as typeof message);
  } catch {
    return null;
  }
  if (message?.type !== 'WA_EMBEDDED_SIGNUP') return null;
  const data = message.data ?? {};
  if (message.event === 'CANCEL') return data.error_message ? { kind: 'error', message: 'Meta no pudo terminar la conexión. Vuelve a intentarlo en unos minutos.' } : { kind: 'cancel' };
  if (message.event === 'ERROR') return { kind: 'error', message: 'Meta no pudo terminar la conexión. Vuelve a intentarlo en unos minutos.' };
  if (!message.event?.startsWith('FINISH')) return null;
  const waba = text(data.waba_id) || first(data.waba_ids) || first(data.messaging_account_ids);
  return waba ? { kind: 'done', waba_id: waba, phone_number_id: text(data.phone_number_id) || null } : { kind: 'error', message: 'Meta no dijo qué cuenta elegiste. Vuelve a conectar y termina todos los pasos.' };
}

export function loadFacebook(session: SignupSession): Promise<FacebookSdk> {
  const start = (sdk: FacebookSdk) => {
    sdk.init({ appId: session.app_id, autoLogAppEvents: true, xfbml: false, version: session.graph_version });
    return sdk;
  };
  if (window.FB) return Promise.resolve(start(window.FB));
  return new Promise((resolve, reject) => {
    const fail = () => reject(new Error('No se pudo abrir la ventana de Meta. Revisa tu conexión y si tienes un bloqueador de anuncios.'));
    const script = document.createElement('script');
    script.src = SDK_URL;
    script.async = true;
    script.crossOrigin = 'anonymous';
    script.onload = () => (window.FB ? resolve(start(window.FB)) : fail());
    script.onerror = () => {
      script.remove();
      fail();
    };
    document.body.appendChild(script);
  });
}

export function openSignup(sdk: FacebookSdk, session: SignupSession): Promise<{ code: string; waba_id: string; phone_number_id: string | null }> {
  return new Promise((resolve, reject) => {
    let code = '';
    let chosen: { waba_id: string; phone_number_id: string | null } | null = null;
    let timer: ReturnType<typeof setTimeout> | undefined;

    const end = (finish: () => void) => {
      clearTimeout(timer);
      window.removeEventListener('message', listen);
      finish();
    };
    const check = () => {
      if (code && chosen) {
        const answer = { code, ...chosen };
        end(() => resolve(answer));
      }
    };
    const listen = (event: MessageEvent) => {
      const message = readSignupMessage(event.origin, event.data);
      if (!message) return;
      if (message.kind === 'cancel') end(() => reject(new Error(CLOSED)));
      else if (message.kind === 'error') end(() => reject(new Error(message.message)));
      else {
        chosen = { waba_id: message.waba_id, phone_number_id: message.phone_number_id };
        check();
      }
    };

    window.addEventListener('message', listen);
    sdk.login((answer) => {
      code = answer.authResponse?.code ?? '';
      if (!code) {
        end(() => reject(new Error(CLOSED)));
        return;
      }
      check();
      if (!chosen) timer = setTimeout(() => end(() => reject(new Error('Meta no dijo qué número elegiste. Vuelve a conectar y termina todos los pasos.'))), DATA_WAIT);
    }, {
      config_id: session.config_id,
      response_type: 'code',
      override_default_response_type: true,
      extras: { version: session.version, ...(session.coexistence ? {} : { features: [{ name: 'whatsapp_business_app_onboarding', enabled: false }] }) },
    });
  });
}
