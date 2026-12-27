import Link from 'next/link';
import { money, type SiteHomeText, type SitePayload, type WebPlan } from '../../web';
import SiteImage, { type SiteImageData } from '../SiteImage';
import { HeroVideoButton } from '../SiteVideo';
import ContactForm from '../ContactForm';

export const headingClass = 'text-3xl sm:text-[2.6rem] leading-[1.12] font-semibold tracking-tight text-brand-ink text-balance';

export function SectionHead({ title, text, dark = false }: { title: string; text?: string | null; dark?: boolean }) {
  return (
    <div className="max-w-3xl space-y-2.5">
      <h2 className={dark ? headingClass.replace('text-brand-ink', 'text-white') : headingClass}>{title}</h2>
      {text && <p className={`text-lg ${dark ? 'text-white' : 'text-ink-soft'}`}>{text}</p>}
    </div>
  );
}

const TODAY: [string, string, string, string, string][] = [
  ['10:30', 'Rosa Huamán', 'Tinte completo, con Carla', 'En atención', 'bg-brand text-white'],
  ['12:00', 'Hugo León', 'Barba, con Jorge', 'Confirmada', 'bg-white text-ink'],
  ['12:30', 'Turno libre', 'Se ofrece a la lista de espera', 'Libre', 'bg-amber-brand text-visit-pending-ink'],
];

export function Hero({ site, plans, image }: { site: SitePayload; plans: WebPlan[]; image?: SiteImageData | null }) {
  const landing = site.landing;
  const cheapest = plans.filter((plan) => plan.price_monthly > 0).sort((a, b) => a.price_monthly - b.price_monthly)[0];
  const trial = Math.max(0, ...plans.map((plan) => (plan.trial_config?.has_trial === false ? 0 : plan.trial_config?.trial_days ?? 0)));

  return (
    <section className="relative lg:pt-12 pb-14 lg:pb-20" data-site-hero data-home-section="portada">
      <div className="max-w-6xl mx-auto px-4 sm:px-6 grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-10 pt-10 lg:pt-6">
        <div className="lg:col-span-5 space-y-6 min-w-0 lg:pt-8">
          <h1 className="text-4xl sm:text-6xl font-semibold leading-[1.05] tracking-tight text-brand-ink text-balance break-words" data-landing-title>
            {landing?.title || site.product_name}{landing?.highlight && <> {landing.highlight}</>}
          </h1>
          {landing?.description && <p className="text-lg sm:text-xl leading-relaxed text-ink-soft" data-landing-description>{landing.description}</p>}
          <div className="flex flex-wrap gap-3">
            {site.allow_signup && <Link href="/register" data-cta="hero" className="inline-flex min-h-12 items-center rounded-lg bg-brand px-6 font-semibold text-white hover:bg-brand-hover">{landing?.primary_button || 'Empieza gratis'}</Link>}
            <Link href="/demostracion" data-cta="hero-demo" className="inline-flex min-h-12 items-center rounded-lg border border-brand bg-white px-6 font-semibold text-brand-ink hover:bg-slate-50">{landing?.secondary_button || 'Pedir una demostración'}</Link>
            {site.content?.hero_video && <HeroVideoButton url={site.content.hero_video} />}
          </div>
          {(trial > 0 || cheapest) && (
            <p className="text-ink-muted" data-landing-stats>
              {trial > 0 && `${trial} ${trial === 1 ? 'día' : 'días'} de prueba, sin tarjeta.`} {cheapest && <span data-landing-from>Planes desde {money(cheapest.price_monthly, cheapest.currency_symbol ?? 'S/')} al mes.</span>}
            </p>
          )}
        </div>
        <div className="lg:col-span-7 min-w-0 relative">
          <SiteImage image={image} sizes="(min-width: 1024px) 58vw, 100vw" priority className="w-full lg:w-[calc(100%+max(0px,(100vw-72rem)/2))] lg:max-w-none h-72 sm:h-[26rem] lg:h-[34rem] rounded-3xl lg:rounded-r-none" data-landing-image />
          <div className="relative -mt-16 mx-3 sm:mx-8 lg:mx-0 lg:-ml-10 lg:-mt-28 lg:w-[30rem] rounded-3xl bg-cta text-cta-on p-5 sm:p-7" data-hero-today>
            <p className="text-xl font-semibold">Hoy en tu salón</p>
            <ul className="mt-3 divide-y divide-black/15">
              {TODAY.map(([time, name, what, state, tone]) => (
                <li key={time} className="grid grid-cols-[3.2rem_minmax(0,1fr)_auto] items-center gap-2 sm:gap-3 py-2.5">
                  <b className="font-semibold tabular-nums">{time}</b>
                  <span className="min-w-0 leading-snug"><b className="block font-semibold">{name}</b><span className="text-sm">{what}</span></span>
                  <span className={`rounded-md px-2.5 py-1 text-[13px] font-semibold whitespace-nowrap ${tone}`}>{state}</span>
                </li>
              ))}
            </ul>
            <p className="mt-2 text-sm">Citas de ejemplo</p>
          </div>
        </div>
      </div>
    </section>
  );
}

const CHAT: [boolean, string][] = [
  [false, 'Hola, ¿tienen turno para tinte el viernes?'],
  [true, 'Sí. Con Carla hay a las 11:00 o a las 4:30. ¿Cuál prefieres?'],
  [false, '4:30, por favor'],
  [true, 'Listo, Rosa. Te espero el viernes a las 4:30. Un día antes te lo recuerdo.'],
];

const WAITING: [string, string, string, boolean][] = [
  ['Milagros Ñahui', 'Avisada por WhatsApp', 'Aceptó', true],
  ['Karen Soto', 'En espera desde ayer', 'En espera', false],
  ['Pilar Quispe', 'En espera desde hoy', 'En espera', false],
];

export function ByHand({ text }: { text: SiteHomeText }) {
  const box = 'bg-white text-ink rounded-2xl p-5 flex-1';

  return (
    <section className="bg-brand text-white py-16 sm:py-24 scroll-mt-20" id="funciones" data-home-section="funciones">
      <div className="max-w-6xl mx-auto px-4 sm:px-6 space-y-9">
        <SectionHead title={text.title} text={text.text} dark />
        <div className="grid grid-cols-1 lg:grid-cols-3 gap-9 lg:gap-7">
          <div className="flex flex-col gap-4">
            <div className="lg:min-h-24"><h3 className="text-2xl font-semibold leading-tight">Responde por WhatsApp</h3><p className="mt-1.5">Propone horarios, agenda y recuerda la cita.</p></div>
            <div className={`${box} space-y-2.5`}>
              {CHAT.map(([mine, message]) => <p key={message} className={`w-fit max-w-[88%] rounded-xl px-3.5 py-2.5 ${mine ? 'ml-auto bg-visit-confirmed text-visit-confirmed-ink' : 'bg-slate-100'}`}>{message}</p>)}
            </div>
          </div>
          <div className="flex flex-col gap-4">
            <div className="lg:min-h-24"><h3 className="text-2xl font-semibold leading-tight">Llena los turnos que se liberan</h3><p className="mt-1.5">Si alguien cancela, avisa a la lista de espera.</p></div>
            <div className={box}>
              <p className="font-semibold">Viernes, 12:30</p><p className="text-sm text-ink-muted">Se liberó hace 4 minutos</p>
              <ol className="mt-3 divide-y divide-slate-200">
                {WAITING.map(([name, note, state, yes], index) => (
                  <li key={name} className="grid grid-cols-[1.2rem_minmax(0,1fr)_auto] items-center gap-2 py-3">
                    <span className="tabular-nums">{index + 1}</span><span className="leading-snug"><b className="block font-semibold">{name}</b><span className="text-sm text-ink-muted">{note}</span></span>
                    <span className={`rounded-md px-2.5 py-1 text-[13px] font-semibold ${yes ? 'bg-visit-done text-visit-done-ink' : 'bg-visit-pending text-visit-pending-ink'}`}>{state}</span>
                  </li>
                ))}
              </ol>
            </div>
          </div>
          <div className="flex flex-col gap-4">
            <div className="lg:min-h-24"><h3 className="text-2xl font-semibold leading-tight">Cobra y entrega boleta</h3><p className="mt-1.5">Efectivo, Yape, Plin o tarjeta.</p></div>
            <div className={box}>
              <p className="font-semibold">Boleta electrónica</p><p className="text-sm text-ink-muted">Rosa Huamán</p>
              <dl className="mt-4 space-y-2">
                {[['Tinte completo', 'S/ 180.00'], ['Ampolla capilar', 'S/ 35.00'], ['Propina', 'S/ 10.00']].map(([name, amount]) => <div key={name} className="flex justify-between gap-3"><dt>{name}</dt><dd className="tabular-nums">{amount}</dd></div>)}
                <div className="flex justify-between gap-3 border-t border-slate-300 pt-3 text-xl font-semibold"><dt>Total</dt><dd className="tabular-nums">S/ 225.00</dd></div>
              </dl>
              <p className="mt-4 inline-block rounded-md bg-visit-arrived px-3 py-1.5 text-sm font-semibold text-visit-arrived-ink">Pagado con Yape</p>
            </div>
          </div>
        </div>
        <p className="text-sm">Nombres y montos de ejemplo.</p>
      </div>
    </section>
  );
}

const CLIENT_POINTS: [string, string, string][] = [
  ['Ficha completa', 'Visitas, antecedentes, notas y consentimientos firmados.', 'border-cta'],
  ['Tratamientos por sesiones', 'Sabes que va en la sesión 4 de 6 y cuándo le toca volver.', 'border-green-brand'],
  ['Paquetes, membresías y puntos', 'Razones para que regrese.', 'border-coral-brand'],
];

export function KnowClients({ text, image }: { text: SiteHomeText; image?: SiteImageData | null }) {
  return (
    <section className="py-16 sm:py-24" data-home-section="clientes">
      <div className={`max-w-6xl mx-auto px-4 sm:px-6 grid grid-cols-1 ${image?.url ? 'lg:grid-cols-2' : ''} gap-10 lg:gap-16 items-center`}>
        <SiteImage image={image} sizes="(min-width: 1024px) 34rem, 100vw" className="w-full h-72 sm:h-[30rem] rounded-3xl" />
        <div className="space-y-7">
          <SectionHead title={text.title} text={text.text} />
          <ul className="space-y-5">
            {CLIENT_POINTS.map(([title, body, border]) => <li key={title} className={`border-l-[6px] pl-5 ${border}`}><h3 className="text-xl font-semibold text-brand-ink">{title}</h3><p className="mt-0.5 text-ink-soft">{body}</p></li>)}
          </ul>
        </div>
      </div>
    </section>
  );
}

export function CallMe({ site, text, image }: { site: SitePayload; text: SiteHomeText; image?: SiteImageData | null }) {
  return (
    <section className="relative scroll-mt-20 py-14 sm:py-24 bg-brand-tint" id="demo" data-home-section="demo">
      <SiteImage image={image} sizes="100vw" className="absolute inset-0 w-full h-full" />
      <div className={`relative max-w-6xl mx-auto px-4 sm:px-6 grid grid-cols-1 ${site.contact_form ? 'lg:grid-cols-2' : ''} gap-5 lg:gap-8 items-stretch`}>
        <div className="rounded-3xl bg-white p-6 sm:p-10 space-y-5">
          <SectionHead title={text.title} text={text.text} />
          <p className="text-ink-soft">
            {site.allow_signup ? <>¿Prefieres probarlo ahora? <Link href="/register" data-cta="band" className="font-semibold text-brand-ink underline underline-offset-4">Crea tu cuenta gratis</Link></> : <>El registro está cerrado por ahora{site.email ? `: escríbenos a ${site.email}` : ''}.</>}
          </p>
          <p><Link href="/demostracion" data-cta="call-demo" className="font-semibold text-brand-ink underline underline-offset-4">Elegir día para una demostración</Link></p>
        </div>
        {site.contact_form && <ContactForm />}
      </div>
    </section>
  );
}
