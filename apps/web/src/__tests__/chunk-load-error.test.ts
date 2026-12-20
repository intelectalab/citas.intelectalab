import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const { post } = vi.hoisted(() => ({ post: vi.fn(() => Promise.resolve({ data: {} })) }));
vi.mock('@/lib/axios', () => ({ api: { post } }));

import { isChunkLoadError, recoverFromChunkError, reportError } from '@/lib/reportError';

describe('Recuperación y filtrado de ChunkLoadError', () => {
  beforeEach(() => {
    window.sessionStorage.clear();
    post.mockClear();
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2026-12-19T19:00:00Z'));
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  it('detecta errores de carga de chunks de Turbopack, Webpack y navegadores', () => {
    const turbopack = new Error('Failed to load chunk /_next/static/chunks/3r2mp4z0fmuc7.js from module 964893');
    turbopack.name = 'ChunkLoadError';

    expect(isChunkLoadError(turbopack)).toBe(true);
    expect(isChunkLoadError(new Error('Failed to load chunk /_next/static/chunks/abc.js from module 1'))).toBe(true);
    expect(isChunkLoadError(new Error('Loading chunk 42 failed.'))).toBe(true);
    expect(isChunkLoadError(new Error('Loading CSS chunk 7 failed.'))).toBe(true);
    expect(isChunkLoadError(new TypeError('Failed to fetch dynamically imported module: https://citaspro360.com/x.js'))).toBe(true);
    expect(isChunkLoadError('Importing a module script failed.')).toBe(true);
    expect(isChunkLoadError(new TypeError("Cannot read properties of undefined (reading 'id')"))).toBe(false);
  });

  it('recarga una sola vez ante ChunkLoadError y evita bucles infinitos', () => {
    const reload = vi.fn();
    const err = new Error('Failed to load chunk /_next/static/chunks/3r2mp4z0fmuc7.js from module 964893');
    err.name = 'ChunkLoadError';

    expect(recoverFromChunkError(err, reload)).toBe(true);
    expect(reload).toHaveBeenCalledTimes(1);

    // Un segundo intento dentro de la ventana de espera no vuelve a recargar
    expect(recoverFromChunkError(err, reload)).toBe(false);
    expect(reload).toHaveBeenCalledTimes(1);

    // Pasada la ventana de espera, vuelve a permitir recuperarse ante otro despliegue
    vi.advanceTimersByTime(16_000);
    expect(recoverFromChunkError(err, reload)).toBe(true);
    expect(reload).toHaveBeenCalledTimes(2);
  });

  it('no recarga ni filtra errores reales de la aplicación', () => {
    const reload = vi.fn();
    const real = new TypeError('Fallo real en la pantalla');

    expect(recoverFromChunkError(real, reload)).toBe(false);
    expect(reload).not.toHaveBeenCalled();

    reportError(real);
    expect(post).toHaveBeenCalledTimes(1);
    expect(post).toHaveBeenCalledWith('/client-errors', expect.objectContaining({
      message: 'Fallo real en la pantalla',
      kind: 'TypeError',
    }));
  });

  it('no envía ChunkLoadError de Turbopack a la consola de errores', () => {
    const err = new Error('Failed to load chunk /_next/static/chunks/3r2mp4z0fmuc7.js from module 964893');
    err.name = 'ChunkLoadError';

    reportError(err);
    expect(post).not.toHaveBeenCalled();
  });
});
