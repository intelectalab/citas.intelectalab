'use client';

import Badge from '@/app/components/common/Badge';
import { CalendarClock, Check, Clock, MapPin, PawPrint, UserRound, Video, Wallet, X } from 'lucide-react';
import { dateOf, formatDate, statusStyle, timeOf } from '@/features/appointments/appointments';
import type { PortalAppointment, PortalPolicies } from '../portal';
import { cancelTimeline, deadlineText } from '../cancelTimeline';
import CancelTimelineBox from './CancelTimelineBox';
import { money } from '@/features/sales/sales';
import PortalReviewBox from '@/features/marketplace/panel/PortalReviewBox';

interface PortalAppointmentCardProps {
  appointment: PortalAppointment;
  featured?: boolean;
  busy?: boolean;
  onConfirm?: (appointment: PortalAppointment) => void;
  onReschedule?: (appointment: PortalAppointment) => void;
  onCancel?: (appointment: PortalAppointment) => void;
  onMiss?: 'notify' | 'notify_release' | 'release';
  arriveMinutes?: number;
  windowHours?: number;
  contactPhone?: string | null;
  policies?: PortalPolicies;
}

export default function PortalAppointmentCard({ appointment, featured = false, busy = false, onConfirm, onReschedule, onCancel, onMiss = 'notify', arriveMinutes = 0, windowHours, contactPhone, policies }: PortalAppointmentCardProps) {
  const date = dateOf(appointment.starts_at);
  const review = appointment.review ?? null;
  const hasActions = appointment.can_confirm || appointment.can_reschedule || appointment.can_cancel;
  const hoursLeft = (new Date(appointment.starts_at).getTime() - Date.now()) / 3600000;
  const timeline = policies && appointment.is_upcoming && ['pending', 'confirmed'].includes(appointment.status) && !appointment.deposit?.outcome
    ? cancelTimeline({
        policies,
        startsAt: appointment.starts_at,
        price: Number(appointment.price ?? 0),
        currency: appointment.deposit?.currency,
        deposit: appointment.deposit ? { amount: appointment.deposit.amount, on_cancel: appointment.deposit.on_cancel, refund_hours: appointment.deposit.refund_hours } : null,
        losesPackageSession: appointment.package?.late_policy === 'lose',
        online: appointment.source === 'online',
        contactPhone,
      })
    : null;
  const currentStep = timeline?.steps.find((step) => step.key === timeline.current);
  const insideWindow = !timeline && windowHours !== undefined && appointment.is_upcoming && hoursLeft > 0 && hoursLeft < windowHours && !appointment.can_cancel && !appointment.can_reschedule;

  return (
    <article
      data-appointment={appointment.code}
      className={`bg-white rounded-3xl border shadow-xs overflow-hidden ${featured ? 'border-brand-accent/40' : 'border-slate-200/80'}`}
    >
      <div className="flex items-stretch">
        <div className={`w-20 shrink-0 flex flex-col items-center justify-center py-4 ${featured ? 'bg-brand text-white' : 'bg-slate-50 text-slate-700 border-r border-slate-100'}`}>
          <span className="text-[11px] font-bold uppercase tracking-wider opacity-80">{formatDate(date, { month: 'short' }).replace('.', '')}</span>
          <span className="text-3xl font-black leading-none">{date.slice(8, 10)}</span>
          <span className="text-[11px] font-semibold opacity-80 first-letter:uppercase">{formatDate(date, { weekday: 'short' }).replace('.', '')}</span>
        </div>

        <div className="flex-1 min-w-0 p-4 space-y-2">
          <div className="flex items-start justify-between gap-2">
            <h3 className="text-base font-extrabold text-brand-ink leading-tight">{appointment.service?.name}</h3>
            <Badge data-status={appointment.status} tone={statusStyle(appointment.status).badge} bold nowrap>
              {appointment.status_name}
            </Badge>
          </div>

          <ul className="space-y-1 text-sm text-slate-600">
            <li className="flex items-center gap-2"><Clock size={14} className="text-slate-500 shrink-0" /> {timeOf(appointment.starts_at)} a {timeOf(appointment.ends_at)}</li>
            {appointment.professional && <li className="flex items-center gap-2"><UserRound size={14} className="text-slate-500 shrink-0" /> {appointment.professional.display_name}</li>}
            {appointment.dependent && <li className="flex items-center gap-2"><PawPrint size={14} className="text-slate-500 shrink-0" /> {appointment.dependent.name}</li>}
            {appointment.branch && <li className="flex items-center gap-2"><MapPin size={14} className="text-slate-500 shrink-0" /> {appointment.branch.name}</li>}
          </ul>

          {appointment.can_confirm && appointment.confirm_by && (
            <p data-confirm-by className={`text-xs font-medium ${appointment.confirmation_overdue ? 'text-rose-600' : 'text-amber-700'}`}>
              {appointment.confirmation_overdue
                ? `Aún no confirmas tu asistencia${onMiss === 'notify' ? '. Hazlo cuanto antes.' : ': tu cita puede cancelarse. Confírmala ahora.'}`
                : `Confirma tu asistencia antes del ${formatDate(dateOf(appointment.confirm_by), { weekday: 'long', day: 'numeric', month: 'long' })}, ${timeOf(appointment.confirm_by)}${onMiss === 'notify' ? '.' : ', o tu cita se cancelará.'}`}
            </p>
          )}

          {appointment.video_url && (
            <a data-video-link href={appointment.video_url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1.5 text-xs font-bold text-brand-accent hover:text-brand-ink">
              <Video size={14} className="shrink-0" /> Entrar a la videollamada
            </a>
          )}

          {appointment.pay_on_arrival && (
            <p data-pay-on-arrival className="flex items-start gap-1.5 text-xs font-medium text-brand-accent">
              <Wallet size={14} className="shrink-0 mt-0.5" />
              {appointment.is_virtual
                ? 'Esta atención es por videollamada y se paga antes de empezar: comunícate con la sede para coordinar el pago.'
                : arriveMinutes > 0
                  ? `Llega ${arriveMinutes} ${arriveMinutes === 1 ? 'minuto' : 'minutos'} antes de tu hora para pagar en recepción: la atención empieza con la cita pagada.`
                  : 'Esta cita se paga en recepción antes de la atención.'}
            </p>
          )}

          {appointment.package && (
            <p data-appointment-package className="text-xs font-medium text-emerald-800">
              Con tu paquete {appointment.package.name}.
              {appointment.is_upcoming && (appointment.package.late_policy === 'lose'
                ? ' Si no puedes venir, cancela a tiempo para no perder la sesión.'
                : ' Si no puedes venir, la sesión vuelve a tu paquete.')}
            </p>
          )}

          {appointment.deposit && (
            <p data-deposit className="flex items-start gap-1.5 text-xs font-medium text-brand-ink">
              <Wallet size={14} className="shrink-0 mt-0.5" />
              {appointment.deposit.outcome === 'refund_due'
                ? `La sede te devolverá el adelanto de ${money(appointment.deposit.amount, appointment.deposit.currency)}.`
                : appointment.deposit.outcome === 'refunded'
                  ? `Se te devolvió el adelanto de ${money(appointment.deposit.amount, appointment.deposit.currency)}.`
                  : appointment.deposit.outcome === 'credited'
                    ? `El adelanto de ${money(appointment.deposit.amount, appointment.deposit.currency)} quedó como saldo a favor para tu próxima compra o cita.`
                  : appointment.deposit.outcome === 'retained'
                    ? `El adelanto de ${money(appointment.deposit.amount, appointment.deposit.currency)} quedó para la sede porque la cita se canceló tarde o no asististe.`
                    : `Pagaste ${money(appointment.deposit.amount, appointment.deposit.currency)} de adelanto. ${appointment.deposit.balance > 0 ? `Falta ${money(appointment.deposit.balance, appointment.deposit.currency)}, que pagas en la sede.` : ''}`}
            </p>
          )}

          {insideWindow && (
            <p data-inside-window className="text-xs font-medium text-amber-700">
              Faltan menos de {windowHours} {windowHours === 1 ? 'hora' : 'horas'} para tu cita: ya no se puede cambiar ni cancelar en línea.{' '}
              {contactPhone ? <>Si necesitas hacerlo, llama a la sede al <a href={`tel:${contactPhone.replace(/[^\d+]/g, '')}`} className="font-bold underline">{contactPhone}</a>.</> : 'Si necesitas hacerlo, comunícate con la sede.'}
            </p>
          )}

          {timeline && (
            <div data-cancel-now className="space-y-1.5">
              <p className={`text-xs font-medium ${timeline.current === 'after' || timeline.current === 'late' ? 'text-amber-700' : 'text-slate-600'}`}>
                {currentStep?.key === 'late'
                  ? `Si cancelas ahora, el adelanto ya no se devuelve. Puedes cancelar desde aquí hasta el ${deadlineText(currentStep.until).replace(/^./, (c) => c.toLowerCase())}.`
                  : currentStep
                    ? `${currentStep.key === 'free' ? 'Puedes cambiar o cancelar sin costo' : 'Puedes cancelar'} hasta el ${deadlineText(currentStep.until).replace(/^./, (c) => c.toLowerCase())}${currentStep.key === 'refund' ? ' y se te devuelve el adelanto' : currentStep.key === 'credit' ? ' y tu adelanto queda como saldo a favor' : ''}.`
                    : timeline.after}
              </p>
              <details className="group">
                <summary className="text-xs font-bold text-brand-accent cursor-pointer select-none">Qué pasa si cancelo o no voy</summary>
                <div className="pt-2"><CancelTimelineBox timeline={timeline} highlight /></div>
              </details>
            </div>
          )}

          {appointment.status === 'cancelled' && appointment.cancel_reason && (
            <p className="text-xs text-slate-500">Motivo: {appointment.cancel_reason}</p>
          )}
        </div>
      </div>

      {hasActions && (
        <div className="flex flex-wrap gap-2 px-4 py-3 border-t border-slate-100 bg-slate-50/60">
          {appointment.can_confirm && (
            <button
              type="button"
              data-action="confirm"
              disabled={busy}
              onClick={() => onConfirm?.(appointment)}
              className="flex items-center gap-1.5 px-4 py-2 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover transition-colors disabled:opacity-50"
            >
              <Check size={15} /> Confirmar asistencia
            </button>
          )}
          {appointment.can_reschedule && (
            <button
              type="button"
              data-action="reschedule"
              disabled={busy}
              onClick={() => onReschedule?.(appointment)}
              className="flex items-center gap-1.5 px-4 py-2 text-sm font-semibold border border-slate-200 bg-white text-slate-700 rounded-xl hover:bg-slate-50 transition-colors disabled:opacity-50"
            >
              <CalendarClock size={15} /> Cambiar fecha
            </button>
          )}
          {appointment.can_cancel && (
            <button
              type="button"
              data-action="cancel"
              disabled={busy}
              onClick={() => onCancel?.(appointment)}
              className="flex items-center gap-1.5 px-4 py-2 text-sm font-semibold border border-rose-200 bg-white text-rose-700 rounded-xl hover:bg-rose-50 transition-colors disabled:opacity-50"
            >
              <X size={15} /> Cancelar
            </button>
          )}
        </div>
      )}

      {review && <PortalReviewBox review={review} />}
    </article>
  );
}
