'use client';

import TurnstileBox from '@/app/components/common/TurnstileBox';
import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import OfferPrice from '@/app/components/common/OfferPrice';
import { useRouter } from 'next/navigation';
import { ArrowLeft, ArrowRight, CalendarCheck, Check, ChevronLeft, ChevronRight, Clock, Hourglass, Loader2, PawPrint, Plus, Search, UserRound, Video } from 'lucide-react';
import { api } from '@/lib/axios';
import { makeVocabulary, useVocabulary } from '@/hooks/useVocabulary';
import Select from '@/app/components/common/Select';
import TimeField from '@/app/components/common/TimeField';
import { addDays, dateOf, formatDate, timeOf, todayISO } from '@/features/appointments/appointments';
import { portalError, type PortalAppointment, type PortalAvailability, type PortalCatalog, type PortalDay, type PortalDependent, type PortalOverview, type PortalService } from '../portal';
import { money } from '@/features/sales/sales';
import { clockTime } from '@/lib/dates';
import GuestFields, { emptyGuest, guestAsk, guestReady, type GuestData } from './GuestFields';
import CancelTimelineBox from './CancelTimelineBox';
import { cancelTimeline } from '../cancelTimeline';
import type { PortalSchemas, ReservaSchemas } from '@/types/panel';

type Booked = PortalSchemas['PortalAppointment'] | PortalSchemas['PortalDepositHold'] | ReservaSchemas['PublicBooked'] | ReservaSchemas['PublicDepositHold'];

export interface GuestBooking {
  slug: string;
  vocabulary: Partial<Record<string, string>>;
  documentTypes: { id: string; name: string; value: string | null; length: number | null; minimum: number | null }[];
  privacyHtml: string | null;
  marketingText?: string | null;
  portalSignup: boolean;
  demo?: boolean;
  channel?: string | null;
  captchaSiteKey?: string | null;
  onStart?: () => void;
  onBooked?: (detail: { value: number | null; service: string | null }) => void;
  branches?: { id: string; name: string; address: string | null }[];
  serviceId?: string | null;
  date?: string | null;
}

export interface BookingPreset {
  serviceId?: string | null;
  dependentId?: string | null;
}

interface BookingFlowProps {
  overview: PortalOverview;
  catalog: PortalCatalog;
  reschedule?: PortalAppointment | null;
  guest?: GuestBooking;
  preset?: BookingPreset | null;
  onDone: () => void;
  onSaved?: () => void;
  onExit: () => void;
  onDependentAdded: (dependent: PortalDependent) => void;
  onWaitlisted: () => void;
}

type Step = 'who' | 'service' | 'branch' | 'professional' | 'when' | 'you' | 'review';

const STEP_TITLES: Record<Step, string> = {
  who: '¿Para quién es la cita?',
  service: '¿Qué servicio necesitas?',
  branch: '¿En qué sede?',
  professional: '¿Con quién?',
  when: '¿Cuándo?',
  you: 'Tus datos',
  review: 'Revisa y confirma',
};

const newKey = () =>
  typeof crypto !== 'undefined' && 'randomUUID' in crypto
    ? crypto.randomUUID()
    : 'xxxxxxxx-xxxx-4xxx-8xxx-xxxxxxxxxxxx'.replace(/x/g, () => Math.floor(Math.random() * 16).toString(16));

const DAYS_PER_PAGE = 7;
const WEEK: [number, string][] = [[1, 'Lunes'], [2, 'Martes'], [3, 'Miércoles'], [4, 'Jueves'], [5, 'Viernes'], [6, 'Sábado'], [0, 'Domingo']];
const SEARCH_DAYS = 21;

const optionClass = (active: boolean, disabled = false) =>
  `w-full flex items-center gap-3 p-4 rounded-2xl border text-left transition-colors ${
    active ? 'border-brand bg-brand/5 ring-2 ring-brand/15' : 'border-slate-200 bg-white'
  } ${disabled ? 'opacity-60 cursor-not-allowed' : active ? '' : 'hover:border-brand-accent'}`;

const inputClass =
  'w-full text-sm border border-slate-200 rounded-xl px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-brand/20 focus:border-brand text-slate-800 bg-white';

export default function BookingFlow({ overview, catalog, reschedule, guest, preset, onDone, onSaved, onExit, onDependentAdded, onWaitlisted }: BookingFlowProps) {
  const ownVocab = useVocabulary();
  const vocab = useMemo(() => (guest ? makeVocabulary(guest.vocabulary) : ownVocab), [guest, ownVocab]);
  const router = useRouter();
  const policies = overview.policies;
  const isReschedule = Boolean(reschedule);
  const base = guest ? `/public/booking/${guest.slug}` : '/portal';
  const [you, setYou] = useState<GuestData>(emptyGuest);
  const [requestKey, setRequestKey] = useState(newKey);
  const [hold, setHold] = useState<{ token: string; held_until: string } | null>(null);
  const [holding, setHolding] = useState(false);
  const [portalInfo, setPortalInfo] = useState<ReservaSchemas['PublicBooked']['portal'] | null>(null);

  const [dependentId, setDependentId] = useState(preset?.dependentId ?? (overview.dependents.items.length === 1 ? overview.dependents.items[0].id : ''));
  const wantedService = guest?.serviceId ?? preset?.serviceId;
  const [serviceId, setServiceId] = useState(reschedule?.service?.id ?? (wantedService && catalog.services.some((item) => item.id === wantedService) ? wantedService : ''));
  const [branchId, setBranchId] = useState(reschedule?.branch?.id ?? (catalog.branches.length === 1 ? catalog.branches[0].id : ''));
  const [professionalId, setProfessionalId] = useState(reschedule?.professional?.id ?? '');
  const startDay = !reschedule && guest?.date && /^\d{4}-\d{2}-\d{2}$/.test(guest.date) && guest.date >= todayISO() ? guest.date : todayISO();
  const [date, setDate] = useState(startDay);
  const [time, setTime] = useState('');
  const [notes, setNotes] = useState('');
  const [pageStart, setPageStart] = useState(startDay);
  const [dayCounts, setDayCounts] = useState<Record<string, PortalDay>>({});
  const [jumped, setJumped] = useState(false);
  const dayPicked = useRef(false);
  const [query, setQuery] = useState('');
  const [category, setCategory] = useState('');

  const [availability, setAvailability] = useState<PortalAvailability | null>(null);
  const [loadingTimes, setLoadingTimes] = useState(false);
  const [searching, setSearching] = useState(false);
  const [saving, setSaving] = useState(false);
  const [captcha, setCaptcha] = useState('');
  const [captchaRound, setCaptchaRound] = useState(0);
  const [captchaDown, setCaptchaDown] = useState(false);
  const [error, setError] = useState('');
  const [done, setDone] = useState<PortalAppointment | null>(null);

  const [waitOpen, setWaitOpen] = useState(false);
  const [waitTime, setWaitTime] = useState('any');
  const [waitFrom, setWaitFrom] = useState('');
  const [waitTo, setWaitTo] = useState('');
  const [waitDays, setWaitDays] = useState('');
  const [waitWeek, setWaitWeek] = useState<Record<number, string>>({});
  const [savingWait, setSavingWait] = useState(false);

  const joinWaitlist = async () => {
    if (waitTime === 'custom' && (!waitFrom || !waitTo)) return setError('Indica desde qué hora y hasta qué hora te sirve.');
    if (waitTime === 'custom' && waitTo <= waitFrom) return setError('La hora final debe ser posterior a la inicial.');
    if (waitTime === 'days' && Object.keys(waitWeek).length === 0) return setError('Elige al menos un día de la semana.');
    try {
      setSavingWait(true);
      setError('');
      await api.post('/portal/waitlist', {
        service_id: serviceId,
        branch_id: branchId,
        professional_id: professionalId || null,
        customer_dependent_id: dependentId || null,
        time_of_day: waitTime,
        ...(waitTime === 'custom' ? { time_from: waitFrom, time_to: waitTo } : {}),
        ...(waitTime === 'days' ? { windows: Object.entries(waitWeek).map(([day, part]) => ({ day: Number(day), from: part === 'afternoon' ? '13:00' : null, to: part === 'morning' ? '13:00' : null })) } : {}),
        within_days: waitDays ? Number(waitDays) : null,
      });
      onWaitlisted();
    } catch (err) {
      setError(portalError(err, 'No se pudo anotar en la lista de espera.'));
    } finally {
      setSavingWait(false);
    }
  };

  const [addingPet, setAddingPet] = useState(overview.dependents.enabled && overview.dependents.items.length === 0);
  const [pet, setPet] = useState({ name: '', species: '' });
  const [savingPet, setSavingPet] = useState(false);

  const service = catalog.services.find((s) => s.id === serviceId) ?? null;
  const categories = useMemo(
    () => [...new Set(catalog.services.map((s) => s.category).filter(Boolean) as string[])].sort((a, b) => a.localeCompare(b, 'es')),
    [catalog.services],
  );
  const plain = (value: string) => value.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
  const shownServices = catalog.services.filter((s) =>
    (!category || s.category === category) && (!query.trim() || plain(`${s.name} ${s.category ?? ''}`).includes(plain(query.trim()))),
  );
  const offerHere = time && !service?.package ? availability?.offers?.[time] : undefined;
  const priceHere = offerHere?.price ?? (service ? Number(service.branch_prices?.[branchId] ?? service.price) : 0);
  const depositOf = (item: PortalService) => Number((branchId ? item.deposit_amounts?.[branchId] : undefined) ?? item.deposit_amount ?? 0);
  const depositHere = service ? offerHere?.deposit_amount ?? depositOf(service) : 0;
  const listPrice = (item: PortalService) => {
    if (branchId) return money(Number(item.branch_prices?.[branchId] ?? item.price));
    const prices = catalog.branches
      .filter((b) => !item.branch_ids?.length || item.branch_ids.includes(b.id))
      .map((b) => Number(item.branch_prices?.[b.id] ?? item.price));
    if (prices.length < 2 || new Set(prices).size < 2) return money(prices[0] ?? Number(item.price));
    return `desde ${money(Math.min(...prices))}`;
  };

  const professionals = useMemo(
    () => catalog.professionals.filter((p) =>
      (!branchId || p.branch_ids.includes(branchId)) &&
      (!service || service.professional_ids.length === 0 || service.professional_ids.includes(p.id)),
    ),
    [catalog.professionals, branchId, service],
  );

  const steps = useMemo<Step[]>(() => {
    if (isReschedule) return ['when', 'review'];

    const list: Step[] = [];
    if (overview.dependents.enabled && !guest) list.push('who');
    list.push('service');
    if (catalog.branches.length > 1) list.push('branch');
    if (policies.choose_professional && professionals.length > 1) list.push('professional');
    list.push('when');
    if (guest) list.push('you');
    list.push('review');
    return list;
  }, [isReschedule, guest, overview.dependents.enabled, catalog.branches.length, policies.choose_professional, professionals.length]);

  const [presetService] = useState(() => Boolean(!reschedule && serviceId && serviceId === wantedService));
  const [stepIndex, setStepIndex] = useState(() => (presetService && (!steps.includes('who') || preset?.dependentId) ? steps.indexOf('service') + 1 : preset?.dependentId ? Math.max(0, steps.indexOf('service')) : 0));
  const startSent = useRef(false);
  useEffect(() => {
    if (!presetService || startSent.current) return;
    startSent.current = true;
    guest?.onStart?.();
  }, [presetService, guest]);
  const step = steps[Math.min(stepIndex, steps.length - 1)];
  const lastDay = addDays(todayISO(), Math.max(1, policies.max_days_ahead));

  const loadTimes = (day: string) =>
    api.get<PortalAvailability>(`${base}/availability`, {
      params: {
        service_id: serviceId,
        branch_id: branchId,
        date: day,
        ...(professionalId ? { professional_id: professionalId } : {}),
        ...(reschedule ? { ignore_id: reschedule.id } : {}),
        ...(hold ? { hold_token: hold.token } : {}),
      },
    }).then((res) => res.data);

  useEffect(() => {
    if (step !== 'when' || !serviceId || !branchId) return;

    setLoadingTimes(true);
    setAvailability(null);
    loadTimes(date)
      .then((data) => { setAvailability(data); setError(''); })
      .catch((err) => setError(portalError(err, 'No se pudieron cargar los horarios.')))
      .finally(() => setLoadingTimes(false));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [step, date, serviceId, branchId, professionalId]);

  const daysUrl = guest ? `/public/booking/${guest.slug}/days` : '/portal/availability/days';

  const loadDays = (from: string, count = 7) =>
    api.get<PortalSchemas['PortalDaysData']>(daysUrl, {
      params: {
        service_id: serviceId,
        branch_id: branchId,
        from,
        days: count,
        ...(professionalId ? { professional_id: professionalId } : {}),
        ...(reschedule ? { ignore_id: reschedule.id } : {}),
        ...(hold ? { hold_token: hold.token } : {}),
      },
    }).then((res) => res.data?.days ?? []);

  useEffect(() => {
    if (step !== 'when' || !serviceId || !branchId) return;
    let alive = true;

    loadDays(pageStart)
      .then((list) => {
        if (!alive) return;
        setDayCounts((prev) => ({ ...prev, ...Object.fromEntries(list.map((d) => [d.date, d])) }));
      })
      .catch(() => undefined);

    return () => { alive = false; };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [step, pageStart, serviceId, branchId, professionalId]);

  useEffect(() => {
    setDayCounts({});
    setJumped(false);
    dayPicked.current = false;
  }, [serviceId, branchId, professionalId]);

  useEffect(() => {
    if (step !== 'when' || !serviceId || !branchId || jumped || time) return;
    let alive = true;
    setJumped(true);

    loadDays(todayISO(), 14)
      .then((list) => {
        if (!alive) return;
        setDayCounts((prev) => ({ ...prev, ...Object.fromEntries(list.map((d) => [d.date, d])) }));
        const current = list.find((d) => d.date === date);
        const first = list.find((d) => d.free > 0);
        if (first && !dayPicked.current && (!current || current.free === 0)) {
          setPageStart(first.date > addDays(todayISO(), DAYS_PER_PAGE - 1) ? first.date : todayISO());
          setDate(first.date);
        }
      })
      .catch(() => undefined);

    return () => { alive = false; };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [step, serviceId, branchId, professionalId, jumped]);

  const pickDate = (day: string) => {
    dayPicked.current = true;
    setDate(day);
    setTime('');
    setError('');
  };

  const findNextDay = async () => {
    setSearching(true);
    setError('');

    try {
      for (let offset = 1; offset <= SEARCH_DAYS; offset++) {
        const day = addDays(date, offset);
        if (day > lastDay) break;

        const data = await loadTimes(day);
        if (data.times.length > 0) {
          setPageStart(day);
          pickDate(day);
          return;
        }
      }
      setError('No encontramos horarios libres en las próximas semanas. Comunícate con la sede.');
    } catch (err) {
      setError(portalError(err, 'No se pudieron buscar horarios.'));
    } finally {
      setSearching(false);
    }
  };

  const savePet = async () => {
    try {
      setSavingPet(true);
      setError('');
      const res = await api.post<PortalDependent>('/portal/dependents', { name: pet.name, species: pet.species || null });
      onDependentAdded(res.data);
      setDependentId(res.data.id);
      setAddingPet(false);
      setPet({ name: '', species: '' });
    } catch (err) {
      setError(portalError(err, 'No se pudo guardar.'));
    } finally {
      setSavingPet(false);
    }
  };

  const canContinue = (() => {
    switch (step) {
      case 'who': return Boolean(dependentId) || !overview.dependents.required;
      case 'service': return Boolean(service);
      case 'branch': return Boolean(branchId);
      case 'professional': return true;
      case 'when': return Boolean(time);
      case 'you': return guestReady(you, overview.dependents.enabled && overview.dependents.required, guestAsk(policies));
      default: return true;
    }
  })();

  const holdSlot = async (): Promise<boolean> => {
    if (isReschedule || !policies.hold_minutes) return true;
    try {
      setHolding(true);
      const res = await api.post<{ hold: { token: string; held_until: string } | null }>(guest ? `${base}/hold` : '/portal/holds', {
        service_id: serviceId,
        branch_id: branchId,
        professional_id: professionalId || null,
        starts_at: `${date}T${time}`,
        ...(hold ? { hold_token: hold.token } : {}),
      });
      setHold(res.data?.hold ?? null);
      return true;
    } catch (err: any) {
      setError(portalError(err, 'No se pudo apartar el horario.'));
      if (err?.response?.data?.code === 'SLOT_UNAVAILABLE') {
        setTime('');
        setAvailability(null);
        loadTimes(date).then(setAvailability).catch(() => undefined);
      }
      return false;
    } finally {
      setHolding(false);
    }
  };

  const goNext = async () => {
    setError('');
    if (step === 'when' && !(await holdSlot())) return;
    if (guest && stepIndex === 0) guest.onStart?.();
    setStepIndex((index) => Math.min(index + 1, steps.length - 1));
  };
  const goBack = () => { setError(''); if (stepIndex === 0) onExit(); else setStepIndex((index) => index - 1); };
  const goTo = (target: Step) => { const index = steps.indexOf(target); if (index >= 0) { setError(''); setStepIndex(index); } };

  const submit = async () => {
    try {
      setSaving(true);
      setError('');
      const startsAt = `${date}T${time}`;
      const res = reschedule
        ? await api.post<Booked>(`/portal/appointments/${reschedule.id}/reschedule`, { starts_at: startsAt })
        : guest
          ? await api.post<Booked>(`${base}/appointments`, {
              service_id: serviceId,
              branch_id: branchId,
              professional_id: professionalId || null,
              starts_at: startsAt,
              notes: notes.trim() || null,
              first_name: you.first_name.trim(),
              last_name: you.last_name.trim() || null,
              type_document_id: you.type_document_id || null,
              document_number: you.document_number.trim() || null,
              phone: you.phone.trim(),
              email: you.email.trim() || null,
              heard_from: you.heard_from || null,
              dependent_name: you.dependent_name.trim() || null,
              dependent_species: you.dependent_species.trim() || null,
              accept_privacy: you.accept_privacy,
              marketing: you.marketing,
              website: you.website,
              request_key: requestKey,
              channel: guest.channel ?? null,
              ...(hold ? { hold_token: hold.token } : {}),
              ...(captcha ? { turnstile_token: captcha } : {}),
            })
          : await api.post<Booked>('/portal/appointments', {
              service_id: serviceId,
              branch_id: branchId,
              professional_id: professionalId || null,
              customer_dependent_id: dependentId || null,
              starts_at: startsAt,
              notes: notes.trim() || null,
              ...(hold ? { hold_token: hold.token } : {}),
            });
      const deposit = res.data.deposit;
      if (res.status === 202 && deposit && 'token' in deposit) {
        router.push(`/pay/${deposit.token}`);
        return;
      }
      if (guest) {
        setPortalInfo('portal' in res.data ? res.data.portal : null);
        guest.onBooked?.({ value: service ? priceHere : null, service: service?.name ?? null });
      }
      if ('id' in res.data) {
        setDone(res.data);
        onSaved?.();
      }
    } catch (err: any) {
      setError(portalError(err, 'No se pudo completar la reserva.'));
      if (guest && err?.response?.status !== 409) setRequestKey(newKey());
      if (guest?.captchaSiteKey) setCaptchaRound((value) => value + 1);
      if (err?.response?.data?.code === 'SLOT_UNAVAILABLE') {
        setRequestKey(newKey());
        setTime('');
        setStepIndex(steps.indexOf('when'));
      }
      if (guest && err?.response?.status === 422) {
        const fields = Object.keys(err?.response?.data?.errors ?? {});
        if (fields.some((field) => !['service_id', 'branch_id', 'professional_id', 'starts_at', 'notes'].includes(field))) {
          setStepIndex(steps.indexOf('you'));
        }
      }
    } finally {
      setSaving(false);
    }
  };

  if (done) {
    return (
      <section className="bg-white rounded-3xl border border-slate-200/80 shadow-xs p-8 text-center space-y-4" data-booking-done>
        <span className="w-14 h-14 mx-auto rounded-full bg-emerald-50 text-emerald-600 flex items-center justify-center"><Check size={28} /></span>
        <div className="space-y-1">
          <h2 className="text-xl font-black text-brand-ink">{isReschedule ? '¡Listo! Cambiamos tu cita' : guest?.demo ? 'Así se vería tu reserva' : '¡Tu cita está reservada!'}</h2>
          <p className="text-sm text-slate-600 first-letter:uppercase">
            {formatDate(dateOf(done.starts_at))}, a las {timeOf(done.starts_at)}
          </p>
          <p className="text-sm text-slate-500">
            {done.service?.name}{done.professional ? ` · ${done.professional.display_name}` : ''} · Código {done.code}
          </p>
        </div>
        {done.price_change?.message && <p role="status" data-price-change className="text-sm font-semibold text-slate-700 bg-slate-50 border border-slate-200 rounded-xl px-4 py-3">{done.price_change.message}</p>}
        <dl className="grid grid-cols-1 sm:grid-cols-2 gap-2 text-left" data-done-ticket>
          {([
            ['Lugar', done.is_virtual ? 'En línea, por videollamada' : done.branch?.name],
            ['Dirección', !done.is_virtual ? guest?.branches?.find((b) => b.id === done.branch?.id)?.address : null],
            [vocab.dependent, done.dependent?.name],
            ['Estado', done.status_name],
            ['Adelanto', done.deposit
              ? `${money(done.deposit.amount, done.deposit.currency)} pagado${done.deposit.balance > 0 ? ` · falta ${money(done.deposit.balance, done.deposit.currency)} en la sede` : ''}`
              : service?.needs_deposit ? 'Pendiente de pago' : null],
          ] as [string, string | null | undefined][]).filter(([, value]) => value).map(([label, value]) => (
            <div key={label} className="px-3.5 py-2.5 rounded-xl bg-slate-50 border border-slate-200/70">
              <dt className="text-[10px] font-bold text-slate-500 uppercase tracking-wider">{label}</dt>
              <dd className="text-sm font-semibold text-slate-800">{value}</dd>
            </div>
          ))}
        </dl>
        {done.is_virtual && (
          <p className="text-xs text-brand-ink bg-brand-soft/15 border border-brand-soft/50 rounded-xl px-4 py-3 text-left" data-done-virtual>
            {done.video_url ? 'Ya tienes el enlace de la videollamada en el portal, en "Mis citas".' : 'El enlace de la videollamada te llegará antes de la cita y lo verás en el portal, en "Mis citas".'}
          </p>
        )}
        {guest?.demo ? (
          <p className="text-sm text-slate-700 bg-slate-50 border border-slate-200/70 rounded-xl px-4 py-3" data-demo-done>Es un negocio de ejemplo: la reserva no se guardó y no enviamos ningún mensaje.</p>
        ) : guest ? (
          <div className="text-xs text-slate-600 bg-slate-50 border border-slate-200/70 rounded-xl px-4 py-3 space-y-1.5 text-left" data-guest-done>
            <p>
              {done.status === 'confirmed' ? 'Tu cita quedó confirmada.' : 'Tu cita quedó pendiente: la sede la confirmará o podrás confirmarla tú desde el portal.'}
              {portalInfo?.email ? ` Si la empresa envía avisos por correo, te llegarán a ${portalInfo.email} o al correo que ya tenías registrado.` : ''}
            </p>
            <p>
              {portalInfo?.email ? <>Para ver, confirmar{policies.cancel_allowed ? `, cambiar o cancelar (hasta ${policies.cancel_window_hours} ${policies.cancel_window_hours === 1 ? 'hora' : 'horas'} antes)` : ''} tu cita, entra al portal con tu correo.</> : 'Si necesitas cambiar o cancelar tu cita, entra al portal si ya tienes cuenta o comunícate con la sede.'}
              {!portalInfo?.email ? '' : portalInfo.first_access === 'link' ? ' Si es tu primera vez aquí, te llegará un enlace para crear tu contraseña. Si ya tenías cuenta, entra con la de siempre.'
                : portalInfo.first_access === 'document' ? ' Si es tu primera vez aquí, tu contraseña es el número de documento que escribiste; luego te pediremos crear una propia. Si ya tenías cuenta, entra con la de siempre.'
                : ' Si es tu primera vez, entra con «¿Olvidaste tu contraseña?» para crear una.'}
            </p>
          </div>
        ) : (
          <p className="text-xs text-slate-500 bg-slate-50 border border-slate-200/70 rounded-xl px-4 py-3">
            {done.status === 'confirmed'
              ? 'Tu cita quedó confirmada.'
              : 'Tu cita quedó pendiente: confirma tu asistencia desde "Mis citas" cuando lo tengas claro.'}
            {policies.cancel_allowed && ` Puedes cambiarla o cancelarla hasta ${policies.cancel_window_hours} ${policies.cancel_window_hours === 1 ? 'hora' : 'horas'} antes.`}
          </p>
        )}
        {guest ? (
          <div className="flex flex-wrap justify-center gap-2">
            <a
              href={guest.demo ? '/demostracion' : '/login'}
              data-action="go-portal"
              className="px-5 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover transition-colors"
            >
              {guest.demo ? 'Volver a la demostración' : 'Entrar al portal'}
            </a>
            <button
              type="button"
              data-action="book-again"
              onClick={onDone}
              className="px-5 py-2.5 text-sm font-bold border border-slate-200 bg-white text-slate-700 rounded-xl hover:bg-slate-50 transition-colors"
            >
              Reservar otra cita
            </button>
          </div>
        ) : (
          <button
            type="button"
            data-action="done"
            onClick={onDone}
            className="px-5 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover transition-colors"
          >
            Ver mis citas
          </button>
        )}
      </section>
    );
  }

  const days = Array.from({ length: DAYS_PER_PAGE }, (_, i) => addDays(pageStart, i)).filter((day) => day <= lastDay);
  const times = availability?.times ?? [];
  const groups: [string, string[]][] = [
    ['Mañana', times.filter((t) => t < '12:00')],
    ['Tarde', times.filter((t) => t >= '12:00' && t < '18:00')],
    ['Noche', times.filter((t) => t >= '18:00')],
  ];
  const chosenProfessional = catalog.professionals.find((p) => p.id === professionalId);
  const chosenDependent = overview.dependents.items.find((d) => d.id === dependentId);

  return (
    <section className="bg-white rounded-3xl border border-slate-200/80 shadow-xs overflow-hidden" data-booking-step={step}>
      <header className="px-5 sm:px-6 pt-5 pb-4 border-b border-slate-100 space-y-3">
        <div className="flex items-center justify-between gap-3">
          <span className="text-[11px] font-bold text-slate-500 uppercase tracking-wider">
            {isReschedule ? `Cambiar cita ${reschedule!.code}` : 'Reservar cita'} · Paso {stepIndex + 1} de {steps.length}
          </span>
          {!guest && (
            <button type="button" onClick={onExit} className="text-xs font-bold text-brand-accent hover:text-brand-ink transition-colors">
              Salir
            </button>
          )}
        </div>
        <div className="flex gap-1.5">
          {steps.map((item, index) => (
            <span key={item} className={`h-1.5 flex-1 rounded-full ${index <= stepIndex ? 'bg-brand' : 'bg-slate-200'}`} />
          ))}
        </div>
        <h2 className="text-lg font-black text-brand-ink tracking-tight">{STEP_TITLES[step]}</h2>
      </header>

      <div className="px-5 sm:px-6 py-5 space-y-3">
        {step === 'who' && (
          <>
            {overview.dependents.items.map((item) => (
              <button key={item.id} type="button" data-dependent={item.name} aria-pressed={dependentId === item.id} onClick={() => setDependentId(item.id)} className={optionClass(dependentId === item.id)}>
                <span className="w-10 h-10 rounded-xl bg-amber-50 text-amber-700 flex items-center justify-center shrink-0"><PawPrint size={18} /></span>
                <span className="flex-1">
                  <span className="block text-sm font-bold text-slate-800">{item.name}</span>
                  {(item.species || item.breed) && <span className="block text-xs text-slate-500">{[item.species, item.breed].filter(Boolean).join(' · ')}</span>}
                </span>
              </button>
            ))}

            {!overview.dependents.required && (
              <button type="button" aria-pressed={dependentId === ''} onClick={() => setDependentId('')} className={optionClass(dependentId === '' && !addingPet)}>
                <span className="w-10 h-10 rounded-xl bg-slate-100 text-slate-600 flex items-center justify-center shrink-0"><UserRound size={18} /></span>
                <span className="text-sm font-bold text-slate-800">Para mí</span>
              </button>
            )}

            {addingPet ? (
              <div className="p-4 rounded-2xl border border-slate-200 bg-slate-50 space-y-3" data-new-dependent>
                <span className="block text-sm font-bold text-slate-800">Registrar {vocab.dependent.toLowerCase()}</span>
                <input type="text" maxLength={150} aria-label="Nombre" placeholder="Nombre" className={inputClass} value={pet.name} onChange={(e) => setPet({ ...pet, name: e.target.value })} />
                <input type="text" maxLength={80} aria-label="Especie" placeholder="Especie (opcional). Ej. Perro" className={inputClass} value={pet.species} onChange={(e) => setPet({ ...pet, species: e.target.value })} />
                <div className="flex justify-end gap-2">
                  {overview.dependents.items.length > 0 && (
                    <button type="button" onClick={() => setAddingPet(false)} className="px-4 py-2 text-sm font-semibold border border-slate-200 bg-white text-slate-600 rounded-xl hover:bg-slate-50">
                      Cancelar
                    </button>
                  )}
                  <button
                    type="button"
                    data-action="save-dependent"
                    disabled={savingPet || !pet.name.trim()}
                    onClick={savePet}
                    className="px-4 py-2 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover transition-colors disabled:opacity-50"
                  >
                    {savingPet ? 'Guardando...' : 'Guardar'}
                  </button>
                </div>
              </div>
            ) : (
              <button type="button" data-action="add-dependent" onClick={() => setAddingPet(true)} className="inline-flex items-center gap-1.5 text-sm font-bold text-brand-accent hover:text-brand-ink transition-colors">
                <Plus size={15} /> Registrar otro
              </button>
            )}
          </>
        )}

        {step === 'service' && catalog.services.length > 4 && (
          <div className="space-y-2.5" data-service-tools>
            <label className="relative block">
              <span className="sr-only">Buscar servicio</span>
              <Search size={15} className="absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-500" aria-hidden="true" />
              <input
                type="search"
                data-service-search
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                placeholder="Buscar servicio"
                autoComplete="off"
                className={`${inputClass} pl-10`}
              />
            </label>
            {categories.length > 1 && (
              <div className="flex gap-1.5 overflow-x-auto select-scroll pb-1" role="group" aria-label="Categorías">
                {[['', 'Todos'], ...categories.map((c) => [c, c])].map(([value, label]) => (
                  <button
                    key={value || 'all'}
                    type="button"
                    data-category={value || 'all'}
                    aria-pressed={category === value}
                    onClick={() => setCategory(value)}
                    className={`shrink-0 px-3 py-1.5 text-xs font-bold rounded-full border transition-colors ${
                      category === value ? 'bg-brand border-brand text-white' : 'bg-white border-slate-200 text-slate-600 hover:border-brand-accent'
                    }`}
                  >
                    {label}
                  </button>
                ))}
              </div>
            )}
          </div>
        )}

        {step === 'service' && catalog.services.length > 0 && shownServices.length === 0 && (
          <p className="text-sm text-slate-500" data-no-services>No hay servicios con ese nombre. Prueba con otra palabra o elige «Todos».</p>
        )}

        {step === 'service' && (
          catalog.services.length === 0
            ? <p className="text-sm text-slate-500">Por ahora no hay servicios para reservar en línea. Comunícate con la sede.</p>
            : shownServices.map((item) => (
              <button
                key={item.id}
                type="button"
                data-service={item.name}
                aria-pressed={serviceId === item.id}
                onClick={() => { setServiceId(item.id); setProfessionalId(''); setTime(''); }}
                className={optionClass(serviceId === item.id)}
              >
                <span className="flex-1 min-w-0">
                  <span className="flex items-center gap-2 text-sm font-bold text-slate-800">
                    {item.name}
                    {item.is_virtual && <span title="Por videollamada"><Video size={14} className="text-brand-accent" /></span>}
                  </span>
                  <span className="flex items-center gap-1.5 text-xs text-slate-500 mt-0.5">
                    <Clock size={12} /> {item.duration_minutes} min{item.category ? ` · ${item.category}` : ''}{item.is_virtual ? ' · En línea' : ''}
                  </span>
                  {item.description && <span className="block text-xs text-slate-500 mt-0.5 line-clamp-2">{item.description}</span>}
                  {item.package && (
                    <span className="block text-xs font-semibold text-emerald-700 mt-1" data-service-package>Con tu paquete {item.package.name}: {item.package.available === 1 ? 'te queda 1 sesión por reservar' : `te quedan ${item.package.available} sesiones por reservar`}.</span>
                  )}
                  {item.needs_deposit && (
                    <span className="block text-xs font-medium text-brand-accent mt-1" data-service-deposit>
                      {!branchId && item.deposit_label?.includes('%') && Object.keys(item.deposit_amounts ?? {}).length > 0
                        ? `Se reserva pagando un adelanto del ${item.deposit_label} del precio de la sede.`
                        : `Se reserva pagando un adelanto de ${money(depositOf(item))}${item.deposit_label?.includes('%') ? ` (${item.deposit_label})` : ''}.`}
                    </span>
                  )}
                </span>
                <span className="text-sm font-extrabold text-brand-ink shrink-0" data-service-price>{listPrice(item)}</span>
              </button>
            ))
        )}

        {step === 'branch' && catalog.branches.filter((item) => (!service?.branch_ids?.length || service.branch_ids.includes(item.id)) && (!service?.staffed_branch_ids || service.staffed_branch_ids.includes(item.id))).map((item) => (
          <button key={item.id} type="button" data-branch={item.name} aria-pressed={branchId === item.id} onClick={() => { setBranchId(item.id); setProfessionalId(''); setTime(''); }} className={optionClass(branchId === item.id)}>
            <span className="flex-1 min-w-0">
              <span className="block text-sm font-bold text-slate-800">{item.name}</span>
              {item.address && <span className="block text-xs text-slate-500 mt-0.5" data-branch-address>{item.address}</span>}
              {item.hours && <span className="block text-xs text-slate-500 mt-0.5" data-branch-hours>Atiende: {item.hours}</span>}
            </span>
            {service && Object.keys(service.branch_prices ?? {}).length > 0 && (
              <span className="text-sm font-extrabold text-brand-ink shrink-0" data-branch-price>{money(Number(service.branch_prices?.[item.id] ?? service.price))}</span>
            )}
          </button>
        ))}

        {step === 'professional' && (
          <>
            <button type="button" data-professional="any" aria-pressed={professionalId === ''} onClick={() => { setProfessionalId(''); setTime(''); }} className={optionClass(professionalId === '')}>
              <span className="w-10 h-10 rounded-xl bg-slate-100 text-slate-600 flex items-center justify-center shrink-0"><Search size={18} /></span>
              <span>
                <span className="block text-sm font-bold text-slate-800">Cualquiera disponible</span>
                <span className="block text-xs text-slate-500">Verás más horarios para elegir</span>
              </span>
            </button>
            {professionals.map((item) => (
              <button key={item.id} type="button" data-professional={item.display_name} aria-pressed={professionalId === item.id} onClick={() => { setProfessionalId(item.id); setTime(''); }} className={optionClass(professionalId === item.id)}>
                <span className="w-10 h-10 rounded-xl bg-brand-soft/20 text-brand-ink flex items-center justify-center shrink-0"><UserRound size={18} /></span>
                <span className="flex-1 min-w-0">
                  <span className="block text-sm font-bold text-slate-800">{item.display_name}</span>
                  {item.bio && <span className="block text-xs text-slate-500 mt-0.5 line-clamp-2" data-professional-bio>{item.bio}</span>}
                </span>
              </button>
            ))}
          </>
        )}

        {step === 'when' && (
          <div className="space-y-4">
            <div className="flex items-center gap-1.5">
              <button
                type="button"
                title="Días anteriores"
                disabled={pageStart <= todayISO()}
                onClick={() => setPageStart(addDays(pageStart, -DAYS_PER_PAGE) < todayISO() ? todayISO() : addDays(pageStart, -DAYS_PER_PAGE))}
                className="p-2 rounded-xl border border-slate-200 text-slate-600 hover:bg-slate-50 disabled:opacity-30 shrink-0"
              >
                <ChevronLeft size={16} />
              </button>
              <div className="flex-1 grid grid-cols-7 gap-1.5 max-sm:flex max-sm:overflow-x-auto max-sm:min-w-0" data-days>
                {days.map((day) => {
                  const info = dayCounts[day];
                  const empty = info ? info.free === 0 : false;
                  const label = !info ? formatDate(day, { month: 'short' }).replace('.', '') : info.free > 0 ? `${info.free} ${info.free === 1 ? 'libre' : 'libres'}` : info.holiday ? 'Feriado' : info.state === 'closed' ? 'Cerrado' : info.state === 'off' ? 'No atiende' :info.state === 'out' ? '—' : day === todayISO() ? 'Sin cupo' : 'Lleno';
                  return (
                    <button
                      key={day}
                      type="button"
                      data-day={day}
                      data-day-state={info?.state}
                      aria-pressed={date === day}
                      aria-label={`${formatDate(day)}: ${label}`}
                      disabled={empty && date !== day}
                      onClick={() => pickDate(day)}
                      className={`flex flex-col items-center py-2 rounded-xl border transition-colors disabled:cursor-not-allowed max-sm:shrink-0 max-sm:min-w-[3rem] max-sm:px-1 ${
                        date === day ? 'bg-brand border-brand text-white' : empty ? 'bg-slate-50 border-slate-200 text-slate-500' : 'bg-white border-slate-200 text-slate-700 hover:border-brand-accent'
                      }`}
                    >
                      <span className="text-[10px] font-semibold uppercase opacity-80">{formatDate(day, { weekday: 'short' }).replace('.', '')}</span>
                      <span className="text-lg font-black leading-tight">{day.slice(8, 10)}</span>
                      <span className={`text-[10px] leading-tight text-center ${info && info.free > 0 && date !== day ? 'text-emerald-700 font-bold' : 'opacity-80'}`}>{label}</span>
                    </button>
                  );
                })}
              </div>
              <button
                type="button"
                title="Días siguientes"
                disabled={addDays(pageStart, DAYS_PER_PAGE) > lastDay}
                onClick={() => setPageStart(addDays(pageStart, DAYS_PER_PAGE))}
                className="p-2 rounded-xl border border-slate-200 text-slate-600 hover:bg-slate-50 disabled:opacity-30 shrink-0"
              >
                <ChevronRight size={16} />
              </button>
            </div>

            <p className="text-sm font-semibold text-slate-700 first-letter:uppercase">{formatDate(date)}</p>

            {loadingTimes ? (
              <p className="flex items-center gap-2 text-sm text-slate-500"><Loader2 size={15} className="animate-spin" /> Buscando horarios...</p>
            ) : times.length === 0 ? (
              <div className="p-4 rounded-2xl bg-slate-50 border border-slate-200 space-y-3" data-no-times>
                <p className="text-sm text-slate-600" data-holiday-note={(availability?.holiday ?? dayCounts[date]?.holiday) ? '' : undefined}>{(availability?.holiday ?? dayCounts[date]?.holiday) ? `Es feriado (${availability?.holiday ?? dayCounts[date]?.holiday}): ese día no se atiende.` : 'No hay horarios libres este día.'}</p>
                <button
                  type="button"
                  data-action="next-day"
                  disabled={searching}
                  onClick={findNextDay}
                  className="inline-flex items-center gap-2 px-4 py-2 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover transition-colors disabled:opacity-50"
                >
                  {searching ? <Loader2 size={15} className="animate-spin" /> : <Search size={15} />}
                  {searching ? 'Buscando...' : 'Buscar el próximo día con horarios'}
                </button>
              </div>
            ) : (
              <div className="space-y-3" data-times>
                {groups.filter(([, list]) => list.length > 0).map(([label, list]) => (
                  <div key={label}>
                    <span className="block text-[11px] font-bold text-slate-500 uppercase tracking-wider mb-1.5">{label}</span>
                    <div className="grid grid-cols-4 sm:grid-cols-6 gap-1.5">
                      {list.map((slot) => (
                        <button
                          key={slot}
                          type="button"
                          data-time={slot}
                          aria-pressed={time === slot}
                          onClick={() => { setTime(slot); setError(''); }}
                          className={`py-2 text-sm font-semibold rounded-xl border transition-colors ${
                            time === slot ? 'bg-brand border-brand text-white' : 'bg-white border-slate-200 text-slate-700 hover:border-brand-accent'
                          }`}
                        >
                          {slot}
                          {!service?.package && availability?.offers?.[slot]?.off_peak_percent ? <span data-slot-offer className={`block text-[11px] font-bold leading-tight ${time === slot ? 'text-white' : 'text-emerald-700'}`}>−{availability.offers[slot].off_peak_percent}%</span> : null}
                        </button>
                      ))}
                    </div>
                  </div>
                ))}
                {offerHere?.off_peak_percent ? <p role="status" data-offer-chosen className="text-sm font-semibold text-slate-700">A las {time} pagas <OfferPrice price={offerHere.price} listPrice={offerHere.list_price} percent={offerHere.off_peak_percent} /></p> : null}
              </div>
            )}

            {!isReschedule && !guest && !loadingTimes && policies.waitlist_enabled !== false && (
              times.length > 0 && !waitOpen ? (
                <button type="button" data-action="open-waitlist" data-waitlist-link onClick={() => setWaitOpen(true)} className="text-xs font-semibold text-slate-500 hover:text-brand-ink underline underline-offset-2">
                  ¿Ningún horario te sirve? Avísame si se libera otro
                </button>
              ) : (
              <div className="p-4 rounded-2xl border border-dashed border-slate-300 bg-white space-y-3" data-waitlist-box>
                {!waitOpen ? (
                  <div className="flex flex-wrap items-center justify-between gap-3">
                    <p className="text-sm text-slate-600">
                      <span className="font-bold text-brand-ink">¿Ningún horario te sirve?</span> Anótate en la lista de espera y te mostraremos los horarios que se liberen.
                    </p>
                    <button
                      type="button"
                      data-action="open-waitlist"
                      onClick={() => setWaitOpen(true)}
                      className="inline-flex items-center gap-2 px-4 py-2 text-sm font-bold text-brand-ink bg-white border border-slate-300 rounded-xl hover:border-brand-accent transition-colors"
                    >
                      <Hourglass size={15} className="text-brand-accent" /> Anotarme en la lista de espera
                    </button>
                  </div>
                ) : (
                  <>
                    <p className="text-sm font-bold text-brand-ink">Lista de espera para {service?.name}</p>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                      <Select
                        label="¿A qué hora te sirve?"
                        clearable={false}
                        value={waitTime}
                        onChange={(e) => setWaitTime(String(e.target.value))}
                        options={[
                          { value: 'any', label: 'A cualquier hora' },
                          { value: 'morning', label: 'Por la mañana (hasta la 1 p. m.)' },
                          { value: 'afternoon', label: 'Por la tarde (desde la 1 p. m.)' },
                          { value: 'custom', label: 'Entre dos horas que yo elijo' },
                          { value: 'days', label: 'Solo algunos días de la semana' },
                        ]}
                      />
                      <Select
                        label="¿Hasta cuándo te sirve?"
                        placeholder="Sin fecha límite"
                        value={waitDays}
                        onChange={(e) => setWaitDays(String(e.target.value))}
                        options={[
                          { value: '7', label: 'Solo esta semana (7 días)' },
                          { value: '14', label: 'Las próximas 2 semanas' },
                          { value: '30', label: 'El próximo mes' },
                        ]}
                      />
                    </div>
                    {waitTime === 'days' && (
                      <div className="space-y-2" data-wait-week>
                        <div className="flex flex-wrap gap-1.5">
                          {WEEK.map(([day, label]) => (
                            <button
                              key={day}
                              type="button"
                              data-wait-day={day}
                              aria-pressed={day in waitWeek}
                              onClick={() => setWaitWeek((current) => {
                                const next = { ...current };
                                if (day in next) delete next[day]; else next[day] = 'any';
                                return next;
                              })}
                              className={`px-3 py-1.5 text-xs font-semibold rounded-lg border transition-colors ${day in waitWeek ? 'border-brand bg-brand text-white' : 'border-slate-200 text-slate-600 hover:border-slate-300'}`}
                            >
                              {label}
                            </button>
                          ))}
                        </div>
                        {WEEK.filter(([day]) => day in waitWeek).map(([day, label]) => (
                          <div key={day} className="grid grid-cols-[6rem_1fr] items-center gap-2" data-wait-day-part={day}>
                            <span className="text-xs font-semibold text-slate-700">{label}</span>
                            <Select
                              ariaLabel={`Hora que te sirve el ${label.toLowerCase()}`}
                              clearable={false}
                              value={waitWeek[day]}
                              onChange={(e) => setWaitWeek((current) => ({ ...current, [day]: String(e.target.value) }))}
                              options={[
                                { value: 'any', label: 'A cualquier hora' },
                                { value: 'morning', label: 'Por la mañana' },
                                { value: 'afternoon', label: 'Por la tarde' },
                              ]}
                            />
                          </div>
                        ))}
                      </div>
                    )}
                    {waitTime === 'custom' && (
                      <div className="grid grid-cols-2 gap-3" data-wait-range>
                        <div>
                          <label className="block text-xs text-slate-500 mb-1" htmlFor="portal-wait-from">Desde las</label>
                          <TimeField id="portal-wait-from" value={waitFrom} onChange={setWaitFrom} />
                        </div>
                        <div>
                          <label className="block text-xs text-slate-500 mb-1" htmlFor="portal-wait-to">Hasta las</label>
                          <TimeField id="portal-wait-to" value={waitTo} onChange={setWaitTo} />
                        </div>
                      </div>
                    )}
                    <p className="text-xs text-slate-500">
                      {professionalId ? 'Esperarás un horario con quien elegiste.' : `Te servirá un horario con cualquier ${vocab.pro.toLowerCase()}.`} Lo verás en "Mis citas" apenas haya uno libre.
                    </p>
                    <div className="flex flex-wrap gap-2">
                      <button
                        type="button"
                        data-action="join-waitlist"
                        disabled={savingWait}
                        onClick={joinWaitlist}
                        className="inline-flex items-center gap-2 px-4 py-2 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover transition-colors disabled:opacity-50"
                      >
                        {savingWait ? <Loader2 size={15} className="animate-spin" /> : <Hourglass size={15} />} Anotarme
                      </button>
                      <button type="button" onClick={() => setWaitOpen(false)} className="px-4 py-2 text-sm font-bold text-slate-600 hover:text-brand-ink transition-colors">
                        Mejor no
                      </button>
                    </div>
                  </>
                )}
              </div>
              )
            )}
          </div>
        )}

        {step === 'review' && (
          <div className="space-y-4">
            {hold && (
              <p data-slot-held className="flex items-start gap-2 text-xs font-medium text-brand-ink bg-brand-soft/20 rounded-xl px-3 py-2">
                <Clock size={14} className="shrink-0 mt-0.5" />
                Te guardamos este horario hasta las {clockTime(hold.held_until)}. Termina tu reserva antes de esa hora para no perderlo.
              </p>
            )}
            <dl className="rounded-2xl border border-slate-200 divide-y divide-slate-100" data-summary>
              {([
                ['Servicio', reschedule?.service?.name ?? service?.name, 'service'],
                ['A nombre de', guest ? `${you.first_name} ${you.last_name}`.trim() : null, 'you'],
                [vocab.dependent, isReschedule ? reschedule?.dependent?.name : guest ? you.dependent_name.trim() : chosenDependent?.name, guest ? 'you' : 'who'],
                ['Fecha', formatDate(date), 'when'],
                ['Hora', time, null],
                [vocab.pro, chosenProfessional?.display_name ?? 'Cualquiera disponible', 'professional'],
                ['Sede', catalog.branches.find((b) => b.id === branchId)?.name, 'branch'],
                ['Precio', offerHere ? <OfferPrice price={offerHere.price} listPrice={offerHere.list_price} percent={offerHere.off_peak_percent} /> : service ? money(priceHere) : reschedule ? money(reschedule.price) : null, null],
              ] as [string, ReactNode, Step | null][]).filter(([, value]) => value).map(([label, value, target]) => (
                <div key={label} className="flex items-center justify-between gap-3 px-4 py-3">
                  <dt className="text-xs font-bold text-slate-500 uppercase tracking-wider">{label}</dt>
                  <dd className="flex items-center gap-3 text-sm font-semibold text-slate-800 text-right first-letter:uppercase">
                    <span>{value}</span>
                    {target && steps.includes(target) && target !== 'review' && (
                      <button type="button" data-change={target} onClick={() => goTo(target)} className="text-xs font-bold text-brand-accent hover:text-brand-ink shrink-0">
                        Cambiar
                      </button>
                    )}
                  </dd>
                </div>
              ))}
            </dl>

            {isReschedule ? (
              <p className="text-xs text-slate-500">
                Ahora tu cita es el {formatDate(dateOf(reschedule!.starts_at), { weekday: 'long', day: 'numeric', month: 'long' })} a las {timeOf(reschedule!.starts_at)}.
              </p>
            ) : (
              <textarea
                rows={2}
                maxLength={1000}
                aria-label="Comentario para la sede"
                placeholder="¿Algo que debamos saber? (opcional)"
                className={inputClass}
                value={notes}
                onChange={(e) => setNotes(e.target.value)}
              />
            )}

            {!isReschedule && service?.needs_deposit && (
              <div data-deposit-notice className="text-xs text-brand-ink bg-brand-soft/15 border border-brand-soft/50 rounded-xl px-4 py-3 space-y-1.5">
                <p>
                  {service.deposit_for_misses && <span className="block mb-1">Por inasistencias anteriores a citas reservadas en línea, esta reserva lleva un adelanto.</span>}
                  <span className="font-bold">Para reservar pagas {money(depositHere)} de adelanto ahora</span>; el resto ({money(Math.max(0, priceHere - depositHere))}) lo pagas en la sede.
                </p>
                <p>
                  Te apartamos el horario por 10 minutos mientras pagas, y tienes {policies.deposit_minutes ?? 30} minutos para pagar. Si demoras más de 10 minutos y otra persona toma ese horario, el link se anula y no se te cobra nada.
                </p>
              </div>
            )}

            {!isReschedule && service?.package && (
              <p data-package-notice className="text-xs text-emerald-900 bg-emerald-50 border border-emerald-200 rounded-xl px-4 py-3">
                <span className="font-bold">Esta cita usa tu paquete {service.package.name}: no pagas nada ahora.</span> La sesión se descuenta cuando te atiendan.
              </p>
            )}

            {policies.pay_before_service && !service?.needs_deposit && !service?.package && (
              <p data-pay-notice className="text-xs text-brand-ink bg-brand-soft/15 border border-brand-soft/50 rounded-xl px-4 py-3">
                {service?.is_virtual ? (
                  <><span className="font-bold">Esta atención es por videollamada y se paga antes de empezar.</span> Comunícate con la sede para coordinar el pago.</>
                ) : (
                  <>
                    <span className="font-bold">El pago se hace en la sede, antes de la atención.</span>{' '}
                    {(policies.arrive_minutes ?? 0) > 0 ? `Llega ${policies.arrive_minutes} ${policies.arrive_minutes === 1 ? 'minuto' : 'minutos'} antes de tu hora para pagar en recepción.` : 'Acércate a recepción al llegar.'}
                  </>
                )}
              </p>
            )}


            {(service?.is_virtual || (isReschedule && reschedule?.is_virtual)) && (
              <div data-virtual-notice className="flex items-start gap-2.5 text-xs text-brand-ink bg-brand-soft/15 border border-brand-soft/50 rounded-xl px-4 py-3">
                <Video size={16} className="shrink-0 mt-0.5 text-brand-accent" />
                <div className="space-y-1">
                  <p className="font-bold">Es una atención en línea, por videollamada.</p>
                  <p>El enlace para entrar te llega con la confirmación y lo verás en el portal, en &quot;Mis citas&quot;. Conéctate unos minutos antes desde tu celular o computadora, con cámara, micrófono y buena señal de internet, en un lugar tranquilo.</p>
                </div>
              </div>
            )}

            {date && time && (
              <CancelTimelineBox
                timeline={cancelTimeline({
                  policies,
                  startsAt: `${date}T${time}`,
                  price: priceHere,
                  deposit: !isReschedule && service?.needs_deposit ? { amount: depositHere, on_cancel: policies.deposit_on_cancel, refund_hours: policies.deposit_refund_hours ?? 24 } : isReschedule ? reschedule?.deposit ?? null : null,
                  contactPhone: overview.look?.contact?.phone ?? overview.look?.contact?.branches?.[0]?.phone ?? null,
                })}
                upcoming
              />
            )}

            <div data-policies-before className="text-xs text-slate-600 bg-slate-50 border border-slate-200/70 rounded-xl px-4 py-3 space-y-1.5">
              <p className="font-bold text-slate-700">Antes de confirmar</p>
              <ul className="list-disc pl-4 space-y-1">
                {policies.cancel_allowed && policies.reschedule_max > 0 && (
                  <li>Puedes cambiar la fecha {guest ? 'desde el portal' : 'desde aquí'} hasta {policies.reschedule_max === 1 ? '1 vez' : `${policies.reschedule_max} veces`}.</li>
                )}
                <li>{isReschedule ? (reschedule?.status === 'confirmed' ? 'Tu cita sigue confirmada con la nueva fecha.' : 'Tu cita sigue pendiente; podrás confirmarla tú desde el portal.') : policies.auto_confirm ? 'Tu cita queda confirmada al instante.' : 'Tu cita queda pendiente hasta que la sede la confirme; también podrás confirmarla tú desde el portal.'}</li>
              </ul>
            </div>
          </div>
        )}

        {step === 'you' && guest && (
          <GuestFields
            value={you}
            onChange={setYou}
            documentTypes={guest.documentTypes}
            dependents={overview.dependents}
            dependentLabel={vocab.dependent}
            privacyHtml={guest.privacyHtml}
            marketingText={guest.marketingText}
            matchByPhone={policies.dedupe_clients !== false}
            ask={guestAsk(policies)}
            heardFromOptions={policies.heard_from_options ?? []}
          />
        )}

        {guest?.captchaSiteKey && step === 'review' && <TurnstileBox siteKey={guest.captchaSiteKey} onToken={setCaptcha} onUnavailable={() => setCaptchaDown(true)} resetKey={captchaRound} />}

        {error && <p role="alert" className="text-sm text-red-600 bg-red-50 border border-red-100 rounded-xl px-3 py-2">{error}</p>}
      </div>

      <footer className="flex items-center justify-between gap-3 px-5 sm:px-6 py-4 border-t border-slate-100 bg-slate-50/60">
        {guest && stepIndex === 0 ? <span /> : (
          <button type="button" data-action="back" onClick={goBack} className="flex items-center gap-1.5 px-4 py-2.5 text-sm font-semibold border border-slate-200 bg-white text-slate-600 rounded-xl hover:bg-slate-50 transition-colors">
            <ArrowLeft size={15} /> {stepIndex === 0 ? 'Salir' : 'Atrás'}
          </button>
        )}
        {step === 'review' ? (
          <button
            type="button"
            data-action="submit"
            disabled={saving || Boolean(guest?.captchaSiteKey && !captcha && !captchaDown)}
            onClick={submit}
            className="flex items-center gap-2 px-5 py-2.5 text-sm font-bold bg-cta text-cta-on rounded-xl hover:bg-cta-hover transition-colors disabled:opacity-50"
          >
            <CalendarCheck size={16} /> {saving ? 'Guardando...' : isReschedule ? 'Cambiar mi cita' : service?.needs_deposit ? `Pagar adelanto de ${money(depositHere)}` : 'Reservar cita'}
          </button>
        ) : (
          <button
            type="button"
            data-action="next"
            disabled={!canContinue || holding}
            onClick={goNext}
            className="flex items-center gap-1.5 px-5 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover transition-colors disabled:opacity-40"
          >
            Continuar <ArrowRight size={15} />
          </button>
        )}
      </footer>
    </section>
  );
}
