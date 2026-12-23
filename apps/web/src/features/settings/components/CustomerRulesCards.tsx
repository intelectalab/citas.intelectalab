'use client';

import type { Dispatch, SetStateAction, JSX } from 'react';
import { cardClass, hoursInput, QUOTE_CANCEL_OPTIONS, type QuoteCancelPolicy, type SectionId, type SettingsPayload } from './settingsConfig';
import SectionTitle from '@/app/components/common/SectionTitle';
import { Gift, FileText, Hourglass, Link2, Wallet, Coins, Users } from 'lucide-react';
import Switch from '@/app/components/common/Switch';
import { currencySymbol } from '@/lib/currency';
import OptionCard from '@/app/components/common/OptionCard';
import Select from '@/app/components/common/Select';
import { useVocabulary, type Vocabulary } from '@/hooks/useVocabulary';

interface LoyaltyRulesCardProps {
  loyaltyRules: { pointsEnabled: boolean; amountPerPoint: string; pointValue: string; minRedeemPoints: string; pointsValidityDays: string; giftCardsEnabled: boolean; giftCardValidityDays: string; vipMultiplier: string; };
  setMessage: Dispatch<SetStateAction<{ type: "ok" | "error"; text: string; section?: SectionId; } | null>>;
  setLoyaltyRules: Dispatch<SetStateAction<{ pointsEnabled: boolean; amountPerPoint: string; pointValue: string; minRedeemPoints: string; pointsValidityDays: string; giftCardsEnabled: boolean; giftCardValidityDays: string; vipMultiplier: string; } | null>>;
  Math: Math;
  Number: NumberConstructor;
  saveBar: (id: SectionId) => JSX.Element;
}

export function LoyaltyRulesCard({ loyaltyRules, setMessage, setLoyaltyRules, Math, Number, saveBar }: LoyaltyRulesCardProps) {
  const vocab = useVocabulary();
  const client = vocab.client.toLowerCase();
  const clients = vocab.clients.toLowerCase();

  return (
    <section className={cardClass} data-card="loyalty-rules">
      <div>
        <SectionTitle>
          <Gift className="w-4 h-4 text-brand-accent" /> Puntos y gift cards
        </SectionTitle>
        <p className="text-xs text-slate-500 font-medium mt-1">
          Cómo acumulan y canjean puntos tus {clients} al pagar, y cuál es la vigencia por defecto de las tarjetas de regalo.
        </p>
      </div>

      <div className="flex items-center justify-between gap-4">
        <div>
          <span className="block text-sm font-semibold text-slate-800">Acumular y canjear puntos por compras</span>
          <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
            Cada vez que una venta con {client} {vocab.pick('client', 'asignado', 'asignada')} queda pagada, {vocab.pick('client', 'el', 'la')} {client} suma puntos automáticamente y puede usarlos como medio de pago en sus próximas compras.
          </span>
        </div>
        <Switch
          checked={loyaltyRules.pointsEnabled}
          onChange={(on) => { setMessage(null); setLoyaltyRules({ ...loyaltyRules, pointsEnabled: on }); }}
          label="Acumular y canjear puntos por compras"
        />
      </div>

      {loyaltyRules.pointsEnabled && (
        <div className="space-y-4 pt-4 border-t border-slate-100">
          <div className="flex flex-wrap items-center gap-3">
            <label htmlFor="loyalty-amount-per-point" className="text-sm font-semibold text-slate-800">{vocab.pick('client', 'El', 'La')} {client} gana 1 punto por cada</label>
            <span className="text-sm font-semibold text-slate-600">{currencySymbol()}</span>
            <input
              id="loyalty-amount-per-point"
              inputMode="decimal"
              data-rule="amount_per_point"
              value={loyaltyRules.amountPerPoint}
              onChange={(e) => { setMessage(null); setLoyaltyRules({ ...loyaltyRules, amountPerPoint: e.target.value.replace(/[^\d.]/g, '').slice(0, 7) }); }}
              className={hoursInput}
            />
            <span className="text-sm text-slate-600">pagados.</span>
            <span className="w-full text-xs text-slate-500">
              No suma puntos la parte pagada con puntos o con gift card, para no duplicar beneficios.
            </span>
          </div>

          <div className="flex flex-wrap items-center gap-3">
            <label htmlFor="loyalty-point-value" className="text-sm font-semibold text-slate-800">Al canjear, cada punto equivale a</label>
            <span className="text-sm font-semibold text-slate-600">{currencySymbol()}</span>
            <input
              id="loyalty-point-value"
              inputMode="decimal"
              data-rule="point_value"
              value={loyaltyRules.pointValue}
              onChange={(e) => { setMessage(null); setLoyaltyRules({ ...loyaltyRules, pointValue: e.target.value.replace(/[^\d.]/g, '').slice(0, 7) }); }}
              className={hoursInput}
            />
            <span className="text-sm text-slate-600">de descuento en el cobro.</span>
            <span className="w-full text-xs text-slate-500">
              Ejemplo: con 1 punto cada {currencySymbol()} {loyaltyRules.amountPerPoint || '10'} y valor de {currencySymbol()} {loyaltyRules.pointValue || '0.50'}, una compra de {currencySymbol()} 100 genera {Math.floor(100 / Math.max(0.1, Number(loyaltyRules.amountPerPoint || 10)))} puntos ({currencySymbol()} {(Math.floor(100 / Math.max(0.1, Number(loyaltyRules.amountPerPoint || 10))) * Number(loyaltyRules.pointValue || 0.5)).toFixed(2)} para su próxima visita).
            </span>
          </div>

          <div className="flex flex-wrap items-center gap-3">
            <label htmlFor="loyalty-min-redeem" className="text-sm font-semibold text-slate-800">Mínimo acumulado para poder canjear:</label>
            <input
              id="loyalty-min-redeem"
              inputMode="numeric"
              data-rule="min_redeem_points"
              value={loyaltyRules.minRedeemPoints}
              onChange={(e) => { setMessage(null); setLoyaltyRules({ ...loyaltyRules, minRedeemPoints: e.target.value.replace(/\D/g, '').slice(0, 6) }); }}
              className={hoursInput}
            />
            <span className="text-sm text-slate-600">puntos.</span>
          </div>

          <div className="flex flex-wrap items-center gap-3">
            <label htmlFor="loyalty-points-validity" className="text-sm font-semibold text-slate-800">Los puntos vencen a los</label>
            <input
              id="loyalty-points-validity"
              inputMode="numeric"
              data-rule="points_validity_days"
              value={loyaltyRules.pointsValidityDays}
              onChange={(e) => { setMessage(null); setLoyaltyRules({ ...loyaltyRules, pointsValidityDays: e.target.value.replace(/\D/g, '').slice(0, 4) }); }}
              className={hoursInput}
            />
            <span className="text-sm text-slate-600">días de ganarse.</span>
            <span className="w-full text-xs text-slate-500">Con 0 días, los puntos no vencen.</span>
          </div>

          <div className="flex flex-wrap items-center gap-3">
            <label htmlFor="loyalty-vip-multiplier" className="text-sm font-semibold text-slate-800">{vocab.pick('client', 'Los', 'Las')} {clients} VIP ganan</label>
            <input
              id="loyalty-vip-multiplier"
              inputMode="decimal"
              data-rule="vip_multiplier"
              value={loyaltyRules.vipMultiplier}
              onChange={(e) => { setMessage(null); setLoyaltyRules({ ...loyaltyRules, vipMultiplier: e.target.value.replace(/[^\d.]/g, '').slice(0, 4) }); }}
              className={hoursInput}
            />
            <span className="text-sm text-slate-600">veces los puntos de una compra.</span>
            <span className="w-full text-xs text-slate-500">Con 1, ganan lo mismo que todos. Es VIP quien pagó el monto VIP o más en los últimos 12 meses (se cambia en Grupos de clientes). Va de 1 a 5.</span>
          </div>
        </div>
      )}

      <div className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100">
        <div>
          <span className="block text-sm font-semibold text-slate-800">Emitir y cobrar con gift cards</span>
          <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
            Permite crear tarjetas de regalo con código único y saldo recargable o descontable parcial y totalmente al cobrar citas o ventas.
          </span>
        </div>
        <Switch
          checked={loyaltyRules.giftCardsEnabled}
          onChange={(on) => { setMessage(null); setLoyaltyRules({ ...loyaltyRules, giftCardsEnabled: on }); }}
          label="Emitir y cobrar con gift cards"
        />
      </div>

      {loyaltyRules.giftCardsEnabled && (
        <div className="flex flex-wrap items-center gap-3 pt-2">
          <label htmlFor="loyalty-gc-validity" className="text-sm font-semibold text-slate-800">Vigencia por defecto al emitir una gift card:</label>
          <input
            id="loyalty-gc-validity"
            inputMode="numeric"
            data-rule="gift_card_validity_days"
            value={loyaltyRules.giftCardValidityDays}
            onChange={(e) => { setMessage(null); setLoyaltyRules({ ...loyaltyRules, giftCardValidityDays: e.target.value.replace(/\D/g, '').slice(0, 4) }); }}
            className={hoursInput}
          />
          <span className="text-sm text-slate-600">días.</span>
          <span className="w-full text-xs text-slate-500">Con 0 días, las gift cards se emiten sin fecha de vencimiento por defecto.</span>
        </div>
      )}

      {saveBar('fidelizacion')}
    </section>
  );
}

interface QuoteRulesCardProps {
  quoteRules: { validityDays: string; allowInstallments: boolean; autoCreateSale: boolean; trackClinicalZones: boolean; planValidityDays: string; cancelPolicy: QuoteCancelPolicy; portalAccept: boolean; };
  setMessage: Dispatch<SetStateAction<{ type: "ok" | "error"; text: string; section?: SectionId; } | null>>;
  setQuoteRules: Dispatch<SetStateAction<{ validityDays: string; allowInstallments: boolean; autoCreateSale: boolean; trackClinicalZones: boolean; planValidityDays: string; cancelPolicy: QuoteCancelPolicy; portalAccept: boolean; } | null>>;
  vocab: Vocabulary;
  saveBar: (id: SectionId) => JSX.Element;
}

export function QuoteRulesCard({ quoteRules, setMessage, setQuoteRules, vocab, saveBar }: QuoteRulesCardProps) {
  const client = vocab.client.toLowerCase();

  return (
    <section className={cardClass} data-card="quote-rules">
      <div>
        <SectionTitle>
          <FileText className="w-4 h-4 text-brand-accent" /> Presupuestos y planes de tratamiento
        </SectionTitle>
        <p className="text-xs text-slate-500 font-medium mt-1">
          Cómo se arman, cuánto duran y qué ocurre cuando {vocab.pick('client', 'un', 'una')} {client} aprueba un presupuesto o plan de tratamiento.
        </p>
      </div>

      <div className="flex flex-wrap items-center gap-3">
        <label htmlFor="quote-validity-days" className="text-sm font-semibold text-slate-800">Un presupuesto vence a los</label>
        <input
          id="quote-validity-days"
          inputMode="numeric"
          data-rule="validity_days"
          value={quoteRules.validityDays}
          onChange={(e) => { setMessage(null); setQuoteRules({ ...quoteRules, validityDays: e.target.value.replace(/\D/g, '').slice(0, 4) }); }}
          className={hoursInput}
        />
        <span className="text-sm text-slate-600">días de haberse creado.</span>
        <span className="w-full text-xs text-slate-500">Con 0 días, los presupuestos nacen sin fecha de vencimiento por defecto.</span>
      </div>

      <div className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100">
        <div>
          <span className="block text-sm font-semibold text-slate-800">Permitir planes de pago en cuotas</span>
          <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
            Habilita armar un cronograma de cuotas con fechas de vencimiento dentro del presupuesto y llevar el control de qué cuotas están al día o vencidas.
          </span>
        </div>
        <Switch
          checked={quoteRules.allowInstallments}
          onChange={(on) => { setMessage(null); setQuoteRules({ ...quoteRules, allowInstallments: on }); }}
          label="Permitir planes de pago en cuotas"
        />
      </div>

      <div className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100">
        <div>
          <span className="block text-sm font-semibold text-slate-800">Generar la venta por cobrar automáticamente al aprobar</span>
          <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
            Cuando el presupuesto pasa a &quot;Aprobado&quot;, se crea sola su cuenta por cobrar en Ventas para poder recibir pagos totales o por cuotas de inmediato. Si lo apagas, el plan de sesiones se crea recién al pasarlo a cobro.
          </span>
        </div>
        <Switch
          checked={quoteRules.autoCreateSale}
          onChange={(on) => { setMessage(null); setQuoteRules({ ...quoteRules, autoCreateSale: on }); }}
          label="Generar la venta por cobrar automáticamente al aprobar"
        />
      </div>

      <div className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100" data-rule="portal-accept">
        <div>
          <span className="block text-sm font-semibold text-slate-800">{vocab.pick('client', 'El', 'La')} {client} puede aceptar o rechazar el presupuesto desde su portal</span>
          <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
            Ve los presupuestos que marques como &quot;Enviado&quot;, con su PDF. Si acepta, se aprueba igual que desde aquí; si no le interesa, te deja el motivo.
          </span>
        </div>
        <Switch
          checked={quoteRules.portalAccept}
          onChange={(on) => { setMessage(null); setQuoteRules({ ...quoteRules, portalAccept: on }); }}
          label="Aceptar presupuestos desde el portal"
        />
      </div>

      <div className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100">
        <div>
          <span className="block text-sm font-semibold text-slate-800">Registrar pieza dental, zona o etapa en cada línea</span>
          <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
            Muestra un campo adicional en cada servicio del plan para anotar la pieza dental, zona corporal o etapa del tratamiento.
          </span>
        </div>
        <Switch
          checked={quoteRules.trackClinicalZones}
          onChange={(on) => { setMessage(null); setQuoteRules({ ...quoteRules, trackClinicalZones: on }); }}
          label="Registrar pieza dental, zona o etapa en cada línea"
        />
      </div>

      <div className="flex flex-wrap items-center gap-3 pt-4 border-t border-slate-100">
        <label htmlFor="quote-plan-validity" className="text-sm font-semibold text-slate-800">Al aprobarse, el plan de tratamiento dura</label>
        <input
          id="quote-plan-validity"
          inputMode="numeric"
          data-rule="plan_validity_days"
          value={quoteRules.planValidityDays}
          onChange={(e) => { setMessage(null); setQuoteRules({ ...quoteRules, planValidityDays: e.target.value.replace(/\D/g, '').slice(0, 4) }); }}
          className={hoursInput}
        />
        <span className="text-sm text-slate-600">días.</span>
        <span className="w-full text-xs text-slate-500">
          El presupuesto aprobado se convierte en un paquete con sus sesiones, que se descuentan solas al atender cada cita. Si {vocab.pick('client', 'el', 'la')} {client} no asiste o cancela tarde, la sesión no se pierde.
        </span>
      </div>

      <div className="space-y-2 pt-4 border-t border-slate-100">
        <span className="block text-sm font-semibold text-slate-800">Si se anula un presupuesto ya aprobado</span>
        <span className="block text-xs text-slate-500">Cómo se cobra lo que {vocab.pick('client', 'el', 'la')} {client} ya usó. Los productos y otros cargos del presupuesto se cobran completos.</span>
        <div className="grid grid-cols-1 md:grid-cols-3 gap-3" role="radiogroup" aria-label="Si se anula un presupuesto ya aprobado">
          {QUOTE_CANCEL_OPTIONS.map((option) => {
            const chosen = quoteRules.cancelPolicy === option.id;
            return (
              <OptionCard
                key={option.id}
                type="button"
                role="radio"
                aria-checked={chosen}
                data-cancel-policy={option.id}
                onClick={() => { setMessage(null); setQuoteRules({ ...quoteRules, cancelPolicy: option.id }); }} selected={chosen} className="flex items-start gap-3 text-left rounded-xl border px-4 py-3 transition-colors"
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

      {saveBar('presupuestos')}
    </section>
  );
}

interface MembershipRulesCardProps {
  graceDays: string;
  setMessage: Dispatch<SetStateAction<{ type: "ok" | "error"; text: string; section?: SectionId; } | null>>;
  setGraceDays: Dispatch<SetStateAction<string | null>>;
  saveBar: (id: SectionId) => JSX.Element;
}

export function MembershipRulesCard({ graceDays, setMessage, setGraceDays, saveBar }: MembershipRulesCardProps) {
  return (
    <section className={cardClass} data-card="membership-rules">
      <div>
        <SectionTitle>
          <Hourglass className="w-4 h-4 text-brand-accent" /> Membresías
        </SectionTitle>
        <p className="text-xs text-slate-500 font-medium mt-1">
          Qué pasa cuando una membresía vence y el socio todavía no la renueva.
        </p>
      </div>

      <div className="flex flex-wrap items-center gap-3">
        <label htmlFor="membership-grace-days" className="text-sm font-semibold text-slate-800">Después de vencer, sigue dando beneficios por</label>
        <input
          id="membership-grace-days"
          inputMode="numeric"
          data-rule="grace_days"
          value={graceDays}
          onChange={(e) => { setMessage(null); setGraceDays(e.target.value.replace(/\D/g, '').slice(0, 2)); }}
          className={hoursInput}
        />
        <span className="text-sm text-slate-600">días.</span>
        <span className="w-full text-xs text-slate-500">
          Son los días de gracia: la membresía aparece como «En gracia» y, si la renueva en ese tiempo, el nuevo periodo sigue justo después de su vencimiento. Pasados esos días queda «Vencida» y deja de dar beneficios. Pon 0 para que deje de darlos apenas vence. Va de 0 a 60 días.
        </span>
      </div>

      {saveBar('membresias')}
    </section>
  );
}

interface PaymentRulesCardProps {
  paymentRules: { requireDeposit: boolean; depositMinutes: string; refundHours: string; onCancel: "credit" | "refund"; linkHours: string; };
  setMessage: Dispatch<SetStateAction<{ type: "ok" | "error"; text: string; section?: SectionId; } | null>>;
  setPaymentRules: Dispatch<SetStateAction<{ requireDeposit: boolean; depositMinutes: string; refundHours: string; onCancel: "credit" | "refund"; linkHours: string; } | null>>;
  data: SettingsPayload;
  saveBar: (id: SectionId) => JSX.Element;
}

export function PaymentRulesCard({ paymentRules, setMessage, setPaymentRules, data, saveBar }: PaymentRulesCardProps) {
  const vocab = useVocabulary();
  const client = vocab.client.toLowerCase();

  return (
    <section className={cardClass} data-card="payment-rules">
      <div>
        <SectionTitle>
          <Link2 className="w-4 h-4 text-brand-accent" /> Adelantos y links de pago
        </SectionTitle>
        <p className="text-xs text-slate-500 font-medium mt-1">
          Cuánto dura un link de pago y qué pasa con el adelanto de quien reserva en línea. Cuánto es el adelanto se elige en cada servicio.
        </p>
      </div>

      <div className="flex flex-wrap items-center gap-3">
        <label htmlFor="link-hours" className="text-sm font-semibold text-slate-800">Un link de pago vence</label>
        <input id="link-hours" inputMode="numeric" data-rule="link_hours" value={paymentRules.linkHours} onChange={(e) => { setMessage(null); setPaymentRules({ ...paymentRules, linkHours: e.target.value.replace(/\D/g, '').slice(0, 3) }); }} className={hoursInput} />
        <span className="text-sm text-slate-600">horas después de crearlo.</span>
        <span className="w-full text-xs text-slate-500">Pasado ese tiempo {vocab.pick('client', 'el', 'la')} {client} ya no puede pagar con ese link y hay que crearle uno nuevo.</span>
      </div>

      {data.payment_rules?.booking && (
        <>
          <div className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100">
            <div>
              <span className="block text-sm font-semibold text-slate-800">Pedir el adelanto al reservar en línea</span>
              <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">Solo en los servicios marcados con &quot;Exige adelanto&quot;. Si lo apagas, esos servicios se reservan sin pagar nada.</span>
            </div>
            <Switch checked={paymentRules.requireDeposit} onChange={(on) => { setMessage(null); setPaymentRules({ ...paymentRules, requireDeposit: on }); }} label="Pedir el adelanto al reservar en línea" />
          </div>

          {paymentRules.requireDeposit && (
            <>
              <div className="flex flex-wrap items-center gap-3" data-row="deposit-minutes">
                <label htmlFor="deposit-minutes" className="text-sm font-semibold text-slate-800">{vocab.pick('client', 'El', 'La')} {client} tiene</label>
                <input id="deposit-minutes" inputMode="numeric" data-rule="deposit_minutes" value={paymentRules.depositMinutes} onChange={(e) => { setMessage(null); setPaymentRules({ ...paymentRules, depositMinutes: e.target.value.replace(/\D/g, '').slice(0, 4) }); }} className={hoursInput} />
                <span className="text-sm text-slate-600">minutos para pagar el adelanto.</span>
                <span className="w-full text-xs text-slate-500">
                  El horario queda apartado los primeros 10 minutos (en la agenda se ve como «Reserva por confirmar»). La cita existe recién cuando paga: si pasado ese tiempo otra persona toma el horario, su link se anula y no se le cobra nada.
                </span>
              </div>

              <div className="flex flex-wrap items-center gap-3" data-row="refund-hours">
                <label htmlFor="refund-hours" className="text-sm font-semibold text-slate-800">Cancela a tiempo quien avisa con al menos</label>
                <input id="refund-hours" inputMode="numeric" data-rule="deposit_refund_hours" value={paymentRules.refundHours} onChange={(e) => { setMessage(null); setPaymentRules({ ...paymentRules, refundHours: e.target.value.replace(/\D/g, '').slice(0, 3) }); }} className={hoursInput} />
                <span className="text-sm text-slate-600">horas de anticipación.</span>
                <span className="w-full text-xs text-slate-500">
                  Ejemplo con 24 horas: si su cita es el sábado a las 10:00, cancela a tiempo hasta el viernes a las 10:00. Si cancela después, el adelanto queda para la empresa; si no asiste, depende de la regla «Quedarse con el adelanto si no asiste» en Reglas del negocio. Con 0, cualquier cancelación antes de la cita es a tiempo.
                </span>
              </div>

              <div className="space-y-2" data-row="deposit-on-cancel">
                <span className="block text-sm font-semibold text-slate-800">Si cancela a tiempo, el adelanto</span>
                <div className="grid grid-cols-1 md:grid-cols-2 gap-3" role="radiogroup" aria-label="Si cancela a tiempo, el adelanto">
                  {([
                    { id: 'credit', title: 'Queda como saldo a favor', hint: `${vocab.pick('client', 'El', 'La')} ${client} lo usa en su próxima compra o cita. Lo ve en su portal y el equipo lo ve en su ficha y al cobrar.`, icon: <Wallet size={18} /> },
                    { id: 'refund', title: 'Se le devuelve el dinero', hint: 'Te llega un aviso de «Adelanto por devolver» y lo devuelves desde la venta.', icon: <Coins size={18} /> },
                  ] as const).map((option) => {
                    const chosen = paymentRules.onCancel === option.id;
                    return (
                      <OptionCard
                        key={option.id}
                        type="button"
                        role="radio"
                        aria-checked={chosen}
                        data-on-cancel={option.id}
                        onClick={() => { setMessage(null); setPaymentRules({ ...paymentRules, onCancel: option.id }); }} selected={chosen} className="flex items-start gap-3 text-left rounded-xl border px-4 py-3 transition-colors"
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
            </>
          )}
        </>
      )}
      {saveBar('adelantos')}
    </section>
  );
}

interface CustomerGroupsCardProps {
  groups: { inactive: string; frequent: string; vip: string; scope: string; };
  setMessage: Dispatch<SetStateAction<{ type: "ok" | "error"; text: string; section?: SectionId; } | null>>;
  setGroups: Dispatch<SetStateAction<{ inactive: string; frequent: string; vip: string; scope: string; } | null>>;
  Math: Math;
  Number: NumberConstructor;
  vocab: Vocabulary;
  String: StringConstructor;
  saveBar: (id: SectionId) => JSX.Element;
}

export function CustomerGroupsCard({ groups, setMessage, setGroups, Math, Number, vocab, String, saveBar }: CustomerGroupsCardProps) {
  return (
    <section className={cardClass} data-card="customer-groups">
      <div>
        <SectionTitle>
          <Users className="w-4 h-4 text-brand-accent" /> Grupos de clientes
        </SectionTitle>
        <p className="text-xs text-slate-500 font-medium mt-1">
          Definen a quiénes les llega una campaña cuando eliges un grupo. Se recalculan solos con cada visita y cada pago.
        </p>
      </div>

      <div className="space-y-3">
        <div className="flex flex-wrap items-center gap-3" data-row="group-inactive">
          <span className="text-sm font-semibold text-slate-800 w-28">Inactivo</span>
          <span className="text-sm text-slate-600">si no viene hace</span>
          <input aria-label="Días para inactivo" inputMode="numeric" data-rule="inactive_days" value={groups.inactive} onChange={(e) => { setMessage(null); setGroups({ ...groups, inactive: e.target.value.replace(/\D/g, '').slice(0, 3) }); }} className={hoursInput} />
          <span className="text-sm text-slate-600">días o más y no tiene una cita próxima.</span>
          <span className="w-full text-xs text-slate-500 sm:pl-[7.75rem]">&quot;En riesgo de no volver&quot; son los que llevan dos tercios de ese tiempo ({Math.ceil(Number(groups.inactive || 0) * 0.66)} días).</span>
        </div>
        <div className="flex flex-wrap items-center gap-3" data-row="group-frequent">
          <span className="text-sm font-semibold text-slate-800 w-28">Frecuente</span>
          <span className="text-sm text-slate-600">si vino</span>
          <input aria-label="Visitas para frecuente" inputMode="numeric" data-rule="frequent_visits" value={groups.frequent} onChange={(e) => { setMessage(null); setGroups({ ...groups, frequent: e.target.value.replace(/\D/g, '').slice(0, 2) }); }} className={hoursInput} />
          <span className="text-sm text-slate-600">veces o más en los últimos 90 días.</span>
        </div>
        <div className="flex flex-wrap items-center gap-3" data-row="group-vip">
          <span className="text-sm font-semibold text-slate-800 w-28">VIP</span>
          <span className="text-sm text-slate-600">si pagó {currencySymbol()}</span>
          <input aria-label="Monto para VIP" inputMode="decimal" data-rule="vip_spend" value={groups.vip} onChange={(e) => { setMessage(null); setGroups({ ...groups, vip: e.target.value.replace(/[^\d.]/g, '').slice(0, 9) }); }} className={hoursInput} />
          <span className="text-sm text-slate-600">o más en los últimos 12 meses.</span>
        </div>
      </div>
      <div className="pt-4 border-t border-slate-100 flex flex-wrap items-center justify-between gap-3" data-rule="manager-scope">
        <span>
          <span className="block text-sm font-semibold text-slate-800">Campañas del gerente de sede</span>
          <span className="block text-xs text-slate-500 mt-0.5">"De su sede" son quienes tuvieron una cita en esa sede en los últimos 12 meses. Tú, como administrador, siempre envías a toda la empresa.</span>
        </span>
        <div className="w-72">
          <Select
            ariaLabel="Campañas del gerente de sede"
            clearable={false}
            options={[{ value: 'branch', label: `Solo a ${vocab.clients.toLowerCase()} de su sede` }, { value: 'choose', label: 'Elige: su sede o toda la empresa' }]}
            value={groups.scope}
            onChange={(e) => { setMessage(null); setGroups({ ...groups, scope: String(e.target.value) }); }}
          />
        </div>
      </div>
      {saveBar('grupos')}
    </section>
  );
}
