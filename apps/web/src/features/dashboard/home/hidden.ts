export const HIDE_DAYS = 7;

const keyOf = (userId?: string | number | null) => `home.hidden.${userId ?? 'anon'}`;

const read = (userId?: string | number | null): Record<string, number> => {
  try {
    const saved: unknown = JSON.parse(window.localStorage.getItem(keyOf(userId)) ?? '{}');
    return saved && typeof saved === 'object' ? (saved as Record<string, number>) : {};
  } catch {
    return {};
  }
};

const OFFER = 'growth_offer';
const DAY = 86400000;
const offerKey = (userId?: string | number | null) => `home.offer.${userId ?? 'anon'}`;

const offerResting = (userId?: string | number | null): boolean => {
  try {
    const seen = Number(window.localStorage.getItem(offerKey(userId)) ?? 0);
    const now = Date.now();
    return seen > 0 && now - seen < HIDE_DAYS * DAY && new Date(seen).toDateString() !== new Date(now).toDateString();
  } catch {
    return false;
  }
};

export const markOfferSeen = (userId?: string | number | null) => {
  try {
    const seen = Number(window.localStorage.getItem(offerKey(userId)) ?? 0);
    if (Date.now() - seen >= HIDE_DAYS * DAY) window.localStorage.setItem(offerKey(userId), String(Date.now()));
  } catch {}
};

export const hiddenOpportunities = (userId?: string | number | null): string[] => {
  const since = Date.now() - HIDE_DAYS * DAY;
  const hidden = Object.entries(read(userId)).filter(([, at]) => at > since).map(([key]) => key);
  return offerResting(userId) ? [...new Set([...hidden, OFFER])] : hidden;
};

export const hideOpportunity = (userId: string | number | null | undefined, key: string): string[] => {
  const saved = { ...read(userId), [key]: Date.now() };
  try {
    window.localStorage.setItem(keyOf(userId), JSON.stringify(saved));
  } catch {}
  return [...new Set([...hiddenOpportunities(userId), key])];
};
