import { api } from './axios';

const CHUNK_ERROR = /ChunkLoadError|Failed to load chunk|Loading (?:CSS )?chunk|Failed to fetch dynamically imported module|error loading dynamically imported module|Importing a module script failed/i;
const RELOAD_KEY = 'chunk_reload_at';
const RELOAD_COOLDOWN_MS = 15_000;

const sent = new Set<string>();
let budget = 10;

function errorParts(input: unknown): { name: string; message: string; stack: string | null } {
  if (input instanceof Error) {
    return { name: input.name, message: input.message, stack: input.stack ?? null };
  }
  if (input && typeof input === 'object') {
    const obj = input as { name?: unknown; message?: unknown; stack?: unknown };
    return {
      name: typeof obj.name === 'string' ? obj.name : '',
      message: typeof obj.message === 'string' ? obj.message : '',
      stack: typeof obj.stack === 'string' ? obj.stack : null,
    };
  }
  return { name: '', message: typeof input === 'string' ? input : '', stack: null };
}

export function isChunkLoadError(input: unknown): boolean {
  const { name, message } = errorParts(input);
  return name === 'ChunkLoadError' || CHUNK_ERROR.test(message);
}

export function recoverFromChunkError(input: unknown, reload: () => void = () => window.location.reload()): boolean {
  if (typeof window === 'undefined' || !isChunkLoadError(input)) return false;
  try {
    const last = Number(window.sessionStorage.getItem(RELOAD_KEY) || 0);
    if (last && Date.now() - last < RELOAD_COOLDOWN_MS) return false;
    window.sessionStorage.setItem(RELOAD_KEY, String(Date.now()));
  } catch {
    return false;
  }
  reload();
  return true;
}

export function reportError(input: unknown, extra: { file?: string; line?: number; kind?: string } = {}) {
  if (typeof window === 'undefined' || budget <= 0) return;
  if (isChunkLoadError(input)) return;
  const { name, message: raw, stack } = errorParts(input);
  const message = (raw || 'Error sin mensaje').slice(0, 2000);
  if (/ResizeObserver loop|Script error\.?$/i.test(message)) return;
  const key = `${message}|${extra.file ?? ''}|${extra.line ?? ''}`;
  if (sent.has(key)) return;
  sent.add(key);
  budget -= 1;
  api.post('/client-errors', {
    message,
    kind: extra.kind ?? (name || 'Error'),
    file: extra.file ?? null,
    line: extra.line ?? null,
    url: window.location.pathname + window.location.search,
    stack: stack?.slice(0, 5000) ?? null,
  }).catch(() => undefined);
}
