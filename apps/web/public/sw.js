const CACHE = 'sin-conexion-1';
const PAGE = '/sin-conexion.html';
const FILES = [PAGE, '/sin-conexion.js'];
const OUTSIDE = /^\/(api|reservar|negocio|buscar|portal|cita|encuesta|enlace|kiosko|pay|plan-pago|print|promociones|reclamaciones|blog|rubros|precios|legal|demostracion|vista-previa|medicion|marca)(\/|$)/;

self.addEventListener('install', (event) => {
  event.waitUntil(caches.open(CACHE).then((cache) => cache.addAll(FILES)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
  event.waitUntil(caches.keys()
    .then((names) => Promise.all(names.filter((name) => name.startsWith('sin-conexion-') && name !== CACHE).map((name) => caches.delete(name))))
    .then(() => self.clients.claim()));
});

self.addEventListener('fetch', (event) => {
  const url = new URL(event.request.url);
  if (event.request.method !== 'GET' || url.origin !== self.location.origin) return;
  if (url.pathname === '/sin-conexion.js') {
    event.respondWith(fetch(event.request).catch(() => caches.match('/sin-conexion.js')));
    return;
  }
  if (event.request.mode !== 'navigate' || url.pathname === '/' || OUTSIDE.test(url.pathname)) return;
  event.respondWith(fetch(event.request).catch(() => caches.match(PAGE)));
});

function inside(link) {
  if (typeof link !== 'string' || !link.startsWith('/') || link.startsWith('//') || link.includes('\\')) return '/notifications';
  const url = new URL(link, self.location.origin);
  return url.origin === self.location.origin ? url.pathname + url.search + url.hash : '/notifications';
}

self.addEventListener('push', (event) => {
  let data = {};
  try {
    data = event.data ? event.data.json() : {};
  } catch {}
  event.waitUntil(self.registration.showNotification(data.title || 'Tienes un aviso', {
    body: data.body || '',
    icon: '/marca/app-192.png',
    badge: '/marca/app-192.png',
    lang: 'es',
    data: { link: inside(data.link) },
  }));
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const link = inside(event.notification.data && event.notification.data.link);
  event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((windows) => {
    const open = windows.find((client) => !OUTSIDE.test(new URL(client.url).pathname));
    if (!open) return self.clients.openWindow(link);
    return open.focus().then((client) => client.navigate(link)).catch(() => self.clients.openWindow(link));
  }));
});
