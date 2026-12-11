import { money } from '@/features/sales/sales';
import type { PortalPolicies } from './portal';

export interface CancelStep {
  key: 'credit' | 'refund' | 'free' | 'late';
  until: Date;
  text: string;
}

export interface CancelTimeline {
  steps: CancelStep[];
  after: string;
  ifMissed: string[];
  current: CancelStep['key'] | 'after' | null;
}

interface TimelineInput {
  policies: PortalPolicies;
  startsAt: string;
  price: number;
  currency?: string;
  deposit?: { amount: number; on_cancel?: 'credit' | 'refund'; refund_hours: number } | null;
  losesPackageSession?: boolean;
  online?: boolean;
  contactPhone?: string | null;
  now?: Date;
}

const plural = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`;

export function deadlineText(date: Date): string {
  const day = date.toLocaleDateString('es-PE', { weekday: 'long', day: 'numeric', month: 'long' });
  const time = `${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`;
  return `${day.charAt(0).toUpperCase()}${day.slice(1)}, ${time}`;
}

export function cancelTimeline({ policies, startsAt, price, currency, deposit, losesPackageSession = false, online = true, contactPhone, now = new Date() }: TimelineInput): CancelTimeline {
  const start = new Date(startsAt);
  const hoursBefore = (hours: number) => new Date(start.getTime() - hours * 3600000);
  const windowHours = Math.max(0, policies.cancel_window_hours ?? 0);
  const paid = deposit && deposit.amount > 0 ? deposit.amount : 0;
  const keeps = deposit?.on_cancel === 'refund' ? 'se te devuelve' : 'queda como saldo a favor para tu próxima compra o cita';
  const steps: CancelStep[] = [];
  const keepsOnLate = policies.noshow_keep_deposit !== false;

  if (policies.cancel_allowed) {
    const lastOnline = hoursBefore(windowHours);

    if (paid > 0) {
      const refundHours = Math.max(0, deposit!.refund_hours ?? policies.deposit_refund_hours ?? 0);
      const refundUntil = hoursBefore(keepsOnLate ? Math.max(refundHours, windowHours) : windowHours);
      steps.push({ key: deposit!.on_cancel === 'refund' ? 'refund' : 'credit', until: refundUntil, text: `Puedes cancelar y tu adelanto de ${money(paid, currency)} ${keeps}.` });

      if (keepsOnLate && refundHours > windowHours) {
        steps.push({ key: 'late', until: lastOnline, text: 'Todavía puedes cancelar, pero el adelanto ya no se devuelve.' });
      }
    } else {
      steps.push({ key: 'free', until: lastOnline, text: 'Puedes cambiar o cancelar tu cita sin costo.' });
    }
  }

  const phone = contactPhone ? ` al ${contactPhone}` : '';
  const after = policies.cancel_allowed
    ? `Ya no puedes cancelar desde el portal: llama a la sede${phone}.`
    : `Para cambiar o cancelar tu cita, llama a la sede${phone}.`;

  const ifMissed: string[] = [];
  const noShowPercent = policies.noshow_fee_percent ?? 0;
  const noShowTotal = Math.round(price * noShowPercent) / 100;

  if (paid > 0 && policies.noshow_keep_deposit === false) {
    if (noShowPercent > 0 && noShowTotal > 0) {
      ifMissed.push(`Se cobra una penalidad del ${noShowPercent} % del servicio: ${money(noShowTotal, currency)}, que pagas en tu próxima visita.`);
    }
    ifMissed.push(`Tu adelanto de ${money(paid, currency)} no se pierde: ${keeps}.`);
  } else if (noShowPercent > 0 && noShowTotal > paid) {
    ifMissed.push(paid > 0
      ? `Se cobra una penalidad del ${noShowPercent} % del servicio (${money(noShowTotal, currency)}): se descuenta tu adelanto y los ${money(noShowTotal - paid, currency)} que faltan los pagas en tu próxima visita.`
      : `Se cobra una penalidad del ${noShowPercent} % del servicio: ${money(noShowTotal, currency)}, que pagas en tu próxima visita.`);
  } else if (paid > 0) {
    ifMissed.push(`Pierdes el adelanto de ${money(paid, currency)}.`);
  }

  if (losesPackageSession) {
    ifMissed.push('Pierdes la sesión de tu paquete.');
  }

  const miss = policies.miss;

  if (online && miss && miss.action !== 'none') {
    const counted = miss.limit <= 1 ? 'Por faltar a esta cita' : `Si llegas a ${plural(miss.limit, 'inasistencia', 'inasistencias')} en citas reservadas en línea`;
    const days = miss.block_days > 0 ? `durante ${plural(miss.block_days, 'día', 'días')}` : '';

    ifMissed.push(miss.action === 'note'
      ? 'Queda registrado como inasistencia en tu ficha.'
      : miss.action === 'deposit'
        ? `${counted}, para volver a reservar en línea tendrás que pagar un adelanto${days ? ` ${days}` : ''}.`
        : `${counted}, no podrás volver a reservar en línea ${days || 'hasta que la sede lo permita'}.`);
  }

  const lateFee = policies.late_fee_percent ?? 0;
  let lateCall = '';

  let lateHere = '';

  if (policies.cancel_allowed && (lateFee > 0 || policies.late_cancel_counts || paid > 0)) {
    const lateTotal = Math.round(price * lateFee) / 100;
    const charge = paid > 0 && keepsOnLate
      ? (lateTotal > paid ? `pierdes el adelanto y se cobra ${money(lateTotal - paid, currency)} más (penalidad del ${lateFee} % del servicio)` : 'pierdes el adelanto')
      : lateFee > 0 ? `se cobra el ${lateFee} % del servicio (${money(lateTotal, currency)})${paid > 0 ? ` y tu adelanto ${keeps}` : ''}` : paid > 0 ? `tu adelanto ${keeps}` : '';
    const counts = policies.late_cancel_counts ? 'cuenta como inasistencia' : '';
    const parts = [charge, counts].filter(Boolean).join(' y ');
    if (parts) {
      lateCall = `Si cancelas llamando a la sede, ${parts}.`;
      lateHere = parts;
    }
  }

  if (policies.cancel_allowed && policies.late_cancel_online) {
    const nextAfter = `Ya pasó el plazo para cancelar sin costo, pero todavía puedes cancelar desde aquí${lateHere ? `: ${lateHere}` : ''}.`;
    const next = steps.find((step) => now < step.until);
    const current = now >= start ? null : next ? next.key : 'after';
    return { steps, after: nextAfter, ifMissed, current };
  }

  const next = steps.find((step) => now < step.until);
  const current = now >= start ? null : next ? next.key : 'after';

  return { steps, after: lateCall ? `${after} ${lateCall}` : after, ifMissed, current };
}
