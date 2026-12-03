'use client';

import { useState } from 'react';
import { CalendarDays, Check, HeartHandshake, MessageCircle, Receipt, RotateCcw, Star } from 'lucide-react';

const frame = 'rounded-3xl border border-slate-200 bg-white p-4 sm:p-5 shadow-[0_20px_40px_-28px_rgb(2_35_64_/_.45)]';
const chip = 'text-[11px] font-bold rounded-lg px-2.5 py-1.5 transition-colors';

const AGENDA_PROS = ['Carla', 'Jorge', 'Ana'];
const AGENDA_HOURS = ['10:00', '11:00', '12:00', '15:00', '16:00'];
const AGENDA_TAKEN: Record<string, string> = {
  'Carla-10:00': 'Corte · Lucía',
  'Carla-12:00': 'Tinte · Rosa',
  'Jorge-11:00': 'Barba · Marco',
  'Jorge-15:00': 'Corte · Hugo',
  'Ana-10:00': 'Manicure · Sofía',
  'Ana-16:00': 'Pedicure · Elena',
};

function AgendaMock() {
  const [picked, setPicked] = useState<string | null>(null);

  return (
    <div className={frame} data-showcase-agenda>
      <div className="flex items-center justify-between text-xs font-bold text-slate-500 mb-3">
        <span>Mañana</span>
        <span className="text-brand-accent">{picked ? 'Reservado' : 'Toca un horario libre'}</span>
      </div>
      <div className="grid grid-cols-[3rem_repeat(3,minmax(0,1fr))] gap-1.5 text-[11px]">
        <span />
        {AGENDA_PROS.map((pro) => <span key={pro} className="text-center font-black text-brand-ink">{pro}</span>)}
        {AGENDA_HOURS.map((hour) => (
          <div key={hour} className="contents">
            <span className="text-slate-500 font-semibold tabular-nums pt-1.5">{hour}</span>
            {AGENDA_PROS.map((pro) => {
              const key = `${pro}-${hour}`;
              const taken = AGENDA_TAKEN[key];
              const mine = picked === key;
              return taken ? (
                <span key={key} className="rounded-lg bg-slate-100 text-slate-600 px-1.5 py-1.5 truncate">{taken}</span>
              ) : (
                <button
                  key={key}
                  type="button"
                  aria-pressed={mine}
                  aria-label={`Reservar con ${pro} a las ${hour}`}
                  onClick={() => setPicked(mine ? null : key)}
                  className={`rounded-lg px-1.5 py-1.5 font-bold border ${mine ? 'bg-brand text-white border-brand' : 'bg-white border-brand-soft/60 text-brand-ink hover:bg-brand-soft/20'}`}
                >
                  {mine ? 'Tu cita' : 'Libre'}
                </button>
              );
            })}
          </div>
        ))}
      </div>
      <p className="mt-3 text-[11px] text-slate-500">{picked ? `Listo: cita con ${picked.split('-')[0]} a las ${picked.split('-')[1]}. Le llega el recordatorio un día antes.` : 'Los horarios ocupados no se pueden elegir: así nunca se cruzan dos citas.'}</p>
    </div>
  );
}

const CHAT = [
  { from: 'client', text: 'Hola, ¿tienen hora para corte mañana en la tarde?' },
  { from: 'bot', text: 'Sí. Mañana hay 15:00, 16:30 y 18:00 con Jorge. ¿Cuál prefieres?' },
  { from: 'client', text: 'A las 16:30' },
  { from: 'bot', text: 'Listo: corte mañana a las 16:30. Te recuerdo 2 horas antes.' },
] as const;

function ChatMock() {
  const [shown, setShown] = useState(1);
  const done = shown >= CHAT.length;

  return (
    <div className={frame} data-showcase-chat>
      <div className="flex items-center gap-2 text-xs font-bold text-brand-ink mb-3">
        <span className="w-7 h-7 rounded-full bg-emerald-500 text-white flex items-center justify-center"><MessageCircle className="w-4 h-4" /></span>
        Barbería del barrio
      </div>
      <div className="space-y-1.5 min-h-[9.5rem]" aria-live="polite">
        {CHAT.slice(0, shown).map((line, index) => (
          <div key={index} className={`max-w-[85%] w-fit rounded-2xl px-3 py-2 text-xs ${line.from === 'client' ? 'ml-auto rounded-tr-md bg-emerald-50 text-emerald-900' : 'rounded-tl-md bg-slate-100 text-slate-700'}`}>
            {line.text}
          </div>
        ))}
      </div>
      <button
        type="button"
        onClick={() => setShown(done ? 1 : shown + 1)}
        className="mt-3 inline-flex items-center gap-1.5 text-xs font-bold text-brand-accent hover:text-brand-ink"
        data-chat-next
      >
        {done ? <><RotateCcw className="w-3.5 h-3.5" /> Ver otra vez</> : 'Siguiente mensaje'}
      </button>
    </div>
  );
}

const ITEMS = [
  { name: 'Corte de dama', price: 60 },
  { name: 'Brushing', price: 40 },
  { name: 'Shampoo reparador', price: 45 },
];
const METHODS = ['Yape', 'Efectivo', 'Tarjeta'] as const;

function ReceiptMock() {
  const [method, setMethod] = useState<(typeof METHODS)[number]>('Yape');
  const [kind, setKind] = useState<'Boleta' | 'Factura'>('Boleta');
  const total = ITEMS.reduce((sum, item) => sum + item.price, 0);

  return (
    <div className={frame} data-showcase-receipt>
      <div className="flex flex-wrap gap-1.5 mb-3">
        {(['Boleta', 'Factura'] as const).map((value) => (
          <button key={value} type="button" aria-pressed={kind === value} onClick={() => setKind(value)} className={`${chip} ${kind === value ? 'bg-brand text-white' : 'bg-slate-100 text-slate-600'}`}>{value}</button>
        ))}
      </div>
      <div className="rounded-2xl border border-dashed border-slate-300 bg-slate-50 p-3 text-xs text-slate-600 space-y-1 tabular-nums">
        <div className="flex justify-between font-bold text-brand-ink">
          <span>{kind} {kind === 'Boleta' ? 'B001' : 'F001'}-000245</span>
          <span className="text-emerald-700 inline-flex items-center gap-1"><Check className="w-3 h-3" /> Aceptada</span>
        </div>
        {ITEMS.map((item) => <div key={item.name} className="flex justify-between"><span>{item.name}</span><span>S/ {item.price.toFixed(2)}</span></div>)}
        <div className="flex justify-between border-t border-slate-200 pt-1 font-black text-brand-ink"><span>Total</span><span>S/ {total.toFixed(2)}</span></div>
      </div>
      <div className="mt-3 flex flex-wrap items-center gap-1.5">
        <span className="text-[11px] font-semibold text-slate-500 mr-1">Paga con</span>
        {METHODS.map((value) => (
          <button key={value} type="button" aria-pressed={method === value} onClick={() => setMethod(value)} className={`${chip} ${method === value ? 'bg-brand-soft/40 text-brand-ink' : 'bg-white border border-slate-200 text-slate-500'}`}>{value}</button>
        ))}
      </div>
      <p className="mt-2 text-[11px] text-slate-500">Cobrado con {method.toLowerCase()}: la {kind.toLowerCase()} sale sola y le llega al cliente.</p>
    </div>
  );
}

function ReviewsMock() {
  const [score, setScore] = useState<number | null>(null);
  const good = score !== null && score >= 9;

  return (
    <div className={frame} data-showcase-reviews>
      <p className="text-xs font-bold text-brand-ink">¿Qué tan probable es que nos recomiendes?</p>
      <div className="mt-2 grid grid-cols-11 gap-1">
        {Array.from({ length: 11 }, (_, value) => (
          <button
            key={value}
            type="button"
            aria-pressed={score === value}
            aria-label={`Puntaje ${value}`}
            onClick={() => setScore(value)}
            className={`h-8 rounded-md text-[11px] font-bold border ${score === value ? 'bg-brand text-white border-brand' : value >= 9 ? 'border-emerald-200 text-emerald-700 bg-emerald-50/60' : value >= 7 ? 'border-amber-200 text-amber-700 bg-amber-50/60' : 'border-rose-200 text-rose-700 bg-rose-50/60'}`}
          >
            {value}
          </button>
        ))}
      </div>
      <div className="mt-3 rounded-2xl bg-slate-50 border border-slate-100 p-3 text-xs text-slate-600 min-h-[3.5rem]" aria-live="polite">
        {score === null && 'Después de cada atención llega esta pregunta. Elige un número para ver qué pasa.'}
        {score !== null && good && <span className="inline-flex items-start gap-1.5"><Star className="w-4 h-4 text-amber-500 shrink-0" /> ¡Gracias! Como le gustó, se le invita a dejar su reseña en Google.</span>}
        {score !== null && !good && 'Gracias por contarnos. Su comentario le llega solo al negocio, para mejorar, y no se publica.'}
      </div>
    </div>
  );
}

const SECTIONS = [
  {
    icon: CalendarDays, tag: 'Agenda', title: 'Una agenda que nunca se cruza',
    text: 'Por profesional, por sala o por día. Mueves una cita y el sistema te dice por qué un horario no está libre.',
    points: ['Vista por día, semana y mes', 'Bloqueos, feriados y lista de espera', 'Citas repetidas y clases con cupo'],
    art: <AgendaMock />,
  },
  {
    icon: MessageCircle, tag: 'WhatsApp', title: 'Tu recepción también de noche',
    text: 'Responde tu WhatsApp con los horarios libres, agenda, confirma y reprograma. Lo que no sabe, se lo pasa a una persona.',
    points: ['Recordatorios y confirmación automática', 'Reservar y cambiar la cita por chat', 'Lo clínico siempre lo ve una persona'],
    art: <ChatMock />,
  },
  {
    icon: Receipt, tag: 'Caja y SUNAT', title: 'Cobras y el comprobante sale solo',
    text: 'Efectivo, Yape, Plin o tarjeta en el mismo cobro. La boleta o factura electrónica se emite al instante.',
    points: ['Boleta y factura electrónica', 'Cierre de caja por billetes y monedas', 'Comisiones calculadas al cobrar'],
    art: <ReceiptMock />,
  },
  {
    icon: HeartHandshake, tag: 'Fidelización', title: 'Clientes que vuelven',
    text: 'Paquetes, membresías, puntos y tarjetas de regalo. Después de cada atención llega una encuesta corta.',
    points: ['Encuesta de 0 a 10 y reseñas', 'Campañas por correo y WhatsApp', 'Aviso del próximo control'],
    art: <ReviewsMock />,
  },
];

export default function FeatureShowcase() {
  return (
    <div className="space-y-14 sm:space-y-20 pt-6" data-feature-showcase>
      {SECTIONS.map(({ icon: Icon, tag, title, text, points, art }, index) => (
        <div key={tag} data-reveal className="grid grid-cols-1 md:grid-cols-2 gap-8 md:gap-12 items-center">
          <div className={index % 2 ? 'md:order-2' : ''}>
            <span className="inline-flex items-center gap-1.5 text-xs font-black uppercase tracking-wider text-brand-accent"><Icon className="w-4 h-4" /> {tag}</span>
            <h3 className="mt-2 text-xl sm:text-3xl font-black text-brand-ink tracking-tight">{title}</h3>
            <p className="mt-2 text-sm text-slate-500">{text}</p>
            <ul className="mt-4 space-y-2">
              {points.map((point) => (
                <li key={point} className="flex items-start gap-2 text-sm text-slate-700"><Check className="w-4 h-4 mt-0.5 text-emerald-600 shrink-0" /> {point}</li>
              ))}
            </ul>
          </div>
          <div className={index % 2 ? 'md:order-1' : ''}>{art}</div>
        </div>
      ))}
    </div>
  );
}
