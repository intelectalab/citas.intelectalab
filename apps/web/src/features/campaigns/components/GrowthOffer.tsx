'use client';

import Link from 'next/link';
import { Cake, CalendarClock, CreditCard, Lock, MessageCircle, UserRoundCheck } from 'lucide-react';
import Badge from '@/app/components/common/Badge';
import { apiError } from '@/features/appointments/appointments';
import { money } from '@/features/sales/sales';
import { useLoad } from '@/hooks/useLoad';
import { useVocabulary } from '@/hooks/useVocabulary';
import { api } from '@/lib/axios';
import type { CampanasSchemas } from '@/types/panel';

type Offer = CampanasSchemas['GrowthOffer'];

export default function GrowthOffer({ module }: { module: 'marketing' | 'automations' }) {
  const vocab = useVocabulary();
  const { data } = useLoad<Offer>(() => api.get<Offer>('/growth/offer').then((res) => res.data), [], (err) => apiError(err, ''));
  const automations = module === 'automations';
  const client = vocab.client.toLowerCase();
  const clients = vocab.clients.toLowerCase();
  const price = data?.addon ? `${money(Number(data.addon.price), data.addon.currency)} al ${data.addon.yearly ? 'año' : 'mes'}` : '';

  const samples = automations
    ? [
      { icon: CalendarClock, title: `El ${client} no vuelve hace dos meses`, detail: 'Se le escribe solo. Si no responde en 3 días, recibe un segundo mensaje.' },
      { icon: Cake, title: 'Cumple años esta semana', detail: 'Recibe un saludo con un cupón que vence en 15 días.' },
      { icon: UserRoundCheck, title: 'Leyó y no reservó', detail: 'Tu equipo recibe una tarea para llamarle.' },
    ]
    : [
      { icon: UserRoundCheck, title: 'Trae de vuelta a quienes no vienen', detail: 'Eliges el grupo, escribes el mensaje y ves el costo antes de enviar.' },
      { icon: CalendarClock, title: 'Llena tus horas libres', detail: 'Invita a reservar en los días con menos citas.' },
      { icon: Cake, title: 'Saluda en su cumpleaños', detail: 'Con un cupón, si quieres.' },
    ];

  return (
    <div className="mx-auto max-w-4xl space-y-5 pb-10 pt-4 font-sans" data-growth-offer={module} data-screen-module-off={module}>
      <section className="space-y-5 rounded-3xl border border-slate-200/80 bg-white p-6 shadow-xs sm:p-8">
        <div className="space-y-2">
          <h1 className="text-2xl font-black tracking-tight text-brand-ink">{automations ? 'Automatizaciones' : 'Campañas'}</h1>
          <p className="text-sm text-slate-600">{automations ? 'Mensajes que salen solos cuando pasa algo, paso por paso.' : `Mensajes para un grupo de tus ${clients}, con el costo a la vista y los resultados persona por persona.`}</p>
          {data && data.count > 0 && <p className="text-lg font-bold text-brand-accent" data-inactive-count>{data.count === 1 ? `Tienes 1 ${client} que no vuelve` : `Tienes ${data.count} ${clients} que no vuelven`} hace {data.days} días o más.</p>}
        </div>

        <div className="space-y-3 rounded-2xl bg-slate-50 p-4">
          <Badge tone="bg-slate-100 text-slate-700">Muestra</Badge>
          <ul className="grid grid-cols-1 gap-3 sm:grid-cols-3">
            {samples.map(({ icon: Icon, title, detail }) => (
              <li key={title} className="rounded-2xl border border-slate-200 bg-white p-4">
                <Icon size={18} className="text-brand-accent" aria-hidden="true" />
                <span className="mt-2 block text-sm font-bold text-slate-800">{title}</span>
                <span className="mt-1 block text-xs text-slate-600">{detail}</span>
              </li>
            ))}
          </ul>
        </div>

        {data && (
          <div className="space-y-4 border-t border-slate-100 pt-5">
            {data.addon && <p className="text-sm text-slate-700"><span className="text-xl font-extrabold text-brand-ink" data-offer-price>{price}</span> por campañas y automatizaciones, además de tu plan.</p>}
            <p className="flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" data-meta-notice>
              <MessageCircle size={16} className="mt-0.5 shrink-0" aria-hidden="true" />
              Los mensajes de WhatsApp los cobra Meta aparte, en la tarjeta que registras con ellos. No están incluidos en este precio.
            </p>
            {data.manages ? (
              <Link href="/companies?tab=plan" data-action="add-growth" className="inline-flex items-center gap-2 rounded-xl bg-cta px-5 py-3 text-sm font-bold text-cta-on transition-colors hover:bg-cta-hover">
                <CreditCard size={16} aria-hidden="true" /> {data.addon ? `Sumar por ${price}` : 'Ver los planes que lo incluyen'}
              </Link>
            ) : (
              <p className="flex items-center gap-2 text-sm font-semibold text-slate-700" data-ask-manager><Lock size={16} aria-hidden="true" /> Pídeselo a quien administra tu cuenta.</p>
            )}
            <p className="text-xs text-slate-500">Los recordatorios y las confirmaciones de citas siguen funcionando sin esto.</p>
          </div>
        )}
      </section>
    </div>
  );
}
