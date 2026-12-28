export const CHOSEN_PACKAGE_KEY = 'paquete_elegido';
const KEEP = 24 * 60 * 60 * 1000;
const UUID = /^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i;

export const packageId = (value: string | null | undefined): string | null => (value && UUID.test(value) ? value : null);

export function buyPackageLink(id: string, slug: string, signup: boolean): string {
  const params = new URLSearchParams({ ...(signup ? { registro: slug } : {}), paquete: id });
  return `/login?${params.toString()}`;
}

export function keepPackage(id: string): void {
  try {
    localStorage.setItem(CHOSEN_PACKAGE_KEY, JSON.stringify({ id, at: Date.now() }));
  } catch {}
}

export function takePackage(): string | null {
  try {
    const saved = JSON.parse(localStorage.getItem(CHOSEN_PACKAGE_KEY) ?? 'null') as { id?: string; at?: number } | null;
    localStorage.removeItem(CHOSEN_PACKAGE_KEY);
    return saved && Date.now() - (saved.at ?? 0) < KEEP ? packageId(saved.id) : null;
  } catch {
    return null;
  }
}
