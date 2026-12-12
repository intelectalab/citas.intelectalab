'use client';

import type { User } from '@/hooks/useAuth';
import type { Dispatch, SetStateAction, JSX } from 'react';
import { cardClass, hoursInput, ON_MISS_OPTIONS, EQUIPMENT_DOWN_OPTIONS, MISS_OPTIONS, type OnMiss, type MissAction, type SectionId, type SettingsPayload } from './settingsConfig';
import SectionTitle from '@/app/components/common/SectionTitle';
import { ClipboardCheck, DoorOpen, ListOrdered, Users, Hourglass, Coins, CalendarX2 } from 'lucide-react';
import OptionCard from '@/app/components/common/OptionCard';
import Switch from '@/app/components/common/Switch';
import type { Vocabulary } from '@/hooks/useVocabulary';

interface BookingRulesCardProps {
  data: SettingsPayload;
  bookingRules: { deadline: string; onMiss: OnMiss; release: string; cancel: string; };
  setHours: (field: "deadline" | "release" | "cancel", value: string) => void;
  Number: NumberConstructor;
  setMessage: Dispatch<SetStateAction<{ type: "ok" | "error"; text: string; section?: SectionId; } | null>>;
  setBookingRules: Dispatch<SetStateAction<{ deadline: string; onMiss: OnMiss; release: string; cancel: string; } | null>>;
  saveBar: (id: SectionId) => JSX.Element;
}

export function BookingRulesCard({ data, bookingRules, setHours, Number, setMessage, setBookingRules, saveBar }: BookingRulesCardProps) {
  return (
    <section className={cardClass} data-card="booking-rules">
      <div>
        <SectionTitle>
          <ClipboardCheck className="w-4 h-4 text-brand-accent" /> Reglas de reserva
        </SectionTitle>
        <p className="text-xs text-slate-500 font-medium mt-1">
          Cuánto tiempo tienen tus clientes para confirmar y para cancelar, y qué hace el sistema con una cita que nadie confirmó.
        </p>
      </div>

      {!data.booking_rules?.uses_confirmation ? (
        <p className="text-sm text-slate-500">Tu rubro no usa el paso de confirmación: las citas se agendan ya confirmadas.</p>
      ) : (
        <>
          <div className="flex flex-wrap items-center gap-3">
            <label htmlFor="confirm-deadline" className="text-sm font-semibold text-slate-800">La cita debe estar confirmada</label>
            <input
              id="confirm-deadline"
              inputMode="numeric"
              data-rule="confirm_deadline_hours"
              value={bookingRules.deadline}
              onChange={(e) => setHours('deadline', e.target.value)}
              className={hoursInput}
            />
            <span className="text-sm text-slate-600">horas antes de su inicio.</span>
            <span className="w-full text-xs text-slate-500">
              {Number(bookingRules.deadline || 0) === 0
                ? 'Con 0 no hay plazo: una cita puede quedar pendiente hasta su hora.'
                : 'Las citas agendadas con menos anticipación que este plazo no cuentan: nadie tuvo tiempo de confirmarlas.'}
            </span>
          </div>

          {Number(bookingRules.deadline || 0) > 0 && (
            <div className="space-y-2">
              <span className="block text-[11px] font-bold text-slate-600 uppercase tracking-wider">Si llega el plazo y sigue sin confirmar</span>
              <div className="grid grid-cols-1 md:grid-cols-3 gap-3" role="radiogroup" aria-label="Si la cita no se confirma a tiempo">
                {ON_MISS_OPTIONS.map((option) => {
                  const chosen = bookingRules.onMiss === option.id;
                  return (
                    <OptionCard
                      key={option.id}
                      type="button"
                      role="radio"
                      aria-checked={chosen}
                      data-on-miss={option.id}
                      onClick={() => { setMessage(null); setBookingRules({ ...bookingRules, onMiss: option.id }); }} selected={chosen} className="flex items-start gap-3 text-left rounded-xl border px-4 py-3 transition-colors"
                    >
                      <span className={`p-2 rounded-lg shrink-0 ${chosen ? 'bg-brand text-brand-soft' : 'bg-slate-100 text-slate-600'}`}>{option.icon}</span>
                      <span>
                        <span className="block text-sm font-bold text-brand-ink">{option.title}</span>
                        <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">{option.hint}</span>
                      </span>
                    </OptionCard>
                  );
                })}
              </div>
            </div>
          )}

          {(() => {
            const saved = data.booking_rules;
            if (!saved) return null;
            const deadline = Number(bookingRules.deadline || 0);
            const strictness = (mode: string) => (mode === 'release' ? 2 : mode === 'notify_release' ? 1 : 0);
            const stricter = deadline > 0 && (
              deadline > saved.confirm_deadline_hours
              || strictness(bookingRules.onMiss) > strictness(saved.confirm_on_miss)
              || (bookingRules.onMiss === 'notify_release' && Number(bookingRules.release || 0) > saved.confirm_release_hours)
            );
            if (!stricter) return null;
            const pending = saved.pending_upcoming ?? 0;
            return (
              <p className="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2" data-rules-warning>
                Al guardar, la regla nueva vale también para las citas ya agendadas que siguen sin confirmar{pending > 0 ? ` (hoy hay ${pending} ${pending === 1 ? 'cita próxima' : 'citas próximas'} así)` : ''}: {strictness(bookingRules.onMiss) > 0 ? 'alguna podría liberarse antes de que el cliente alcance a confirmar' : 'se pedirá la confirmación con más anticipación'}. Si quieres, avísales antes de cambiarla.
              </p>
            );
          })()}

          {Number(bookingRules.deadline || 0) > 0 && bookingRules.onMiss === 'notify_release' && (
            <div className="flex flex-wrap items-center gap-3" data-row="release-hours">
              <label htmlFor="confirm-release" className="text-sm font-semibold text-slate-800">Liberar la cita si sigue sin confirmar</label>
              <input
                id="confirm-release"
                inputMode="numeric"
                data-rule="confirm_release_hours"
                value={bookingRules.release}
                onChange={(e) => setHours('release', e.target.value)}
                className={hoursInput}
              />
              <span className="text-sm text-slate-600">horas antes de su inicio.</span>
              <span className="w-full text-xs text-slate-500">Debe ser un número menor que el plazo para confirmar.</span>
            </div>
          )}
        </>
      )}

      <div className="flex flex-wrap items-center gap-3 pt-4 border-t border-slate-100">
        <label htmlFor="cancel-window" className="text-sm font-semibold text-slate-800">El cliente puede cancelar o cambiar su cita hasta</label>
        <input
          id="cancel-window"
          inputMode="numeric"
          data-rule="cancel_window_hours"
          value={bookingRules.cancel}
          onChange={(e) => setHours('cancel', e.target.value)}
          className={hoursInput}
        />
        <span className="text-sm text-slate-600">horas antes de su inicio.</span>
        <span className="w-full text-xs text-slate-500">Pasado ese momento, en el portal ya no puede hacerlo y debe comunicarse con la sede.</span>
      </div>
      {saveBar('reservas')}
    </section>
  );
}

interface ResourcesRulesCardProps {
  equipmentDown: "none" | "observe" | "disable";
  setMessage: Dispatch<SetStateAction<{ type: "ok" | "error"; text: string; section?: SectionId; } | null>>;
  setEquipmentDown: Dispatch<SetStateAction<"none" | "observe" | "disable" | null>>;
  saveBar: (id: SectionId) => JSX.Element;
}

export function ResourcesRulesCard({ equipmentDown, setMessage, setEquipmentDown, saveBar }: ResourcesRulesCardProps) {
  return (
    <section className={cardClass} data-card="resources-rules">
      <div>
        <SectionTitle>
          <DoorOpen className="w-4 h-4 text-brand-accent" /> Salas y equipos
        </SectionTitle>
        <p className="text-xs text-slate-500 font-medium mt-1">
          Qué pasa con una sala cuando un equipo instalado en ella queda fuera de uso. La sala de cada equipo se indica al registrarlo.
        </p>
      </div>
      <div className="grid grid-cols-1 md:grid-cols-3 gap-3" role="radiogroup" aria-label="Si un equipo de una sala queda fuera de uso">
        {EQUIPMENT_DOWN_OPTIONS.map((option) => {
          const chosen = equipmentDown === option.id;
          return (
            <OptionCard
              key={option.id}
              type="button"
              role="radio"
              aria-checked={chosen}
              data-equipment-down={option.id}
              onClick={() => { setMessage(null); setEquipmentDown(option.id); }} selected={chosen} className="flex items-start gap-3 text-left rounded-xl border px-4 py-3 transition-colors"
            >
              <span className={`p-2 rounded-lg shrink-0 ${chosen ? 'bg-brand text-brand-soft' : 'bg-slate-100 text-slate-600'}`}>{option.icon}</span>
              <span>
                <span className="block text-sm font-bold text-brand-ink">{option.title}</span>
                <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">{option.hint}</span>
              </span>
            </OptionCard>
          );
        })}
      </div>
      {saveBar('salas')}
    </section>
  );
}

interface WalkinRulesCardProps {
  walkinRules: { selfCheckin: boolean; maxWait: string; };
  user: User | null;
  setMessage: Dispatch<SetStateAction<{ type: "ok" | "error"; text: string; section?: SectionId; } | null>>;
  setWalkinRules: Dispatch<SetStateAction<{ selfCheckin: boolean; maxWait: string; } | null>>;
  saveBar: (id: SectionId) => JSX.Element;
}

export function WalkinRulesCard({ walkinRules, user, setMessage, setWalkinRules, saveBar }: WalkinRulesCardProps) {
  return (
    <section className={cardClass} data-card="walkin-rules">
      <div>
        <SectionTitle>
          <ListOrdered className="w-4 h-4 text-brand-accent" /> Cola sin cita
        </SectionTitle>
        <p className="text-xs text-slate-500 font-medium mt-1">
          Para quien llega sin cita y espera su turno, como en una barbería.
        </p>
      </div>

      <div className="flex items-center justify-between gap-4">
        <div>
          <span className="block text-sm font-semibold text-slate-800">Kiosko para que se anoten solos</span>
          <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
            Una tableta en la entrada donde la persona escribe su celular, elige el servicio y recibe su turno.
          </span>
          {walkinRules.selfCheckin && user?.tenant?.code && (
            <a href={`/kiosko/${user.tenant.code}`} target="_blank" rel="noreferrer" data-kiosk-link className="inline-block mt-1.5 text-xs font-semibold text-brand-ink hover:text-brand-accent underline underline-offset-2">
              Abrir el kiosko en esta pantalla
            </a>
          )}
        </div>
        <Switch
          checked={walkinRules.selfCheckin}
          onChange={(checked) => { setMessage(null); setWalkinRules({ ...walkinRules, selfCheckin: checked }); }}
          label="Kiosko para que se anoten solos"
        />
      </div>

      {walkinRules.selfCheckin && (
        <div className="flex flex-wrap items-center gap-3 pt-4 border-t border-slate-100">
          <label htmlFor="walkin-max-wait" className="text-sm font-semibold text-slate-800">En el kiosko, no anotar si la espera pasa de</label>
          <input
            id="walkin-max-wait"
            inputMode="numeric"
            data-rule="max_wait"
            value={walkinRules.maxWait}
            onChange={(e) => { setMessage(null); setWalkinRules({ ...walkinRules, maxWait: e.target.value.replace(/\D/g, '').slice(0, 3) }); }}
            className={hoursInput}
          />
          <span className="text-sm text-slate-600">minutos.</span>
          <span className="w-full text-xs text-slate-500">Si la espera es mayor, el kiosko le sugiere reservar una cita. Recepción sí puede anotarlo igual. Va de 10 a 300 minutos.</span>
        </div>
      )}

      {saveBar('walkin')}
    </section>
  );
}

interface ClassesRulesCardProps {
  classRules: { waitlist: boolean; autoPromote: boolean; leaveHours: string; };
  setMessage: Dispatch<SetStateAction<{ type: "ok" | "error"; text: string; section?: SectionId; } | null>>;
  setClassRules: Dispatch<SetStateAction<{ waitlist: boolean; autoPromote: boolean; leaveHours: string; } | null>>;
  saveBar: (id: SectionId) => JSX.Element;
}

export function ClassesRulesCard({ classRules, setMessage, setClassRules, saveBar }: ClassesRulesCardProps) {
  return (
    <section className={cardClass} data-card="classes-rules">
      <div>
        <SectionTitle>
          <Users className="w-4 h-4 text-brand-accent" /> Clases
        </SectionTitle>
        <p className="text-xs text-slate-500 font-medium mt-1">
          Para clases grupales con cupos, como yoga o pilates.
        </p>
      </div>

      <div className="flex items-center justify-between gap-4">
        <div>
          <span className="block text-sm font-semibold text-slate-800">Lista de espera cuando la clase se llena</span>
          <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">Quien quiere entrar a una clase llena queda anotado en orden de llegada. Si está apagado, la clase llena ya no recibe a nadie más.</span>
        </div>
        <Switch checked={classRules.waitlist} onChange={(checked) => { setMessage(null); setClassRules({ ...classRules, waitlist: checked }); }} label="Lista de espera cuando la clase se llena" />
      </div>

      {classRules.waitlist && (
        <div className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100">
          <div>
            <span className="block text-sm font-semibold text-slate-800">Dar el cupo libre al primero en espera</span>
            <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">Cuando alguien sale, el primero de la lista entra solo y le llega un aviso. Si está apagado, recepción lo pasa a mano.</span>
          </div>
          <Switch checked={classRules.autoPromote} onChange={(checked) => { setMessage(null); setClassRules({ ...classRules, autoPromote: checked }); }} label="Dar el cupo libre al primero en espera" />
        </div>
      )}

      <div className="flex flex-wrap items-center gap-3 pt-4 border-t border-slate-100">
        <label htmlFor="classes-leave-hours" className="text-sm font-semibold text-slate-800">Desde el portal, se puede salir de una clase hasta</label>
        <input
          id="classes-leave-hours"
          inputMode="numeric"
          data-rule="portal_leave_hours"
          value={classRules.leaveHours}
          onChange={(e) => { setMessage(null); setClassRules({ ...classRules, leaveHours: e.target.value.replace(/\D/g, '').slice(0, 3) }); }}
          className={hoursInput}
        />
        <span className="text-sm text-slate-600">horas antes.</span>
        <span className="w-full text-xs text-slate-500">Después, el cliente tiene que avisar a la empresa. Con 0 puede salir hasta que empieza la clase.</span>
      </div>

      {saveBar('clases')}
    </section>
  );
}

interface WaitlistRulesCardProps {
  waitlistRules: { enabled: boolean; mode: "all" | "first"; hours: string; ready: boolean; };
  setMessage: Dispatch<SetStateAction<{ type: "ok" | "error"; text: string; section?: SectionId; } | null>>;
  setWaitlistRules: Dispatch<SetStateAction<{ enabled: boolean; mode: "all" | "first"; hours: string; ready: boolean; } | null>>;
  saveBar: (id: SectionId) => JSX.Element;
}

export function WaitlistRulesCard({ waitlistRules, setMessage, setWaitlistRules, saveBar }: WaitlistRulesCardProps) {
  return (
    <section className={cardClass} data-card="waitlist-rules">
      <div>
        <SectionTitle>
          <Hourglass className="w-4 h-4 text-brand-accent" /> Lista de espera
        </SectionTitle>
        <p className="text-xs text-slate-500 font-medium mt-1">
          Para quien no encontró horario: cuando se libera uno que le sirve, se le avisa por correo para que lo tome.
        </p>
      </div>

      <div className="flex items-center justify-between gap-4">
        <div>
          <span className="block text-sm font-semibold text-slate-800">Usar la lista de espera</span>
          <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
            Si la apagas, nadie recibe avisos de horarios libres y en el portal ya no aparece la opción de anotarse. Lo que ya está anotado se conserva.
          </span>
        </div>
        <Switch
          checked={waitlistRules.enabled}
          onChange={(checked) => { setMessage(null); setWaitlistRules({ ...waitlistRules, enabled: checked }); }}
          label="Usar la lista de espera"
        />
      </div>

      {waitlistRules.enabled && (
        <div className="pt-4 border-t border-slate-100 space-y-3">
          <span className="block text-sm font-semibold text-slate-800">Cuando se libera un horario, avisar</span>
          <div className="grid grid-cols-1 md:grid-cols-2 gap-3" role="radiogroup" aria-label="A quién avisar cuando se libera un horario">
            {[
              { id: 'all' as const, title: 'A todos los que encajan', hint: 'Se avisa a la vez a todas las personas a las que les sirve ese horario. Lo toma quien reserve primero.' },
              { id: 'first' as const, title: 'Solo al primero, en orden', hint: 'Se avisa a una persona a la vez, según su orden en la lista (primero las marcadas con prioridad). Si no responde a tiempo, se avisa a la siguiente.' },
            ].map((option) => {
              const chosen = waitlistRules.mode === option.id;
              return (
                <OptionCard
                  key={option.id}
                  type="button"
                  role="radio"
                  aria-checked={chosen}
                  data-waitlist-mode={option.id}
                  onClick={() => { setMessage(null); setWaitlistRules({ ...waitlistRules, mode: option.id }); }} selected={chosen} className="flex items-start gap-3 text-left rounded-xl border px-4 py-3 transition-colors"
                >
                  <span className="min-w-0">
                    <span className="block text-sm font-bold text-slate-800">{option.title}</span>
                    <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">{option.hint}</span>
                  </span>
                </OptionCard>
              );
            })}
          </div>

          {waitlistRules.mode === 'first' && (
            <div className="flex flex-wrap items-center gap-3">
              <label htmlFor="waitlist-reply-hours" className="text-sm font-semibold text-slate-800">Cada persona tiene</label>
              <input
                id="waitlist-reply-hours"
                inputMode="numeric"
                data-rule="reply_hours"
                value={waitlistRules.hours}
                onChange={(e) => { setMessage(null); setWaitlistRules({ ...waitlistRules, hours: e.target.value.replace(/\D/g, '').slice(0, 2) }); }}
                className={hoursInput}
              />
              <span className="text-sm text-slate-600">horas para tomar el horario antes de pasar a la siguiente.</span>
              <span className="w-full text-xs text-slate-500">Va de 1 a 72 horas. Si la cita empieza antes, el plazo termina a la hora de la cita.</span>
              {!waitlistRules.ready && (
                <span className="w-full text-xs font-semibold text-amber-700">Falta actualizar la base de datos para avisar de uno en uno: mientras tanto se avisa a todos.</span>
              )}
            </div>
          )}
        </div>
      )}

      {saveBar('espera')}
    </section>
  );
}

interface PenaltyRulesCardProps {
  penaltyRules: { enabled: boolean; noShow: string; lateCancel: string; windowHours: number; };
  setMessage: Dispatch<SetStateAction<{ type: "ok" | "error"; text: string; section?: SectionId; } | null>>;
  setPenaltyRules: Dispatch<SetStateAction<{ enabled: boolean; noShow: string; lateCancel: string; windowHours: number; } | null>>;
  saveBar: (id: SectionId) => JSX.Element;
}

export function PenaltyRulesCard({ penaltyRules, setMessage, setPenaltyRules, saveBar }: PenaltyRulesCardProps) {
  return (
    <section className={cardClass} data-card="penalty-rules">
      <div>
        <SectionTitle>
          <Coins className="w-4 h-4 text-brand-accent" /> Penalidades
        </SectionTitle>
        <p className="text-xs text-slate-500 font-medium mt-1">
          Un cobro pendiente que se genera solo cuando alguien no viene o cancela tarde. Queda en Ventas por cobrar y se puede perdonar anulándolo.
        </p>
      </div>

      <div className="flex items-center justify-between gap-4">
        <div>
          <span className="block text-sm font-semibold text-slate-800">Cobrar penalidades</span>
          <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
            Apagado, no pasa nada: nadie recibe un cobro por faltar o cancelar tarde.
          </span>
        </div>
        <Switch
          checked={penaltyRules.enabled}
          onChange={(checked) => { setMessage(null); setPenaltyRules({ ...penaltyRules, enabled: checked }); }}
          label="Cobrar penalidades"
        />
      </div>

      {penaltyRules.enabled && (
        <div className="space-y-3 pt-4 border-t border-slate-100">
          <div className="flex flex-wrap items-center gap-3">
            <label htmlFor="penalty-noshow" className="text-sm font-semibold text-slate-800">Si no asiste, cobrar el</label>
            <input
              id="penalty-noshow"
              inputMode="decimal"
              data-rule="no_show_percent"
              value={penaltyRules.noShow}
              onChange={(e) => { setMessage(null); setPenaltyRules({ ...penaltyRules, noShow: e.target.value.replace(',', '.').replace(/[^\d.]/g, '').slice(0, 5) }); }}
              className={hoursInput}
            />
            <span className="text-sm text-slate-600">% del precio del servicio.</span>
          </div>
          <div className="flex flex-wrap items-center gap-3">
            <label htmlFor="penalty-late" className="text-sm font-semibold text-slate-800">Si cancela a pedido suyo con menos de {penaltyRules.windowHours} horas, cobrar el</label>
            <input
              id="penalty-late"
              inputMode="decimal"
              data-rule="late_cancel_percent"
              value={penaltyRules.lateCancel}
              onChange={(e) => { setMessage(null); setPenaltyRules({ ...penaltyRules, lateCancel: e.target.value.replace(',', '.').replace(/[^\d.]/g, '').slice(0, 5) }); }}
              className={hoursInput}
            />
            <span className="text-sm text-slate-600">% del precio del servicio.</span>
          </div>
          <ul className="text-xs text-slate-500 list-disc pl-4 space-y-1">
            <li>Ej.: un servicio de S/ 80 con 50 % genera un cobro pendiente de S/ 40.</li>
            <li>Si pagó un adelanto que se queda la empresa, se descuenta de la penalidad.</li>
            <li>No se cobra si la cita usaba un paquete (la sesión ya se descuenta).</li>
            <li>Las horas para cancelar se cambian en &quot;Reglas de reserva&quot;. En 0 %, esa penalidad no se cobra.</li>
          </ul>
        </div>
      )}

      {saveBar('penalidades')}
    </section>
  );
}

interface BookingMissesCardProps {
  vocab: Vocabulary;
  misses: { action: MissAction; limit: string; days: string; lateCancel: boolean; windowHours: number; depositPercent: string; };
  setMessage: Dispatch<SetStateAction<{ type: "ok" | "error"; text: string; section?: SectionId; } | null>>;
  setMisses: Dispatch<SetStateAction<{ action: MissAction; limit: string; days: string; lateCancel: boolean; windowHours: number; depositPercent: string; } | null>>;
  Number: NumberConstructor;
  saveBar: (id: SectionId) => JSX.Element;
}

export function BookingMissesCard({ vocab, misses, setMessage, setMisses, Number, saveBar }: BookingMissesCardProps) {
  return (
    <section className={cardClass} data-card="booking-misses">
      <div>
        <SectionTitle>
          <CalendarX2 className="w-4 h-4 text-brand-accent" /> Si reserva en línea y no asiste
        </SectionTitle>
        <p className="text-xs text-slate-500 font-medium mt-1">
          Qué pasa con {vocab.pick('client', 'un', 'una')} {vocab.client.toLowerCase()} que reservó desde el portal y su cita terminó en "No asistió". Las citas que agenda tu equipo no cuentan aquí.
        </p>
      </div>

      <div className="grid grid-cols-1 md:grid-cols-3 gap-3" role="radiogroup" aria-label="Si reserva en línea y no asiste">
        {MISS_OPTIONS.map((option) => {
          const chosen = misses.action === option.id;
          return (
            <OptionCard
              key={option.id}
              type="button"
              role="radio"
              aria-checked={chosen}
              data-miss-action={option.id}
              onClick={() => { setMessage(null); setMisses({ ...misses, action: option.id }); }} selected={chosen} className="flex items-start gap-3 text-left rounded-xl border px-4 py-3 transition-colors"
            >
              <span className={`p-2 rounded-lg shrink-0 ${chosen ? 'bg-brand text-brand-soft' : 'bg-slate-100 text-slate-600'}`}>{option.icon}</span>
              <span>
                <span className="block text-sm font-bold text-brand-ink">{option.title}</span>
                <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">{option.hint.replace('la lista de clientes', `la lista de ${vocab.clients.toLowerCase()}`)}</span>
              </span>
            </OptionCard>
          );
        })}
      </div>

      {(misses.action === 'block' || misses.action === 'deposit') && (
        <div className="flex flex-wrap items-center gap-3" data-row="miss-block">
          <label htmlFor="miss-limit" className="text-sm font-semibold text-slate-800">{misses.action === 'deposit' ? 'Paga adelanto para reservar en línea al faltar' : 'Deja de reservar en línea al faltar'}</label>
          <input id="miss-limit" inputMode="numeric" data-rule="miss_limit" value={misses.limit} onChange={(e) => { setMessage(null); setMisses({ ...misses, limit: e.target.value.replace(/\D/g, '').slice(0, 2) }); }} className={hoursInput} />
          <span className="text-sm text-slate-600">{Number(misses.limit || 1) === 1 ? 'vez' : 'veces'}, durante</span>
          <input id="miss-days" inputMode="numeric" aria-label="Días sin reservar en línea" data-rule="miss_days" value={misses.days} onChange={(e) => { setMessage(null); setMisses({ ...misses, days: e.target.value.replace(/\D/g, '').slice(0, 4) }); }} className={hoursInput} />
          <span className="text-sm text-slate-600">días.</span>
          {misses.action === 'deposit' && (
            <>
              <span className="text-sm text-slate-600">El adelanto es el del servicio o, si el servicio no lleva, el</span>
              <input id="miss-deposit" inputMode="numeric" aria-label="Porcentaje del adelanto" data-rule="miss_deposit_percent" value={misses.depositPercent} onChange={(e) => { setMessage(null); setMisses({ ...misses, depositPercent: e.target.value.replace(/\D/g, '').slice(0, 3) }); }} className={hoursInput} />
              <span className="text-sm text-slate-600">% del precio.</span>
            </>
          )}
          <span className="w-full text-xs text-slate-500">
            {Number(misses.days || 0) === 0
              ? (misses.action === 'deposit' ? 'Con 0 días el adelanto se pide siempre, hasta que se lo perdones desde su ficha.' : 'Con 0 días no vuelve a reservar en línea hasta que tú se lo permitas desde su ficha.')
              : 'Los días se cuentan desde su última falta. Puedes perdonarle antes desde su ficha.'}
          </span>
        </div>
      )}
      <div className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100" data-rule="count-late-cancel">
        <span>
          <span className="block text-sm font-semibold text-slate-800">Contar también la cancelación a última hora</span>
          <span className="block text-xs text-slate-500 mt-0.5">Si cancela desde su portal con menos de {misses.windowHours} horas de anticipación, cuenta como una falta.</span>
        </span>
        <Switch checked={misses.lateCancel} onChange={(on) => { setMessage(null); setMisses({ ...misses, lateCancel: on }); }} label="Contar también la cancelación a última hora" />
      </div>
      {saveBar('inasistencias')}
    </section>
  );
}
