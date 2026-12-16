export function whenIdle(run: () => void): () => void {
  const idle = 'requestIdleCallback' in window;
  let id = 0;
  const start = () => {
    id = idle ? window.requestIdleCallback(run, { timeout: 2500 }) : window.setTimeout(run, 600);
  };
  if (document.readyState === 'complete') start();
  else window.addEventListener('load', start, { once: true });
  return () => {
    window.removeEventListener('load', start);
    if (idle) window.cancelIdleCallback(id);
    else window.clearTimeout(id);
  };
}
