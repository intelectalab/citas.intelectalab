import { api } from '@/lib/axios';

export const isInstalled = () => typeof window !== 'undefined' && ((window.matchMedia?.('(display-mode: standalone)').matches ?? false) || (navigator as Navigator & { standalone?: boolean }).standalone === true);

export const isApple = () => /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

export const pushSupported = () => typeof window !== 'undefined' && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;

export async function registerWorker(): Promise<ServiceWorkerRegistration | null> {
  if (typeof navigator === 'undefined' || !('serviceWorker' in navigator)) return null;
  return navigator.serviceWorker.register('/sw.js', { scope: '/', updateViaCache: 'none' }).catch(() => null);
}

export async function currentSubscription(): Promise<PushSubscription | null> {
  if (!pushSupported()) return null;
  const registration = await navigator.serviceWorker.getRegistration('/').catch(() => undefined);
  return (await registration?.pushManager.getSubscription().catch(() => null)) ?? null;
}

export function deviceName(agent = navigator.userAgent): string {
  const system = /iphone/i.test(agent) ? 'iPhone' : /ipad/i.test(agent) ? 'iPad' : /android/i.test(agent) ? 'Android' : /windows/i.test(agent) ? 'Windows' : /mac os/i.test(agent) ? 'Mac' : 'Dispositivo';
  const browser = /edg\//i.test(agent) ? 'Edge' : /opr\//i.test(agent) ? 'Opera' : /firefox|fxios/i.test(agent) ? 'Firefox' : /chrome|crios/i.test(agent) ? 'Chrome' : /safari/i.test(agent) ? 'Safari' : '';
  return browser ? `${system} · ${browser}` : system;
}

const keyBytes = (key: string) => Uint8Array.from(atob(key.replace(/-/g, '+').replace(/_/g, '/')), (char) => char.charCodeAt(0));

const sameKey = (subscription: PushSubscription, key: Uint8Array) => {
  const used = subscription.options.applicationServerKey;
  return !used || new Uint8Array(used).every((byte, index) => byte === key[index]);
};

export async function turnOnPush(publicKey: string): Promise<string> {
  if ((await Notification.requestPermission()) !== 'granted') throw new Error('Tu navegador tiene bloqueados los avisos de esta página. Permítelos en sus ajustes y vuelve a intentarlo.');
  if (!(await registerWorker())) throw new Error('No se pudo preparar este dispositivo. Recarga la página e inténtalo otra vez.');
  const { pushManager } = await navigator.serviceWorker.ready;
  const key = keyBytes(publicKey);
  let subscription = await pushManager.getSubscription();
  if (subscription && !sameKey(subscription, key)) {
    await subscription.unsubscribe();
    subscription = null;
  }
  subscription ??= await pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key });
  const { endpoint, keys } = subscription.toJSON();
  try {
    return (await api.post<{ message: string }>('/push', { endpoint, keys, device: deviceName() })).data.message;
  } catch (error) {
    await subscription.unsubscribe().catch(() => false);
    throw error;
  }
}

export async function turnOffPush(): Promise<string> {
  const subscription = await currentSubscription();
  if (!subscription) return 'Este dispositivo ya no recibe avisos.';
  const { data } = await api.delete<{ message: string }>('/push', { data: { endpoint: subscription.endpoint } });
  await subscription.unsubscribe().catch(() => false);
  return data.message;
}

export async function leavePush(): Promise<string | null> {
  try {
    const wait = new Promise<null>((resolve) => setTimeout(() => resolve(null), 1500));
    const leave = currentSubscription().then(async (subscription) => {
      if (!subscription) return null;
      await subscription.unsubscribe().catch(() => false);
      return subscription.endpoint;
    });
    return await Promise.race([leave, wait]);
  } catch {
    return null;
  }
}
