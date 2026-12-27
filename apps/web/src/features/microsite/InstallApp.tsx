'use client';

import { useEffect, useState } from 'react';
import { Share, Smartphone } from 'lucide-react';
import type { BusinessApp } from './types';

type InstallEvent = Event & { prompt: () => Promise<unknown>; userChoice: Promise<{ outcome: string }> };

const installed = () => window.matchMedia('(display-mode: standalone)').matches || (navigator as Navigator & { standalone?: boolean }).standalone === true;
const isApple = () => /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

export default function InstallApp({ app, card = false }: { app: BusinessApp | null | undefined; card?: boolean }) {
  const [event, setEvent] = useState<InstallEvent | null>(null);
  const [apple, setApple] = useState(false);
  const [open, setOpen] = useState(false);

  useEffect(() => {
    if (!app || installed()) return;
    setApple(isApple());
    const ready = (e: Event) => { e.preventDefault(); setEvent(e as InstallEvent); };
    const done = () => { setEvent(null); setApple(false); };
    window.addEventListener('beforeinstallprompt', ready);
    window.addEventListener('appinstalled', done);
    return () => { window.removeEventListener('beforeinstallprompt', ready); window.removeEventListener('appinstalled', done); };
  }, [app]);

  if (!app || (!event && !apple)) return null;

  const install = async () => {
    if (!event) { setOpen((value) => !value); return; }
    await event.prompt();
    const choice = await event.userChoice;
    if (choice.outcome === 'accepted') setEvent(null);
  };

  return (
    <section className={'@container ' + (card ? 'rounded-3xl bg-brand p-5 text-white sm:p-6' : 'bg-brand text-white')} data-install-app>
      <div className={`flex flex-col gap-4 @3xl:flex-row @3xl:items-center @3xl:justify-between ${card ? '' : 'mx-auto max-w-6xl px-5 py-10'}`}>
        <div>
          <h2 className="text-lg font-black">Lleva {app.name} en tu celular</h2>
          <p className="mt-0.5 text-sm">La próxima vez reservas desde el ícono.</p>
          {open && (
            <ol className="mt-3 space-y-1 text-sm" data-install-steps>
              <li className="flex items-center gap-1.5">1. Toca <Share size={15} aria-hidden="true" /> <b>Compartir</b> en tu navegador.</li>
              <li>2. Elige <b>Agregar a inicio</b>.</li>
            </ol>
          )}
        </div>
        <button type="button" onClick={install} aria-expanded={event ? undefined : open} className="inline-flex shrink-0 cursor-pointer items-center justify-center gap-2 rounded-xl bg-cta px-5 py-3 text-sm font-bold text-cta-on hover:bg-cta-hover">
          <Smartphone size={16} /> {event ? 'Instalar' : 'Ver cómo'}
        </button>
      </div>
    </section>
  );
}
