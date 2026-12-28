export const DEMO_TOKEN_KEY = 'demo_panel_token';
export const DEMO_RUBRO_KEY = 'demo_panel_rubro';
export const DEMO_EXIT = '/demostracion?prueba=fin';

function read(store: () => Storage, key: string): string | null {
  if (typeof window === 'undefined') return null;
  try {
    return store().getItem(key);
  } catch {
    return null;
  }
}

export const demoToken = () => read(() => sessionStorage, DEMO_TOKEN_KEY);

export const demoRubro = () => read(() => sessionStorage, DEMO_RUBRO_KEY);

export const authToken = () => demoToken() ?? read(() => localStorage, 'auth_token');

export function startDemo(token: string, rubro: string): boolean {
  try {
    sessionStorage.setItem(DEMO_TOKEN_KEY, token);
    sessionStorage.setItem(DEMO_RUBRO_KEY, rubro);
    return true;
  } catch {
    return false;
  }
}

export function endDemo(): void {
  try {
    sessionStorage.removeItem(DEMO_TOKEN_KEY);
    sessionStorage.removeItem(DEMO_RUBRO_KEY);
    sessionStorage.removeItem('demo_branch_focus');
  } catch {}
}
