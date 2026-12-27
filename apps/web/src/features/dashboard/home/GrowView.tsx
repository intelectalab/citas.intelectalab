'use client';

import Link from 'next/link';
import type { LucideIcon } from 'lucide-react';
import { Cake, Clock, Sparkles, MessageSquareHeart, Store, Users, X } from 'lucide-react';
import { formatMoney } from '@/lib/currency';
import { useVocabulary } from '@/hooks/useVocabulary';
import { ctaClass, linkClass, outlineClass, Panel, plural, type HomeGrowth } from './shared';

type Opportunity = HomeGrowth['opportunities'][number];

const costText = (item: Opportunity): string => {
  if (item.offer) return `${item.offer.name}: ${formatMoney(item.offer.price, item.offer.currency)} al ${item.offer.yearly ? 'año' : 'mes'}. Los mensajes de WhatsApp los cobra Meta aparte.`;
  if (item.channel === null) return 'Sin costo';
  if (item.cost === null) return 'Verás el costo antes de enviar';
  const amount = formatMoney(item.cost, item.cost_currency);
  return item.channel === 'whatsapp' ? `Costo aproximado ${amount}, lo cobra Meta` : `Costo aproximado ${amount}, sale de tu saldo`;
};

export default function GrowView({ data, hidden, onHide }: { data: HomeGrowth; hidden: string[]; onHide: (key: string) => void }) {
  const vocab = useVocabulary();
  const clients = vocab.clients.toLowerCase();
  const client = vocab.client.toLowerCase();
  const looks: Record<Opportunity['key'], { icon: LucideIcon; line: string; box: string; title: (item: Opportunity) => string; detail: string; action: string }> = {
    inactive: { icon: Users, line: 'border-l-coral-brand', box: 'bg-rose-50 text-rose-700', title: (i) => `${i.count === 1 ? `1 ${client} no vuelve` : `${i.count} ${clients} no vuelven`} hace ${i.days} días`, detail: 'Un mensaje a tiempo ayuda a que reserven otra vez.', action: 'Escribirles' },
    free_hours: { icon: Clock, line: 'border-l-amber-brand', box: 'bg-amber-50 text-amber-700', title: (i) => `${plural(i.count, 'hora libre', 'horas libres')} mañana`, detail: 'Un precio especial en horas vacías ayuda a llenarlas.', action: 'Ofrecer un descuento' },
    birthday_month: { icon: Cake, line: 'border-l-violet-brand', box: 'bg-violet-50 text-violet-600', title: (i) => `${i.count === 1 ? `1 ${client} cumple` : `${i.count} ${clients} cumplen`} años este mes`, detail: 'Salúdalos y dales un motivo para venir.', action: 'Saludarlos' },
    comments: { icon: MessageSquareHeart, line: 'border-l-green-brand', box: 'bg-emerald-50 text-emerald-700', title: (i) => `${plural(i.count, 'comentario', 'comentarios')} sin responder`, detail: 'Responder da confianza a quien está por reservar.', action: 'Responder' },
    growth_offer: { icon: Sparkles, line: 'border-l-brand', box: 'bg-brand-tint text-brand-soft-ink', title: (i) => i.count === 1 ? `Tienes 1 ${client} que no vuelve` : `Tienes ${i.count} ${clients} que no vuelven`, detail: 'Con campañas y automatizaciones puedes escribirles y traerlos de vuelta.', action: 'Ver cómo sumarlo' },
  };
  const shown = data.opportunities.filter((item) => !hidden.includes(item.key));
  const total = data.sources.reduce((sum, item) => sum + item.count, 0);
  const top = data.sources[0]?.count ?? 0;

  return (
    <div className="grid grid-cols-1 lg:grid-cols-3 gap-5 items-start">
      <div className="lg:col-span-2 space-y-3 min-w-0" data-opportunities>
        {shown.length === 0 && (
          <Panel title="Todo aprovechado por ahora" card="no-opportunities">
            <p className="text-sm text-slate-600">Cuando haya {clients} por recuperar, cumpleaños u horas libres, lo verás aquí con lo que puedes hacer.</p>
          </Panel>
        )}
        {shown.map((item, index) => {
          const look = looks[item.key];
          const Icon = look.icon;
          return (
            <article key={item.key} data-opportunity={item.key} className={`bg-white rounded-3xl border border-slate-200 border-l-4 ${look.line} p-4 sm:p-5 flex flex-col sm:flex-row sm:items-center gap-4`}>
              <span className={`w-11 h-11 rounded-lg hidden sm:flex items-center justify-center shrink-0 ${look.box}`}><Icon className="w-5 h-5" aria-hidden="true" /></span>
              <div className="flex-1 min-w-0">
                <h2 className="text-base font-bold text-brand-ink">{look.title(item)}</h2>
                <p className="text-sm text-slate-600">{look.detail}</p>
              </div>
              <div className="flex flex-col sm:items-end gap-1.5 sm:max-w-56">
                <div className="flex items-center gap-1.5">
                  <Link href={item.href} className={`${index === 0 ? ctaClass : outlineClass} flex-1 sm:flex-none`}>{look.action}</Link>
                  <button type="button" data-hide={item.key} onClick={() => onHide(item.key)} aria-label={`Ocultar por 7 días: ${look.title(item)}`} title="Ocultar por 7 días" className="p-2 rounded-lg text-slate-500 hover:bg-slate-100 hover:text-brand-ink cursor-pointer"><X className="w-4 h-4" /></button>
                </div>
                <p className="text-xs text-slate-600 sm:text-right" data-cost>{costText(item)}</p>
              </div>
            </article>
          );
        })}
      </div>

      <div className="space-y-5 min-w-0">
        {data.sources.length > 0 && (
          <Panel title="De dónde llegan tus citas" card="sources">
            <ul className="space-y-3">
              {data.sources.map((source, index) => {
                const percent = Math.round((source.count * 100) / total);
                return (
                  <li key={source.key} data-source={source.key} title={plural(source.count, 'cita', 'citas')}>
                    <div className="flex items-baseline justify-between gap-3 text-sm mb-1">
                      <span className="text-slate-700 truncate">{source.label}</span>
                      <span className="font-bold text-brand-ink tabular-nums">{percent}%</span>
                    </div>
                    <div className="h-2.5 rounded-sm bg-slate-100">
                      <div className={`h-full rounded-r ${index === 0 ? 'bg-cta' : 'bg-slate-400'}`} style={{ width: `${Math.max(2, (source.count * 100) / top)}%` }} />
                    </div>
                  </li>
                );
              })}
            </ul>
            <p className="text-xs text-slate-500 mt-4">De los últimos 30 días, {plural(total, 'cita', 'citas')}.</p>
          </Panel>
        )}

        {data.site && (
          <Panel title="Tu micrositio" card="site">
            {data.site.photo
              // eslint-disable-next-line @next/next/no-img-element
              ? <img src={data.site.photo.url} srcSet={data.site.photo.srcset ?? undefined} sizes="(min-width: 1024px) 380px, 100vw" alt="" loading="lazy" className="w-full h-36 rounded-2xl object-cover" style={{ objectPosition: `${data.site.photo.focus_x}% ${data.site.photo.focus_y}%` }} />
              : <div className="w-full h-24 rounded-2xl bg-brand-tint text-brand-soft-ink flex items-center justify-center"><Store className="w-6 h-6" aria-hidden="true" /></div>}
            <p className="text-sm text-slate-700 mt-3">
              {!data.site.live ? 'Todavía no está publicado.' : data.site.rating !== null && data.site.comments > 0
                ? <><strong className="text-brand-ink">{data.site.rating.toFixed(1)} de 5</strong> en {plural(data.site.comments, 'comentario', 'comentarios')}</>
                : 'Está publicado. Aún no tiene comentarios.'}
            </p>
            <div className="flex items-center gap-4 mt-2">
              {data.site.url && <a href={data.site.url} target="_blank" rel="noreferrer" className={linkClass}>Verlo</a>}
              <Link href={data.site.edit} className={linkClass}>{data.site.live ? 'Editarlo' : 'Publicarlo'}</Link>
            </div>
          </Panel>
        )}
      </div>
    </div>
  );
}
