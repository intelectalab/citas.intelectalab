'use client';

import Button from '@/app/components/common/Button';
import LoadFailed from '@/app/components/common/LoadFailed';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import { ErrorAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { useEffect, useMemo, useRef, useState } from 'react';
import { AlertTriangle, CalendarPlus, CalendarClock, CircleCheck, Info, RotateCcw, Wallet } from 'lucide-react';
import { api } from '@/lib/axios';
import { useAuth } from '@/hooks/useAuth';
import { useVocabulary } from '@/hooks/useVocabulary';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import Select from '@/app/components/common/Select';
import DateField from '@/app/components/common/DateField';
import TimeField from '@/app/components/common/TimeField';
import FormCustomer from '@/features/customers/components/FormCustomer';
import CustomerPicker, { type DraftCustomer } from '@/features/customers/components/CustomerPicker';
import OfferPrice from '@/app/components/common/OfferPrice';
import DayChips from './DayChips';
import QuickDependent from '@/features/customers/components/QuickDependent';
import QuickService from '@/features/services/components/QuickService';
import RepeatFields, { REPEAT_OFF, repeatPayload, type RepeatValue, type SeriesDate } from './RepeatFields';
import { apiError, dateOf, formatDate, formatDateTime, timeOf, todayISO, type Appointment, type AppointmentContext } from '../appointments';
import { formatMoney } from '@/lib/currency';
import QuickCustomer from './QuickCustomer';

import type { AgendaSchemas } from '@/types/panel';
export type CustomerOption = AgendaSchemas['CustomerOption'];

type CustomerNote = AgendaSchemas['CustomerNote'];

const NOTE_STYLES: Record<CustomerNote['tone'], string> = {
  bad: 'bg-rose-50 border-rose-200 text-rose-800',
  warn: 'bg-amber-50 border-amber-200 text-amber-800',
  ok: 'bg-emerald-50 border-emerald-200 text-emerald-800',
  info: 'bg-slate-50 border-slate-200 text-slate-700',
};

const NOTE_ICONS: Record<CustomerNote['kind'], typeof Info> = {
  alert: AlertTriangle,
  dependent_alert: AlertTriangle,
  debt: Wallet,
  no_show: AlertTriangle,
  package: CircleCheck,
  membership: CircleCheck,
};

const newRequestKey = (): string => {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') return crypto.randomUUID();
  const hex = Array.from({ length: 32 }, () => Math.floor(Math.random() * 16).toString(16)).join('');
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-4${hex.slice(13, 16)}-a${hex.slice(17, 20)}-${hex.slice(20, 32)}`;
};

type SlotGroup = AgendaSchemas['SlotGroup'];

interface AppointmentFormProps {
  isOpen: boolean;
  onClose: () => void;
  onSaved: (appointment: Appointment) => void;
  initial?: {
    date?: string; time?: string; professional_id?: string; branch_id?: string;
    customer?: CustomerOption; customer_dependent_id?: string; service_id?: string; recall_id?: string; recall_label?: string;
    waitlist_id?: string;
    origin_label?: string;
  };
  reschedule?: Appointment | null;
}


export default function AppointmentForm({ isOpen, onClose, onSaved, initial, reschedule }: AppointmentFormProps) {
  const { user, can } = useAuth();
  const vocab = useVocabulary();
  const dependents = user?.tenant?.dependents;
  const isReschedule = Boolean(reschedule);

  const [context, setContext] = useState<AppointmentContext | null>(null);
  const [addingDependent, setAddingDependent] = useState(false);
  const [serviceFormOpen, setServiceFormOpen] = useState(false);
  const [customerQuery, setCustomerQuery] = useState('');
  const [customer, setCustomer] = useState<CustomerOption | null>(null);
  const [draft, setDraft] = useState<DraftCustomer | null>(null);
  const [phoneOwner, setPhoneOwner] = useState<CustomerOption | null>(null);
  const [slotPro, setSlotPro] = useState('');
  const [offers, setOffers] = useState<NonNullable<AgendaSchemas['Availability']['offers']>>({});
  const [typing, setTyping] = useState(false);
  const [repeated, setRepeated] = useState(false);
  const skipFullDays = useRef(false);
  const focusSlots = useRef(false);
  const form = useRef<HTMLFormElement>(null);
  const repeatButton = useRef<HTMLButtonElement>(null);
  const [dependentId, setDependentId] = useState('');
  const [serviceId, setServiceId] = useState('');
  const [branchId, setBranchId] = useState('');
  const [professionalId, setProfessionalId] = useState('');
  const [date, setDate] = useState(todayISO());
  const [time, setTime] = useState('');
  const [notes, setNotes] = useState('');
  const [reason, setReason] = useState('');
  const [overrideReason, setOverrideReason] = useState('');

  const [slotGroups, setSlotGroups] = useState<SlotGroup[]>([]);
  const [slotsFor, setSlotsFor] = useState('');
  const [slotsFailed, setSlotsFailed] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [canForce, setCanForce] = useState(false);
  const [customerFormOpen, setCustomerFormOpen] = useState(false);
  const [quickOpen, setQuickOpen] = useState(false);
  const [customerSegments, setCustomerSegments] = useState<{ key: string; label: string }[]>([]);
  const [nextDays, setNextDays] = useState<{ date: string; count: number }[]>([]);
  const [busyNote, setBusyNote] = useState({ id: '', text: '' });
  const [waitlisted, setWaitlisted] = useState(false);
  const [waitlisting, setWaitlisting] = useState(false);
  const [customerNotes, setCustomerNotes] = useState<CustomerNote[]>([]);
  const [slotsVersion, setSlotsVersion] = useState(0);
  const [slotTaken, setSlotTaken] = useState('');
  const requestKey = useRef('');
  const [repeat, setRepeat] = useState<RepeatValue>(REPEAT_OFF);
  const [seriesDates, setSeriesDates] = useState<SeriesDate[] | null>(null);
  const [checkingSeries, setCheckingSeries] = useState(false);
  const [seriesResult, setSeriesResult] = useState<{ created: number; skipped: SeriesDate[]; label: string; first: Appointment } | null>(null);
  const [priceResult, setPriceResult] = useState<{ message: string; kept: boolean; appointment: Appointment } | null>(null);
  const waitlistOn = user?.tenant?.rules?.['waitlist.enabled'] !== false;

  useEffect(() => {
    if (!isOpen) return;

    requestKey.current = newRequestKey();
    setSlotTaken('');
    setError('');
    setCanForce(false);
    setWaitlisted(false);
    setCustomerFormOpen(false);
    setQuickOpen(false);
    setBusyNote({ id: '', text: '' });
    setOverrideReason('');
    setReason('');
    setCustomer(null);
    setDraft(null);
    setPhoneOwner(null);
    setSlotPro('');
    setOffers({});
    setTyping(false);
    setRepeated(false);
    skipFullDays.current = false;
    focusSlots.current = false;
    setCustomerQuery('');
    setDependentId('');
    setNotes('');
    setSlotGroups([]);
    setRepeat(REPEAT_OFF);
    setSeriesDates(null);
    setSeriesResult(null);
    setPriceResult(null);

    if (reschedule) {
      setServiceId(reschedule.service?.id ?? '');
      setBranchId(reschedule.branch?.id ?? '');
      setProfessionalId(reschedule.professional?.id ?? '');
      setDate(dateOf(reschedule.starts_at));
      setTime('');
    } else {
      setServiceId(initial?.service_id ?? '');
      if (initial?.customer) {
        setCustomer(initial.customer);
        setDependentId(initial.customer_dependent_id ?? (initial.customer.dependents?.length === 1 ? initial.customer.dependents[0].id : ''));
      }
      setBranchId(initial?.branch_id ?? '');
      setProfessionalId(initial?.professional_id ?? '');
      setDate(initial?.date ?? todayISO());
      setTime(initial?.time ?? '');
    }

    api.get<AgendaSchemas['AppointmentContext']>('/appointments/context')
      .then((res) => {
        const data: AppointmentContext = res.data;
        setContext(data);
        if (!reschedule && !initial?.branch_id) {
          setBranchId(data.branches[0]?.id ?? '');
        }
      })
      .catch((err) => setError(apiError(err, 'No se pudieron cargar los datos para agendar.')));
  }, [isOpen, reschedule, initial]);

  useEffect(() => {
    if (!isOpen || isReschedule || !customer) {
      setCustomerNotes([]);
      setCustomerSegments([]);
      return;
    }

    let active = true;
    api.get<AgendaSchemas['CustomerNotes']>('/appointments/customer-notes', { params: { customer_id: customer.id, ...(serviceId ? { service_id: serviceId } : {}), ...(dependentId ? { customer_dependent_id: dependentId } : {}) } })
      .then((res) => { if (active) { setCustomerNotes(res.data?.notes ?? []); setCustomerSegments(res.data?.segments ?? []); } })
      .catch(() => { if (active) { setCustomerNotes([]); setCustomerSegments([]); } });

    return () => { active = false; };
  }, [isOpen, isReschedule, customer, serviceId, dependentId]);

  const service = context?.services.find((s) => s.id === serviceId) ?? null;

  const professionals = useMemo(() => {
    if (!context) return [];
    return context.professionals.filter((p) =>
      (!branchId || p.branch_ids.length === 0 || p.branch_ids.includes(branchId)) &&
      (!service || service.professional_ids.length === 0 || service.professional_ids.includes(p.id)),
    );
  }, [context, branchId, service]);

  const slotsKey = isOpen && serviceId && branchId && date ? [serviceId, branchId, date, professionalId, reschedule?.id ?? '', slotsVersion].join('|') : '';
  const loadingSlots = slotsKey ? slotsFor !== slotsKey : Boolean(serviceId) && !context && !error;

  useEffect(() => {
    if (!isOpen || !serviceId || !branchId || !date) {
      setSlotGroups([]);
      setSlotsFor('');
      return;
    }

    let active = true;
    api.get<AgendaSchemas['Availability']>('/appointments/availability', {
      params: {
        service_id: serviceId,
        branch_id: branchId,
        date,
        ...(professionalId ? { professional_id: professionalId } : {}),
        ...(reschedule ? { ignore_id: reschedule.id } : {}),
        with_busy: 1,
      },
    })
      .then((res) => {
        if (!active) return;
        const groups = res.data?.professionals ?? [];
        const later = res.data?.next_days ?? [];
        const free = groups.some((group) => group.slots.length > 0);
        setSlotGroups(groups);
        setNextDays(later);
        setOffers(res.data?.offers ?? {});
        setSlotsFailed(false);
        setBusyNote({ id: '', text: '' });
        if (skipFullDays.current) {
          skipFullDays.current = false;
          if (!free && later[0]) {
            setDate(later[0].date);
            return;
          }
        }
        if (!free) focusSlots.current = false;
      })
      .catch(() => { if (!active) return; setSlotGroups([]); setNextDays([]); setOffers({}); setSlotsFailed(true); })
      .finally(() => { if (active) setSlotsFor(slotsKey); });

    return () => { active = false; };
  }, [isOpen, serviceId, branchId, date, professionalId, reschedule, slotsVersion, slotsKey]);

  useEffect(() => {
    if (!focusSlots.current || loadingSlots || slotGroups.every((group) => group.slots.length === 0)) return;
    focusSlots.current = false;
    form.current?.querySelector<HTMLButtonElement>('[data-slots] button[aria-pressed]')?.focus();
  }, [loadingSlots, slotGroups]);

  const lastService = !isReschedule && customer ? customer.last_service ?? null : null;
  const lastOption = lastService ? context?.services.find((s) => s.id === lastService.service_id) ?? null : null;
  const lastBranch = lastService && context?.branches.some((b) => b.id === lastService.branch_id) ? lastService.branch_id : branchId;
  const lastPro = lastService && !(initial?.time && initial.professional_id)
    ? context?.professionals.find((p) => p.id === lastService.professional_id
      && (p.branch_ids.length === 0 || p.branch_ids.includes(lastBranch))
      && (!lastOption?.professional_ids.length || lastOption.professional_ids.includes(p.id))) ?? null
    : null;
  const canRepeatLast = Boolean(lastOption && !repeated && !initial?.service_id && (!lastOption.branch_ids?.length || lastOption.branch_ids.includes(lastBranch)));
  const customerKey = customer?.id ?? '';

  useEffect(() => {
    if (canRepeatLast && customerKey && !initial?.customer) repeatButton.current?.focus({ preventScroll: true });
  }, [canRepeatLast, customerKey, initial]);

  useEffect(() => {
    if (!isOpen || isReschedule || !customer || customer.last_service !== undefined) return;
    let active = true;
    const found = customer;
    api.get<{ data: CustomerOption[] }>('/customers', { params: { pick: 1, search: found.code } })
      .then((res) => {
        const row = (res.data?.data ?? []).find((item) => item.id === found.id);
        if (active) setCustomer((current) => (current?.id === found.id ? { ...current, last_service: row?.last_service ?? null, last_visit_at: row?.last_visit_at ?? null } : current));
      })
      .catch(() => undefined);
    return () => { active = false; };
  }, [isOpen, isReschedule, customer]);

  const repeatLast = () => {
    if (!lastService || !lastOption) return;
    if (!initial?.time) {
      setBranchId(lastBranch);
      setTime('');
      skipFullDays.current = true;
    }
    if (lastPro) setProfessionalId(lastPro.id);
    setServiceId(lastOption.id);
    setSlotPro('');
    if (lastService.dependent_id && customer?.dependents?.some((d) => d.id === lastService.dependent_id)) setDependentId(lastService.dependent_id);
    setCanForce(false);
    setError('');
    setRepeated(true);
    focusSlots.current = true;
  };

  const pickDay = (value: string) => {
    setDate(value);
    setTime('');
    setSlotPro('');
    setCanForce(false);
  };

  const proId = professionalId || slotPro;
  const pickedGroup = slotGroups.find((group) => group.professional.id === proId && group.slots.includes(time));
  const offer = time ? offers[time] : undefined;
  const basePrice = service ? service.branch_prices?.[branchId] ?? service.price : null;
  const showTime = typing || Boolean(time && !loadingSlots && !pickedGroup);

  const pickSlot = (slotProfessionalId: string, slot: string) => {
    setSlotPro(slotProfessionalId);
    setTyping(false);
    setTime(slot);
    setError('');
    setSlotTaken('');
    setCanForce(false);
  };

  const who = () => (customer || !draft ? { customer_id: customer?.id, customer_dependent_id: dependentId || null } : { new_customer: draft });

  const phoneTaken = (err: any): boolean => {
    const data = err?.response?.data;
    if (data?.code !== 'CUSTOMER_PHONE_TAKEN' || !data.customer) return false;
    setPhoneOwner(data.customer);
    return true;
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');

    if (!isReschedule && !customer && !draft) return setError(`Elige ${vocab.pick('client', 'un', 'una')} ${vocab.client.toLowerCase()}.`);
    if (!serviceId) return setError('Elige un servicio.');
    if (!proId) return setError(`Elige ${vocab.pick('pro', 'un', 'una')} ${vocab.pro.toLowerCase()} o uno de los horarios libres.`);
    if (!time) return setError('Elige una hora.');

    if (repeating) {
      try {
        setSaving(true);
        const res = await api.post('/appointments/series', seriesBody());
        const skipped: SeriesDate[] = (res.data?.skipped ?? []).map((d: { date: string; reason: string }) => ({ date: d.date, ok: false, reason: d.reason }));
        if (skipped.length === 0) {
          onSaved(res.data.first);
          onClose();
          return;
        }
        setSeriesResult({ created: res.data.created?.length ?? 0, skipped, label: res.data.label ?? '', first: res.data.first });
      } catch (err: any) {
        if (phoneTaken(err)) return;
        const skipped = err?.response?.data?.skipped;
        if (Array.isArray(skipped)) setSeriesDates(skipped.map((d: { date: string; reason: string }) => ({ date: d.date, ok: false, reason: d.reason })));
        setError(apiError(err, 'No se pudieron agendar las citas.'));
      } finally {
        setSaving(false);
      }
      return;
    }

    const startsAt = `${date}T${time}`;
    const force = canForce && overrideReason.trim() ? { override_reason: overrideReason.trim() } : {};

    try {
      setSaving(true);
      const res = reschedule
        ? await api.post(`/appointments/${reschedule.id}/reschedule`, {
            starts_at: startsAt,
            professional_id: proId,
            branch_id: branchId,
            reason: reason.trim() || null,
            ...force,
          })
        : await api.post('/appointments', {
            ...who(),
            service_id: serviceId,
            professional_id: proId,
            branch_id: branchId,
            starts_at: startsAt,
            notes: notes.trim() || null,
            request_key: requestKey.current,
            ...(initial?.recall_id ? { recall_id: initial.recall_id } : {}),
            ...(initial?.waitlist_id ? { waitlist_id: initial.waitlist_id } : {}),
            ...force,
          });

      if (reschedule && res.data?.price_change?.message) {
        setPriceResult({ message: res.data.price_change.message, kept: Boolean(res.data.price_change.kept), appointment: res.data });
        return;
      }
      onSaved(res.data);
      onClose();
    } catch (err: any) {
      if (phoneTaken(err)) return;
      const data = err?.response?.data;
      const taken = data?.code === 'SLOT_TAKEN'
        || (data?.code === 'SLOT_UNAVAILABLE' && (data?.reasons ?? []).some((r: { code: string }) => r.code === 'DOUBLE_BOOKING'));
      if (taken) {
        setSlotTaken(`Las ${time} de ese día se acaban de ocupar. Te mostramos otra vez los horarios libres: elige otro. Lo demás que llenaste se mantiene.`);
        setTime('');
        setSlotPro('');
        setCanForce(false);
        focusSlots.current = true;
        setSlotsVersion((v) => v + 1);
        return;
      }
      setError(apiError(err, 'No se pudo guardar la cita.'));
      setCanForce(Boolean(data?.code === 'SLOT_UNAVAILABLE' && data?.overridable && context?.can_override));
    } finally {
      setSaving(false);
    }
  };

  const seriesBody = () => ({
    ...who(),
    service_id: serviceId,
    professional_id: proId,
    branch_id: branchId,
    starts_at: `${date}T${time}`,
    notes: notes.trim() || null,
    ...repeatPayload(repeat),
  });

  const checkSeries = async () => {
    setError('');
    if ((!customer && !draft) || !serviceId || !proId || !time) return setError(`Elige ${vocab.client.toLowerCase()}, servicio, ${vocab.pro.toLowerCase()} y hora para revisar las fechas.`);
    try {
      setCheckingSeries(true);
      const res = await api.post('/appointments/series', { ...seriesBody(), preview: true });
      setSeriesDates(res.data?.dates ?? []);
    } catch (err) {
      if (phoneTaken(err)) return;
      setError(apiError(err, 'No se pudieron revisar las fechas.'));
    } finally {
      setCheckingSeries(false);
    }
  };

  const addToWaitlist = async () => {
    if (!customer || !serviceId || !branchId) return;

    try {
      setWaitlisting(true);
      setError('');
      await api.post('/waitlist', {
        customer_id: customer.id,
        customer_dependent_id: dependentId || null,
        service_id: serviceId,
        branch_id: branchId,
        professional_id: professionalId || null,
        date_from: date,
        notes: notes.trim() || null,
      });
      setWaitlisted(true);
    } catch (err) {
      setError(apiError(err, 'No se pudo anotar en la lista de espera.'));
    } finally {
      setWaitlisting(false);
    }
  };

  const chooseCustomer = (option: CustomerOption) => {
    setCustomer(option);
    setDraft(null);
    setPhoneOwner(null);
    setRepeated(false);
    setDependentId(option.dependents?.length === 1 ? option.dependents[0].id : '');
    setError('');
  };

  const canRepeat = !isReschedule && !initial?.waitlist_id && !initial?.recall_id;
  const repeating = canRepeat && repeat.on;
  const hasSlots = slotGroups.some((group) => group.slots.length > 0);
  const formId = 'appointment-form';

  return (
    <>
    <FormDrawer
      isOpen={isOpen}
      onClose={customerFormOpen || quickOpen ? () => {} : priceResult ? () => { onSaved(priceResult.appointment); onClose(); } : onClose}
      title={reschedule ? `Reprogramar cita ${reschedule.code}` : 'Nueva cita'}
      subtitle={reschedule
        ? `${reschedule.customer?.name ?? ''} · ${reschedule.service?.name ?? ''} · ahora: ${formatDateTime(reschedule.starts_at)}`
        : initial?.recall_label ? `Control: ${initial.recall_label}` : initial?.origin_label ?? 'Elige a quién se atiende, el servicio y un horario libre'}
      icon={reschedule ? <CalendarClock size={20} /> : <CalendarPlus size={20} />}
    >
      <div className="flex flex-col h-full justify-between">
        <form ref={form} id={formId} onSubmit={handleSubmit} className="space-y-4 overflow-y-auto flex-1 pr-1 pb-4">
          {!isReschedule && (
            <div>
              <CustomerPicker
                value={customer}
                active={isOpen}
                focusOnOpen
                draft={draft}
                onDraft={(next) => { setDraft(next); setPhoneOwner(null); setError(''); if (next) { setCustomer(null); setDependentId(''); } }}
                onChange={(picked) => { if (picked) chooseCustomer(picked); else { setCustomer(null); setDependentId(''); } }}
                onCreate={(text) => { setCustomerQuery(text); setQuickOpen(true); }}
                details={customerSegments.length > 0 ? (
                  <span className="flex flex-wrap gap-1 mt-1" data-customer-segments>
                    {customerSegments.map((segment) => (
                      <span key={segment.key} className="px-1.5 py-0.5 rounded-full bg-brand-soft/25 text-brand-ink text-[10px] font-bold">{segment.label}</span>
                    ))}
                  </span>
                ) : undefined}
              />
              {phoneOwner && draft && (
                <div role="alert" data-phone-taken className="mt-2 border border-amber-200 bg-amber-50 rounded-lg px-3 py-2.5 space-y-2">
                  <p className="text-sm text-amber-800">Ese celular ya es de <strong>{phoneOwner.first_name} {phoneOwner.last_name}</strong>.</p>
                  <div className="flex flex-wrap gap-2">
                    <button type="button" data-use-known onClick={() => chooseCustomer(phoneOwner)} className="px-3 py-2 text-sm font-bold rounded-lg bg-brand text-white hover:bg-brand-hover">Usar a {phoneOwner.first_name}</button>
                    <button type="button" onClick={() => { setDraft({ ...draft, same_phone: true }); setPhoneOwner(null); }} className="px-3 py-2 text-sm font-semibold rounded-lg border border-slate-200 bg-white text-slate-700 hover:bg-slate-50">Es otra persona</button>
                  </div>
                </div>
              )}
              {canRepeatLast && lastService && (
                <button ref={repeatButton} type="button" data-repeat-last onClick={repeatLast} className="mt-2 w-full min-h-[44px] flex items-center gap-2 px-3.5 py-2.5 text-left text-sm font-semibold text-brand-ink border border-brand-accent/50 bg-brand-soft/15 rounded-lg hover:bg-brand-soft/30 transition-colors">
                  <RotateCcw size={16} className="shrink-0" aria-hidden="true" />
                  <span>Repetir lo último: {lastService.service_name}{lastPro ? ` con ${lastPro.display_name}` : ''}</span>
                </button>
              )}
              {customer && customerNotes.length > 0 && (
                <ul className="mt-2 space-y-1.5" data-customer-notes>
                  {customerNotes.map((note) => {
                    const Icon = NOTE_ICONS[note.kind] ?? Info;
                    return (
                      <li key={note.kind} data-note={note.kind} className={`flex items-start gap-2 border rounded-lg px-3 py-2 text-xs ${NOTE_STYLES[note.tone] ?? NOTE_STYLES.info}`}>
                        <Icon size={14} className="mt-0.5 shrink-0" />
                        <span><span className="font-bold">{note.title}.</span> {note.text}</span>
                      </li>
                    );
                  })}
                </ul>
              )}
            </div>
          )}

          {!isReschedule && dependents?.enabled && customer && (
            <div>
              <Select
                label={`${vocab.dependent}${dependents.required ? ' *' : ''}`}
                placeholder={(customer.dependents?.length ?? 0) === 0 ? `Aún no tiene ${vocab.dependents.toLowerCase()}: ${vocab.pick('dependent', 'agrégalo', 'agrégala')} con +` : dependents.required ? 'Seleccione...' : vocab.pick('dependent', 'Ninguno', 'Ninguna')}
                value={dependentId}
                onChange={(e) => setDependentId(String(e.target.value))}
                options={(customer.dependents ?? []).map((d) => ({ value: d.id, label: d.species ? `${d.name} (${d.species})` : d.name }))}
                onAdd={() => setAddingDependent(true)}
                addLabel={`Agregar ${vocab.dependent.toLowerCase()}`}
              />
              {addingDependent && (
                <QuickDependent
                  customerId={customer.id}
                  onCancel={() => setAddingDependent(false)}
                  onCreated={(created) => {
                    setCustomer({ ...customer, dependents: [...(customer.dependents ?? []), created] } as typeof customer);
                    setDependentId(created.id);
                    setAddingDependent(false);
                  }}
                />
              )}
            </div>
          )}

          {!isReschedule && (
            <Select
              label="Servicio *"
              placeholder="Seleccione..."
              value={serviceId}
              onChange={(e) => { setServiceId(String(e.target.value)); setTime(initial?.time ?? ''); setSlotPro(''); setCanForce(false); }}
              options={(context?.services ?? [])
                .filter((s) => !branchId || !s.branch_ids?.length || s.branch_ids.includes(branchId) || s.id === serviceId)
                .sort((a, b) => (a.category ?? '~').localeCompare(b.category ?? '~', 'es') || a.name.localeCompare(b.name, 'es'))
                .map((s) => ({ value: s.id, label: `${s.category ? `${s.category} › ` : ''}${s.name} · ${s.duration_minutes} min · ${formatMoney(s.branch_prices?.[branchId] ?? s.price)}` }))}
              onAdd={can('services.create') ? () => setServiceFormOpen(true) : undefined}
              addLabel="Nuevo servicio"
            />
          )}

          {(context?.branches.length ?? 0) > 1 && (
            <Select
              label="Sede *"
              value={branchId}
              onChange={(e) => { setBranchId(String(e.target.value)); setProfessionalId(''); setSlotPro(''); setTime(''); }}
              options={(context?.branches ?? []).map((b) => ({ value: b.id, label: b.name }))}
            />
          )}

          <Select
            label={vocab.pro}
            placeholder="Cualquiera disponible"
            value={professionalId}
            onChange={(e) => { setProfessionalId(String(e.target.value)); setSlotPro(''); setCanForce(false); }}
            options={professionals.map((p) => ({ value: p.id, label: p.display_name }))}
          />

          <div className="space-y-2">
            <span className={labelClass}>Día *</span>
            <DayChips value={date} onChange={pickDay} />
            <div className="flex items-center gap-3">
              <span className="text-xs text-slate-600 shrink-0">Otro día</span>
              <div className="flex-1">
                <DateField required ariaLabel="Fecha de la cita" value={date} onChange={pickDay} />
              </div>
            </div>
          </div>

          {service && ((service.buffer_before ?? 0) > 0 || (service.buffer_after ?? 0) > 0) && context?.respect_buffers && (
            <p className="text-xs text-slate-500" data-service-buffers>
              {service.name} dura {service.duration_minutes} min y reserva además {[(service.buffer_before ?? 0) > 0 ? `${service.buffer_before} min de preparación` : '', (service.buffer_after ?? 0) > 0 ? `${service.buffer_after} min de limpieza` : ''].filter(Boolean).join(' y ')}.
            </p>
          )}

          {service && (service.rest_minutes ?? 0) > 0 && (
            <p className="text-xs text-slate-500" data-service-rest>
              Tiene {service.rest_minutes} min de reposo desde el minuto {service.rest_start}. En ese rato se puede atender a otra persona.
            </p>
          )}

          {service?.deposit && !isReschedule && (
            <p data-deposit-note className="flex items-start gap-2 text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
              <Wallet size={14} className="mt-0.5 shrink-0" />
              <span>Este servicio pide un adelanto de {service.deposit.label} al reservar en línea. Si agendas aquí, puedes cobrarlo desde la cita.</span>
            </p>
          )}

          <div>
            <span className={labelClass}>Horas libres *</span>
            {slotTaken && (
              <p data-slot-taken className="mb-2 text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">{slotTaken}</p>
            )}
            {!serviceId ? (
              <p className="text-sm text-slate-500">Elige un servicio para ver los horarios libres.</p>
            ) : loadingSlots ? (
              <p className="text-sm text-slate-500">Buscando horarios...</p>
            ) : slotsFailed ? (
              <LoadFailed what="los horarios libres" onRetry={() => setSlotsVersion((v) => v + 1)} />
            ) : !hasSlots ? (
              <div className="space-y-2" data-no-slots>
                <p className="text-sm text-slate-500">No hay horarios libres ese día.{nextDays.length === 0 ? ' Prueba con otra fecha.' : ''}</p>
                {nextDays.length > 0 && (
                  <div data-next-days>
                    <span className="block text-xs font-semibold text-slate-600 mb-1.5">Próximos días con horarios libres</span>
                    <div className="flex flex-wrap gap-1.5">
                      {nextDays.map((day) => (
                        <button
                          key={day.date}
                          type="button"
                          data-next-day={day.date}
                          onClick={() => pickDay(day.date)}
                          className="px-2.5 py-1.5 text-xs font-semibold rounded-lg border border-slate-200 bg-white text-slate-700 hover:border-brand-accent hover:text-brand-ink first-letter:uppercase"
                        >
                          {formatDate(day.date, { weekday: 'short', day: 'numeric', month: 'short' })} · {day.count} {day.count === 1 ? 'libre' : 'libres'}
                        </button>
                      ))}
                    </div>
                  </div>
                )}
                {slotGroups.some((group) => (group.busy?.length ?? 0) > 0) && (
                  <ul className="space-y-1" data-busy-reasons>
                    {slotGroups.filter((group) => (group.busy?.length ?? 0) > 0).slice(0, 3).map((group) => (
                      <li key={group.professional.id} className="text-xs text-slate-500">
                        <span className="font-semibold text-slate-600">{group.professional.display_name}:</span> {Array.from(new Set(group.busy!.map((b) => b.reason))).slice(0, 2).join(' · ')}
                      </li>
                    ))}
                  </ul>
                )}
                {!isReschedule && !initial?.waitlist_id && customer && waitlistOn && (
                  waitlisted ? (
                    <p data-waitlisted className="text-sm text-emerald-700 bg-emerald-50 border border-emerald-100 rounded-lg px-3 py-2">
                      {customer.first_name} quedó en la lista de espera desde esa fecha. Lo verás en Lista de espera.
                    </p>
                  ) : (
                    <button
                      type="button"
                      data-action="waitlist"
                      disabled={waitlisting}
                      onClick={addToWaitlist}
                      className="px-3.5 py-2 text-sm font-medium border border-slate-200 bg-white rounded-lg text-slate-700 hover:bg-slate-50 transition-colors disabled:opacity-50"
                    >
                      {waitlisting ? 'Anotando...' : 'Anotar en lista de espera'}
                    </button>
                  )
                )}
              </div>
            ) : (
              <div className="space-y-3">
                {slotGroups.filter((group) => group.slots.length > 0).map((group) => {
                  const busy = Object.fromEntries((group.busy ?? []).map((b) => [b.time, b.reason]));
                  const times = [...group.slots, ...Object.keys(busy)].sort();
                  return (
                    <div key={group.professional.id} data-slots={group.professional.id}>
                      <span className="block text-xs font-semibold text-slate-600 mb-1.5">{group.professional.display_name}</span>
                      <div className="flex flex-wrap gap-1.5">
                        {times.map((slot) => {
                          if (busy[slot]) {
                            return (
                              <button
                                key={slot}
                                type="button"
                                data-busy-slot={slot}
                                title={busy[slot]}
                                onClick={() => setBusyNote({ id: group.professional.id, text: `${slot}: ${busy[slot]}.` })}
                                className="min-h-[40px] px-3 py-1.5 text-sm font-semibold rounded-lg border border-dashed border-slate-200 bg-slate-50 text-slate-500 line-through cursor-help"
                              >
                                {slot}
                              </button>
                            );
                          }
                          const isPicked = proId === group.professional.id && time === slot;
                          const lower = offers[slot]?.off_peak_percent;
                          return (
                            <button
                              key={slot}
                              type="button"
                              aria-pressed={isPicked}
                              onClick={(event) => {
                                pickSlot(group.professional.id, slot);
                                if (event.detail === 0) document.querySelector<HTMLButtonElement>(`button[type="submit"][form="${formId}"]`)?.focus();
                              }}
                              className={`min-h-[40px] px-3 py-1.5 text-sm font-semibold rounded-lg border transition-colors ${
                                isPicked
                                  ? 'bg-brand text-white border-brand'
                                  : 'bg-white text-slate-700 border-slate-200 hover:border-brand-accent hover:text-brand-ink'
                              }`}
                            >
                              {slot}
                              {lower ? <span className={`block text-[11px] font-bold leading-tight ${isPicked ? 'text-white' : 'text-emerald-700'}`} data-slot-offer>−{lower}%</span> : null}
                            </button>
                          );
                        })}
                      </div>
                      {busyNote.id === group.professional.id && busyNote.text && <p data-busy-note className="mt-1.5 text-xs text-slate-600 bg-slate-50 border border-slate-200 rounded-lg px-3 py-2">{busyNote.text}</p>}
                    </div>
                  );
                })}
                <p className="text-xs text-slate-500">Los horarios tachados están ocupados: tócalos para ver el motivo.</p>
              </div>
            )}
            {showTime ? (
              <div className="mt-3" data-typed-time>
                <label className={labelClass}>Hora escrita</label>
                <TimeField ariaLabel="Hora de la cita" value={time} onChange={(value) => { setTyping(true); setTime(value); setCanForce(false); }} />
              </div>
            ) : (
              <button type="button" data-type-time onClick={() => setTyping(true)} className="mt-3 text-sm font-semibold text-brand-ink underline underline-offset-2">Escribir otra hora</button>
            )}
          </div>

          {isReschedule ? (
            <div>
              <label className={labelClass}>Motivo del cambio</label>
              <input
                type="text"
                maxLength={150}
                placeholder="Ej. Lo pidió el cliente"
                className={inputClass}
                value={reason}
                onChange={(e) => setReason(e.target.value)}
              />
            </div>
          ) : (
            <div>
              <label className={labelClass}>Notas</label>
              <textarea
                rows={2}
                maxLength={2000}
                placeholder="Indicaciones para la atención"
                className={inputClass}
                value={notes}
                onChange={(e) => setNotes(e.target.value)}
              />
            </div>
          )}

          {canRepeat && (
            <RepeatFields
              value={repeat}
              onChange={(next) => { setRepeat(next); setSeriesDates(null); }}
              dates={seriesDates}
              checking={checkingSeries}
              canCheck={Boolean((customer || draft) && serviceId && proId && time)}
              onCheck={checkSeries}
            />
          )}

          {priceResult && (
            <div data-price-change role="status" className={`p-3 rounded-lg border text-sm font-semibold ${priceResult.kept ? 'bg-amber-50 border-amber-200 text-amber-800' : 'bg-emerald-50 border-emerald-200 text-emerald-800'}`}>
              <p>La cita se reprogramó.</p>
              <p className="font-medium mt-1">{priceResult.message}</p>
            </div>
          )}

          {seriesResult && (
            <div data-series-result className="p-3 bg-amber-50 border border-amber-200 rounded-lg space-y-2">
              <p className="text-sm font-semibold text-amber-800">Se agendaron {seriesResult.created} {seriesResult.created === 1 ? 'cita' : 'citas'} ({seriesResult.label.toLowerCase()}). Estas fechas no se pudieron agendar:</p>
              <ul className="space-y-1">
                {seriesResult.skipped.map((d) => (
                  <li key={d.date} className="text-xs text-amber-800"><span className="font-semibold">{d.date.split('-').reverse().join('/')}</span> · {d.reason}</li>
                ))}
              </ul>
              <p className="text-xs text-amber-700">Puedes agendarlas una por una en otro horario.</p>
            </div>
          )}

          <ErrorAlert message={error} />

          {canForce && (
            <div className="p-3 bg-amber-50 border border-amber-200 rounded-lg space-y-2">
              <label className="block text-xs font-semibold uppercase tracking-wider text-amber-700">Agendar de todos modos</label>
              <p className="text-xs text-amber-700">Ese horario no está libre, pero puedes forzarlo indicando el motivo. Queda registrado en la cita.</p>
              <input
                type="text"
                maxLength={255}
                aria-label="Motivo para agendar de todos modos"
                placeholder="Ej. Urgencia"
                className={inputClass}
                value={overrideReason}
                onChange={(e) => setOverrideReason(e.target.value)}
              />
            </div>
          )}
        </form>

        <DrawerFooter onCancel={!seriesResult && !priceResult ? onClose : undefined} cancelLabel="Cerrar">
          {!seriesResult && !priceResult && (
            <span role="status" data-picked-summary className="order-first mr-auto min-w-0 text-sm text-slate-600">
              {!time ? 'Elige una hora' : (
                <>
                  <span className="block font-semibold text-slate-800 first-letter:uppercase">{formatDate(date, { weekday: 'short', day: 'numeric', month: 'short' })}, {time}</span>
                  {basePrice !== null && !isReschedule && <OfferPrice price={offer?.price ?? basePrice} listPrice={offer?.list_price} percent={offer?.off_peak_percent} className="text-xs" />}
                </>
              )}
            </span>
          )}
          {priceResult ? (
            <Button type="button" variant="classic" onClick={() => { onSaved(priceResult.appointment); onClose(); }}>Entendido</Button>
          ) : seriesResult ? (
            <Button type="button" variant="classic" onClick={() => { onSaved(seriesResult.first); onClose(); }}>Entendido</Button>
          ) : (
          <Button
            type="submit"
            form={formId}
            disabled={saving || (canForce && !overrideReason.trim())} variant="classic"
          >
            {saving ? 'Guardando...' : repeating ? 'Agendar las citas' : canForce ? 'Agendar de todos modos' : reschedule ? 'Reprogramar' : 'Agendar'}
          </Button>
          )}
        </DrawerFooter>
      </div>
    </FormDrawer>

    <QuickService
      isOpen={isOpen && serviceFormOpen}
      onClose={() => setServiceFormOpen(false)}
      onCreated={(service) => {
        setContext((current) => (current ? { ...current, services: [...current.services, service] } : current));
        setServiceId(service.id);
        setTime('');
      }}
    />

    <QuickCustomer
      isOpen={isOpen && quickOpen}
      query={customerQuery}
      onClose={() => setQuickOpen(false)}
      onChosen={(chosen) => { chooseCustomer(chosen); setCustomerQuery(''); }}
      onFullForm={() => { setQuickOpen(false); setCustomerFormOpen(true); }}
    />

    <FormCustomer
      isOpen={isOpen && customerFormOpen}
      onClose={() => setCustomerFormOpen(false)}
      onSubmitSuccess={(created) => {
        if (created?.id) {
          chooseCustomer(created);
          setCustomerQuery('');
        }
      }}
    />
    </>
  );
}
