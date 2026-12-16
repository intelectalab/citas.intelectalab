'use client';

import type { Vocabulary } from '@/hooks/useVocabulary';
import type { Dispatch, JSX, SetStateAction } from 'react';
import { cardClass, hoursInput, COST_METHOD_OPTIONS, type CostMethod, type SectionId } from './settingsConfig';
import SectionTitle from '@/app/components/common/SectionTitle';
import { Wallet, Boxes, Percent } from 'lucide-react';
import Switch from '@/app/components/common/Switch';
import { currencySymbol } from '@/lib/currency';
import OptionCard from '@/app/components/common/OptionCard';

interface SalesRulesCardProps {
  salesRules: { includeTax: boolean; taxRate: string; requireCash: boolean; partial: boolean; tolerance: string; autoRegister: boolean; refundDays: string; payFirst: boolean; arriveMinutes: string; reviewOver: string; approvalOver: string; tips: boolean; maxDiscount: string; };
  setMessage: Dispatch<SetStateAction<{ type: "ok" | "error"; text: string; section?: SectionId; } | null>>;
  setSalesRules: Dispatch<SetStateAction<{ includeTax: boolean; taxRate: string; requireCash: boolean; partial: boolean; tolerance: string; autoRegister: boolean; refundDays: string; payFirst: boolean; arriveMinutes: string; reviewOver: string; approvalOver: string; tips: boolean; maxDiscount: string; } | null>>;
  saveBar: (id: SectionId) => JSX.Element;
  vocab: Vocabulary;
}

export function SalesRulesCard({ salesRules, setMessage, setSalesRules, saveBar, vocab }: SalesRulesCardProps) {
  const theClient = `${vocab.pick('client', 'el', 'la')} ${vocab.client.toLowerCase()}`;
  return (
    <section className={cardClass} data-card="sales-rules">
      <div>
        <SectionTitle>
          <Wallet className="w-4 h-4 text-brand-accent" /> Ventas y caja
        </SectionTitle>
        <p className="text-xs text-slate-500 font-medium mt-1">
          Cómo se calcula el impuesto al cobrar y cómo se maneja el efectivo. Lo que cambies rige para las ventas nuevas; las ya creadas conservan su cálculo.
        </p>
      </div>

      <div className="divide-y divide-slate-100">
        {([
          ['payFirst', 'Cobrar antes de atender', 'La cita no pasa a "En atención" ni se da por atendida si no está pagada. Si lo apagas, se puede atender primero y cobrar después; Ventas mostrará las citas atendidas sin cobrar.'],
          ['includeTax', 'Los precios ya incluyen el IGV', `El precio del servicio es lo que paga ${theClient}; el impuesto se desglosa en el comprobante. Si lo apagas, el IGV se suma encima del precio.`],
          ['requireCash', 'Exigir caja abierta para cobrar en efectivo', 'Sin un turno de caja abierto en la sede no se puede cobrar en efectivo. Si lo apagas, el cobro se registra igual, sin caja.'],
          ['partial', 'Aceptar pagos por partes', 'Una cita se puede cobrar en varios pagos o con dos medios. Si lo apagas, se cobra el total de una vez.'],
          ['tips', 'Recibir propinas al cobrar', `En el punto de venta aparece la casilla Propina. Se suma a lo que paga ${theClient}, pero no lleva IGV ni va en la boleta. Si lo apagas, no se pide propina (así viene).`],
          ['autoRegister', 'Crear una caja en cada sucursal nueva', 'Cada sucursal nace con su "Caja principal". Si lo apagas, las cajas de las sucursales nuevas las creas tú desde Caja; las que ya existen no se tocan.'],
        ] as const).map(([key, title, hint]) => (
          <div key={key} className="flex items-center justify-between gap-4 py-3 first:pt-0">
            <div>
              <span className="block text-sm font-semibold text-slate-800">{title}</span>
              <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">{hint}</span>
            </div>
            <Switch checked={salesRules[key]} onChange={(on) => { setMessage(null); setSalesRules({ ...salesRules, [key]: on }); }} label={title} />
          </div>
        ))}
      </div>

      {salesRules.payFirst && (
        <div className="flex flex-wrap items-center gap-3 pt-4 border-t border-slate-100" data-row="arrive-minutes">
          <label htmlFor="arrive-minutes" className="text-sm font-semibold text-slate-800">Pedir al cliente que llegue</label>
          <input
            id="arrive-minutes"
            inputMode="numeric"
            data-rule="arrive_minutes"
            value={salesRules.arriveMinutes}
            onChange={(e) => { setMessage(null); setSalesRules({ ...salesRules, arriveMinutes: e.target.value.replace(/\D/g, '').slice(0, 3) }); }}
            className={hoursInput}
          />
          <span className="text-sm text-slate-600">minutos antes de su hora, para pagar.</span>
          <span className="w-full text-xs text-slate-500">Se le dice en el portal al reservar y en cada cita que aún no ha pagado. Con 0 solo se le avisa que se paga antes de la atención.</span>
        </div>
      )}

      <div className="flex flex-wrap items-center gap-3 pt-4 border-t border-slate-100">
        <label htmlFor="tax-rate" className="text-sm font-semibold text-slate-800">El IGV es de</label>
        <input
          id="tax-rate"
          inputMode="decimal"
          data-rule="tax_rate"
          value={salesRules.taxRate}
          onChange={(e) => { setMessage(null); setSalesRules({ ...salesRules, taxRate: e.target.value.replace(/[^\d.]/g, '').slice(0, 5) }); }}
          className={hoursInput}
        />
        <span className="text-sm text-slate-600">%.</span>
      </div>

      <div className="flex flex-wrap items-center gap-3">
        <label htmlFor="refund-days" className="text-sm font-semibold text-slate-800">Una venta se puede devolver hasta</label>
        <input
          id="refund-days"
          inputMode="numeric"
          data-rule="refund_days"
          value={salesRules.refundDays}
          onChange={(e) => { setMessage(null); setSalesRules({ ...salesRules, refundDays: e.target.value.replace(/\D/g, '').slice(0, 3) }); }}
          className={hoursInput}
        />
        <span className="text-sm text-slate-600">días después.</span>
        <span className="w-full text-xs text-slate-500">Pasado ese plazo ya no se registra la devolución. Con 0 no hay plazo.</span>
      </div>

      <div className="flex flex-wrap items-center gap-3">
        <label htmlFor="cash-tolerance" className="text-sm font-semibold text-slate-800">Al cerrar caja se tolera una diferencia de hasta {currencySymbol()}</label>
        <input
          id="cash-tolerance"
          inputMode="decimal"
          data-rule="cash_tolerance"
          value={salesRules.tolerance}
          onChange={(e) => { setMessage(null); setSalesRules({ ...salesRules, tolerance: e.target.value.replace(/[^\d.]/g, '').slice(0, 7) }); }}
          className={hoursInput}
        />
        <span className="w-full text-xs text-slate-500">
          Si lo contado difiere en más que eso, quien cierra debe explicarlo y la administración recibe un aviso. Con 0, cualquier diferencia se explica.
        </span>
      </div>

      <div className="flex flex-wrap items-center gap-3" data-row="cash-review-over">
        <label htmlFor="cash-review-over" className="text-sm font-semibold text-slate-800">Un cierre queda en revisión si la diferencia pasa de {currencySymbol()}</label>
        <input
          id="cash-review-over"
          inputMode="decimal"
          data-rule="cash_review_over"
          value={salesRules.reviewOver}
          onChange={(e) => { setMessage(null); setSalesRules({ ...salesRules, reviewOver: e.target.value.replace(/[^\d.]/g, '').slice(0, 9) }); }}
          className={hoursInput}
        />
        <span className="w-full text-xs text-slate-500">
          Quien tenga el permiso &quot;Aprobar cierres&quot; recibe un aviso y lo aprueba u observa con una nota. Con 0 no se pide revisión (así viene).
        </span>
      </div>

      <div className="flex flex-wrap items-center gap-3" data-row="max-discount">
        <label htmlFor="max-discount" className="text-sm font-semibold text-slate-800">Descuento a mano de hasta</label>
        <input
          id="max-discount"
          inputMode="decimal"
          data-rule="max_discount"
          value={salesRules.maxDiscount}
          onChange={(e) => { setMessage(null); setSalesRules({ ...salesRules, maxDiscount: e.target.value.replace(/[^\d.]/g, '').slice(0, 5) }); }}
          className={hoursInput}
        />
        <span className="text-sm text-slate-600">% de la venta, sin permiso especial.</span>
        <span className="w-full text-xs text-slate-500">
          Para descontar más hace falta el permiso &quot;Descuento alto&quot;, que viene con el gerente y la administración. Con 0 solo ellos dan descuentos a mano (así viene). Los cupones no cuentan aquí.
        </span>
      </div>

      <div className="flex flex-wrap items-center gap-3" data-row="refund-approval-over">
        <label htmlFor="refund-approval-over" className="text-sm font-semibold text-slate-800">Una devolución de más de {currencySymbol()}</label>
        <input
          id="refund-approval-over"
          inputMode="decimal"
          data-rule="refund_approval_over"
          value={salesRules.approvalOver}
          onChange={(e) => { setMessage(null); setSalesRules({ ...salesRules, approvalOver: e.target.value.replace(/[^\d.]/g, '').slice(0, 9) }); }}
          className={hoursInput}
        />
        <span className="text-sm text-slate-600">la pide una persona y la aprueba otra.</span>
        <span className="w-full text-xs text-slate-500">
          La aprueba alguien con el permiso &quot;Aprobar devoluciones&quot;, que no sea quien la pidió. Con 0 cada quien devuelve directo (así viene).
        </span>
      </div>
      {saveBar('ventas')}
    </section>
  );
}

interface InventoryRulesCardProps {
  inventoryRules: { allowNegative: boolean; consumeOnService: boolean; transferTwoStep: boolean; costMethod: CostMethod; alertMinStock: boolean; };
  setMessage: Dispatch<SetStateAction<{ type: "ok" | "error"; text: string; section?: SectionId; } | null>>;
  setInventoryRules: Dispatch<SetStateAction<{ allowNegative: boolean; consumeOnService: boolean; transferTwoStep: boolean; costMethod: CostMethod; alertMinStock: boolean; } | null>>;
  saveBar: (id: SectionId) => JSX.Element;
}

export function InventoryRulesCard({ inventoryRules, setMessage, setInventoryRules, saveBar }: InventoryRulesCardProps) {
  return (
    <section className={cardClass} data-card="inventory-rules">
      <div>
        <SectionTitle>
          <Boxes className="w-4 h-4 text-brand-accent" /> Inventario y almacenes
        </SectionTitle>
        <p className="text-xs text-slate-500 font-medium mt-1">
          Cómo se descuentan las existencias al vender o atender, cómo viaja la mercadería entre sedes y cómo se actualiza el costo al comprar.
        </p>
      </div>

      <div className="flex items-center justify-between gap-4">
        <div>
          <span className="block text-sm font-semibold text-slate-800">Descontar insumos al completar una cita</span>
          <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
            Cuando una cita pasa a &quot;Completada&quot;, el sistema descuenta automáticamente los insumos asignados a ese servicio en el almacén de la sede.
          </span>
        </div>
        <Switch
          checked={inventoryRules.consumeOnService}
          onChange={(on) => { setMessage(null); setInventoryRules({ ...inventoryRules, consumeOnService: on }); }}
          label="Descontar insumos al completar una cita"
        />
      </div>

      <div className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100">
        <div>
          <span className="block text-sm font-semibold text-slate-800">Permitir vender sin stock registrado</span>
          <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
            Si lo activas, el punto de venta permite cobrar productos aunque su existencia llegue a cero o quede en negativo. Si lo apagas, solo permite vender lo disponible en la sede.
          </span>
        </div>
        <Switch
          checked={inventoryRules.allowNegative}
          onChange={(on) => { setMessage(null); setInventoryRules({ ...inventoryRules, allowNegative: on }); }}
          label="Permitir vender sin stock registrado"
        />
      </div>

      <div className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100">
        <div>
          <span className="block text-sm font-semibold text-slate-800">Traslados entre sedes en dos pasos</span>
          <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
            Al enviar mercadería a otra sede queda &quot;En tránsito&quot; hasta que la sede de destino confirme la recepción. Si lo apagas, el stock se mueve en un solo paso.
          </span>
        </div>
        <Switch
          checked={inventoryRules.transferTwoStep}
          onChange={(on) => { setMessage(null); setInventoryRules({ ...inventoryRules, transferTwoStep: on }); }}
          label="Traslados entre sedes en dos pasos"
        />
      </div>

      <div className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100">
        <div>
          <span className="block text-sm font-semibold text-slate-800">Avisar cuando un producto baje del stock mínimo</span>
          <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
            Envía una notificación interna a la administración y al gerente de sede cuando un producto llega a su alerta mínima o se agota.
          </span>
        </div>
        <Switch
          checked={inventoryRules.alertMinStock}
          onChange={(on) => { setMessage(null); setInventoryRules({ ...inventoryRules, alertMinStock: on }); }}
          label="Avisar cuando un producto baje del stock mínimo"
        />
      </div>

      <div className="pt-4 border-t border-slate-100 space-y-2.5">
        <div>
          <span className="block text-sm font-semibold text-slate-800">Al recibir una compra, cómo actualizar el costo del producto</span>
          <span className="block text-xs text-slate-500 mt-0.5">Define cómo se calcula el costo unitario cuando ingresas mercadería con un nuevo precio de compra.</span>
        </div>
        <div className="grid grid-cols-1 md:grid-cols-3 gap-3" role="radiogroup" aria-label="Método de costo">
          {COST_METHOD_OPTIONS.map((option) => {
            const chosen = inventoryRules.costMethod === option.id;
            return (
              <OptionCard
                key={option.id}
                type="button"
                role="radio"
                aria-checked={chosen}
                data-cost-method={option.id}
                onClick={() => { setMessage(null); setInventoryRules({ ...inventoryRules, costMethod: option.id }); }}
                selected={chosen}
                className="flex items-start gap-3 text-left rounded-xl border px-4 py-3 transition-colors"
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

      {saveBar('inventario')}
    </section>
  );
}

interface CommissionRulesCardProps {
  vocab: Vocabulary;
  commissionRules: { base: "net" | "gross"; onProducts: boolean; onPackageUse: boolean; autoApprove: boolean; };
  setMessage: Dispatch<SetStateAction<{ type: "ok" | "error"; text: string; section?: SectionId; } | null>>;
  setCommissionRules: Dispatch<SetStateAction<{ base: "net" | "gross"; onProducts: boolean; onPackageUse: boolean; autoApprove: boolean; } | null>>;
  saveBar: (id: SectionId) => JSX.Element;
}

export function CommissionRulesCard({ vocab, commissionRules, setMessage, setCommissionRules, saveBar }: CommissionRulesCardProps) {
  return (
    <section className={cardClass} data-card="commission-rules">
      <div>
        <SectionTitle>
          <Percent className="w-4 h-4 text-brand-accent" /> Comisiones
        </SectionTitle>
        <p className="text-xs text-slate-500 font-medium mt-1">
          Sobre qué monto se calcula la comisión y qué se comisiona. Las reglas de cada {vocab.pro.toLowerCase()} y servicio están en Comisiones → Reglas.
        </p>
      </div>

      <div className="space-y-2.5">
        <div>
          <span className="block text-sm font-semibold text-slate-800">La comisión se calcula sobre</span>
        </div>
        <div className="grid grid-cols-1 md:grid-cols-2 gap-3" role="radiogroup" aria-label="Base de la comisión">
          {([
            ['net', 'Lo cobrado sin IGV', 'Después de descuentos y sin el impuesto. Es lo más común.'],
            ['gross', 'El precio de lista', 'El precio del servicio o producto, antes de descuentos y con IGV.'],
          ] as const).map(([id, title, hint]) => {
            const chosen = commissionRules.base === id;
            return (
              <OptionCard
                key={id}
                type="button"
                role="radio"
                aria-checked={chosen}
                data-commission-base={id}
                onClick={() => { setMessage(null); setCommissionRules({ ...commissionRules, base: id }); }}
                selected={chosen}
                className="text-left rounded-xl border px-4 py-3 transition-colors"
              >
                <span className="block text-sm font-bold text-brand-ink">{title}</span>
                <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">{hint}</span>
              </OptionCard>
            );
          })}
        </div>
      </div>

      {([
        ['onProducts', 'Comisionar la venta de productos', 'Solo si hay una regla de productos y la línea tiene quién la vendió.'],
        ['onPackageUse', 'Comisionar las sesiones de paquetes', 'Al usarse cada sesión, quien la atendió gana sobre el valor de esa sesión. La venta del paquete no genera comisión.'],
        ['autoApprove', 'Aprobar las comisiones solas', 'Apagado, el administrador las revisa y aprueba antes de pagarlas.'],
      ] as const).map(([key, title, hint]) => (
        <div key={key} className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100">
          <div>
            <span className="block text-sm font-semibold text-slate-800">{title}</span>
            <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">{hint}</span>
          </div>
          <Switch
            checked={commissionRules[key]}
            onChange={(on) => { setMessage(null); setCommissionRules({ ...commissionRules, [key]: on }); }}
            label={title}
          />
        </div>
      ))}

      {saveBar('comisiones')}
    </section>
  );
}
