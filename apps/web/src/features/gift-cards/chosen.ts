const KEY = 'regalar_gift_card';
const KEEP = 24 * 60 * 60 * 1000;

export const giftCardLink = (slug: string, signup: boolean): string => `/login?${new URLSearchParams({ ...(signup ? { registro: slug } : {}), regalar: '1' }).toString()}`;

export function keepGift(): void {
  try {
    localStorage.setItem(KEY, String(Date.now()));
  } catch {}
}

export function takeGift(): boolean {
  try {
    const at = Number(localStorage.getItem(KEY));
    localStorage.removeItem(KEY);
    return at > 0 && Date.now() - at < KEEP;
  } catch {
    return false;
  }
}
