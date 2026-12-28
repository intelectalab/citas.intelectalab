'use client';

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { useAuth } from '@/hooks/useAuth';
import { usePlatform } from '@/hooks/usePlatform';
import { DEMO_EXIT, demoRubro, endDemo } from '@/lib/session';

const left = (until: string) => Math.max(0, Math.ceil((new Date(until).getTime() - Date.now()) / 60_000));

export default function DemoBanner() {
  const { user, logout } = useAuth();
  const { platform } = usePlatform();
  const until = user?.demo?.expires_at ?? null;
  const [minutes, setMinutes] = useState<number | null>(null);

  useEffect(() => {
    if (!until) return;
    const tick = () => {
      const now = left(until);
      setMinutes(now);
      if (now > 0) return;
      endDemo();
      window.location.assign(DEMO_EXIT);
    };
    tick();
    const timer = window.setInterval(tick, 5_000);
    return () => window.clearInterval(timer);
  }, [until]);

  if (!until) return null;
  const rubro = demoRubro();

  return (
    <div className="bg-amber-400 text-on-warn px-3 sm:px-6 py-2 flex flex-wrap items-center gap-x-4 gap-y-2 text-xs font-semibold" data-demo-banner>
      <p className="flex-1 min-w-52"><strong>Negocio de ejemplo.</strong> Prueba lo que quieras: nada se envía ni se cobra, y todo se borra al terminar.{minutes !== null && minutes > 0 && <span data-demo-left> {minutes === 1 ? 'Queda 1 minuto.' : `Quedan ${minutes} minutos.`}</span>}</p>
      <div className="flex gap-2">
        {platform.allow_tenant_signup && <Link href={rubro ? `/register?rubro=${encodeURIComponent(rubro)}` : '/register'} onClick={endDemo} className="px-3 py-1.5 rounded-lg bg-brand text-white font-bold hover:bg-brand-hover">Crear mi cuenta</Link>}
        <button type="button" onClick={() => void logout()} className="px-3 py-1.5 rounded-lg border border-current font-bold cursor-pointer">Salir</button>
      </div>
    </div>
  );
}
