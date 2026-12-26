'use client';

import Badge from '@/app/components/common/Badge';
import { ErrorAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { useAuth } from '@/hooks/useAuth';
import { useEffect, useState } from 'react';
import { CalendarPlus, Clock } from 'lucide-react';
import { api } from '@/lib/axios';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import Select from '@/app/components/common/Select';
import { Pager, usePaged } from '@/app/components/common/Pager';
import { ProfessionalLink } from '@/app/components/common/PersonLink';
import CustomerPicker, { type PickedCustomer } from '@/features/customers/components/CustomerPicker';
import { apiError } from '@/features/appointments/appointments';
import { money } from '@/features/sales/sales';
import OfferPrice from '@/app/components/common/OfferPrice';
import type { PosService, WalkInOptions } from '../pos';

import type { VentasSchemas } from '@/types/panel';
export type BookedWalkIn = VentasSchemas['BookedWalkIn'];

interface WalkInPanelProps {
  isOpen: boolean;
  onClose: () => void;
  branchId: string | null;
  services: PosService[];
  customer: PickedCustomer | null;
  customerLocked: boolean;
  onBooked: (booked: BookedWalkIn) => void;
}


const chip = (active: boolean, strong = false) =>
  `px-3 py-1.5 text-sm font-semibold rounded-lg border transition-colors tabular-nums ${
    active ? 'bg-brand text-white border-brand' : strong ? 'bg-emerald-50 text-emerald-700 border-emerald-200 hover:bg-emerald-100' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50'
  }`;

export default function WalkInPanel({ isOpen, onClose, branchId, services, customer, customerLocked, onBooked }: WalkInPanelProps) {
  const [person, setPerson] = useState<PickedCustomer | null>(customer);
  const [serviceId, setServiceId] = useState('');
  const [options, setOptions] = useState<WalkInOptions | null>(null);
  const [loading, setLoading] = useState(false);
  const { can } = useAuth();
  const canForce = can('agenda.override');
  const [choice, setChoice] = useState<{ professionalId: string; at: string; force?: boolean } | null>(null);
  const [forceReason, setForceReason] = useState('');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    if (!isOpen) return;
    setPerson(customer);
    setServiceId('');
    setOptions(null);
    setChoice(null);
    setForceReason('');
    setError('');
  }, [isOpen, customer]);

  useEffect(() => {
    if (!isOpen || !serviceId || !branchId) return;

    setLoading(true);
    setChoice(null);
    setError('');
    api.get<VentasSchemas['WalkInOptions']>('/pos/walk-in', { params: { branch_id: branchId, service_id: serviceId } })
      .then((res) => {
        const data: WalkInOptions = res.data;
        setOptions(data);
        const free = data.professionals.find((p) => p.free_now);
        if (free) setChoice({ professionalId: free.id, at: 'now' });
      })
      .catch((err) => setError(apiError(err, 'No se pudieron revisar los horarios.')))
      .finally(() => setLoading(false));
  }, [isOpen, serviceId, branchId]);

  const professionals = options?.professionals ?? [];
  const { rows, page, pages, setPage } = usePaged(professionals);
  const service = services.find((s) => s.id === serviceId) ?? null;
  const offer = options && choice ? (choice.at === 'now' ? options.now_price : options.offers?.[choice.at]) : null;
  const chosen = professionals.find((p) => p.id === choice?.professionalId);

  const submit = async () => {
    if (!person || !service || !choice || !branchId) return;

    try {
      setSaving(true);
      setError('');
      const res = await api.post('/pos/walk-in', {
        branch_id: branchId,
        service_id: service.id,
        professional_id: choice.professionalId,
        customer_id: person.id,
        at: choice.at,
        ...(choice.force ? { override_reason: forceReason.trim() } : {}),
      });
      onBooked({ ...res.data, customer: person, service, professional: chosen?.display_name ?? '' });
    } catch (err) {
      setError(apiError(err, 'No se pudo agendar.'));
    } finally {
      setSaving(false);
    }
  };

  const summary = chosen && choice
    ? `${choice.at === 'now' ? `Ahora (${options?.now})` : `Hoy a las ${choice.at}`} con ${chosen.display_name}`
    : null;

  return (
    <FormDrawer
      isOpen={isOpen}
      onClose={onClose}
      title="Agendar para ahora"
      subtitle="Para quien llegó sin cita: queda en la agenda y pasa al carrito"
      icon={<CalendarPlus size={20} />}
    >
      <div className="flex flex-col h-full justify-between" data-walk-in>
        <div className="space-y-5 overflow-y-auto flex-1 pr-1 pb-4">
          <CustomerPicker
            value={person}
            onChange={setPerson}
            active={isOpen}
            locked={customerLocked}
            lockedHint="Es el cliente del carrito"
          />

          <Select
            label="Servicio *"
            placeholder="¿Qué le van a hacer?"
            value={serviceId}
            clearable={false}
            onChange={(e) => setServiceId(String(e.target.value))}
            options={services.map((s) => ({ value: s.id, label: `${s.name} · ${s.duration_minutes} min · ${money(s.price)}` }))}
          />

          {serviceId && (
            <div>
              <span className={labelClass}>¿Quién lo atiende y a qué hora?</span>

              {loading ? (
                <p className="text-sm text-slate-500">Revisando quién está libre...</p>
              ) : professionals.length === 0 ? (
                <p className="text-sm text-slate-600 bg-slate-50 border border-slate-200 rounded-lg px-3 py-2">
                  Nadie de esta sede atiende este servicio. Revisa los horarios del equipo o los servicios de cada profesional.
                </p>
              ) : (
                <div className="space-y-3">
                  <p className="text-xs text-slate-500">
                    Son las {options?.now}. Elige &quot;Ahora&quot; si la persona está libre, o uno de sus próximos horarios libres de hoy.
                  </p>
                  <ul className="space-y-3">
                    {rows.map((pro) => (
                      <li key={pro.id} data-walk-in-pro={pro.display_name} className={`rounded-xl border px-4 py-3 space-y-2.5 ${choice?.professionalId === pro.id ? 'border-brand ring-2 ring-brand/10' : 'border-slate-200'}`}>
                        <div className="flex items-start justify-between gap-3">
                          <ProfessionalLink id={pro.id} className="text-sm font-bold text-brand-ink">{pro.display_name}</ProfessionalLink>
                          <Badge tone={pro.free_now ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'} bold className="shrink-0">
                            {pro.free_now ? 'Libre ahora' : 'Ahora no'}
                          </Badge>
                        </div>
                        {!pro.free_now && pro.now_reason && <p className="text-xs text-slate-500">{pro.now_reason}</p>}
                        <div className="flex flex-wrap gap-2">
                          {pro.free_now && (
                            <button type="button" data-at="now" onClick={() => setChoice({ professionalId: pro.id, at: 'now' })} className={chip(choice?.professionalId === pro.id && choice.at === 'now', true)}>
                              Ahora ({options?.now})
                            </button>
                          )}
                          {pro.slots.map((slot) => (
                            <button key={slot} type="button" data-at={slot} onClick={() => setChoice({ professionalId: pro.id, at: slot })} className={chip(choice?.professionalId === pro.id && choice.at === slot)}>
                              {slot}{options?.offers?.[slot]?.off_peak_percent ? ` · −${options.offers[slot].off_peak_percent}%` : ''}
                            </button>
                          ))}
                          {!pro.free_now && canForce && (
                            <button type="button" data-at="force" onClick={() => setChoice({ professionalId: pro.id, at: 'now', force: true })} className={chip(choice?.professionalId === pro.id && Boolean(choice.force))}>
                              Atender ahora igual
                            </button>
                          )}
                          {!pro.free_now && pro.slots.length === 0 && <span className="text-xs text-slate-500">No le quedan horarios libres hoy.</span>}
                        </div>
                      </li>
                    ))}
                  </ul>
                  {pages > 1 && <Pager page={page} pages={pages} onChange={setPage} />}
                </div>
              )}
            </div>
          )}

          {choice?.force && (
            <div data-walk-in-force>
              <label htmlFor="walk-in-force" className={labelClass}>Motivo para atender fuera de su horario *</label>
              <input id="walk-in-force" maxLength={255} className={inputClass} placeholder="Ej. Se queda 10 minutos más para atenderlo" value={forceReason} onChange={(e) => setForceReason(e.target.value)} />
              <p className="text-xs text-slate-500 mt-1.5">Nunca se agenda encima de otra cita. Queda registrado quién lo autorizó y por qué.</p>
            </div>
          )}

          {summary && (
            <p data-walk-in-summary className="flex items-center gap-2 text-sm text-brand-ink bg-brand-soft/15 border border-brand-soft/40 rounded-lg px-3 py-2">
              <Clock size={15} className="shrink-0" /> {summary}{service ? ` · ${service.duration_minutes} min` : ''}
              {service && offer?.off_peak_percent ? <OfferPrice price={offer.price} listPrice={offer.list_price} percent={offer.off_peak_percent} currency={options?.currency} className="ml-auto shrink-0 font-semibold" /> : null}
            </p>
          )}

          <ErrorAlert message={error} />
        </div>

        <DrawerFooter look="modern" onCancel={onClose} saving={saving} disabled={!person || !service || !choice || (Boolean(choice?.force) && forceReason.trim().length < 3)} onSubmit={submit} submitData={{ 'data-walk-in-submit': true }} savingLabel="Agendando..." submitLabel="Agendar y pasar al carrito" />
      </div>
    </FormDrawer>
  );
}
