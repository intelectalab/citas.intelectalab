'use client';

import { useEffect, useMemo, useState } from 'react';
import { AlertTriangle, Calendar, FileText, Plus, Trash2 } from 'lucide-react';
import { useVocabulary } from '@/hooks/useVocabulary';
import { useAuth } from '@/hooks/useAuth';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import Button from '@/app/components/common/Button';
import Select from '@/app/components/common/Select';
import Switch from '@/app/components/common/Switch';
import DateField from '@/app/components/common/DateField';
import { ErrorAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import { cleanAmount, money } from '@/features/sales/sales';
import CustomerPicker, { type PickedCustomer } from '@/features/customers/components/CustomerPicker';
import type { QuoteRow, QuotesBoardData } from '../quotes';
import TeethPicker from './TeethPicker';
import DiscountApprovalDrawer from '@/features/pos/components/DiscountApprovalDrawer';
import type { ClientesSchemas } from '@/types/panel';

interface Props {
  isOpen: boolean;
  onClose: () => void;
  board: QuotesBoardData;
  editingQuote: QuoteRow | null;
  initialCustomer?: PickedCustomer | null;
  onSaved: (data: QuotesBoardData, notice: string) => void;
}

interface DraftLine {
  key: string;
  item_type: 'service' | 'product' | 'package' | 'other';
  reference_id: string;
  description: string;
  quantity: string;
  unit_price: string;
  discount: string;
  sessions_total: string;
  zone: string;
  phase: string;
}

interface DraftInstallment {
  key: string;
  due_date: string;
  amount: string;
}

const makeKey = () => `${Date.now()}-${Math.random().toString(36).slice(2, 7)}`;

const addDaysIso = (days: number): string => {
  const d = new Date();
  d.setDate(d.getDate() + days);
  return d.toISOString().slice(0, 10);
};

export default function QuoteFormDrawer({ isOpen, onClose, board, editingQuote, initialCustomer = null, onSaved }: Props) {
  const vocab = useVocabulary();
  const { user } = useAuth();
  const usesDependents = Boolean(user?.tenant?.dependents?.enabled);
  const isDental = Boolean(board.rules.dental_chart);
  const [customer, setCustomer] = useState<PickedCustomer | null>(null);
  const customerId = customer?.id ?? '';
  const [dependentId, setDependentId] = useState('');
  const [dependents, setDependents] = useState<{ id: string; name: string }[]>([]);
  const [branchId, setBranchId] = useState('');
  const [professionalId, setProfessionalId] = useState('');
  const [title, setTitle] = useState('');
  const [validUntil, setValidUntil] = useState('');
  const [notes, setNotes] = useState('');
  const [sendNow, setSendNow] = useState(false);

  const [lines, setLines] = useState<DraftLine[]>([]);
  const [useInstallments, setUseInstallments] = useState(false);
  const [installmentsCount, setInstallmentsCount] = useState('2');
  const [installments, setInstallments] = useState<DraftInstallment[]>([]);

  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [approval, setApproval] = useState<{ token: string; name: string } | null>(null);
  const [approvalOpen, setApprovalOpen] = useState(false);

  useEffect(() => {
    if (!isOpen) return;
    setError('');
    setApproval(null);
    setApprovalOpen(false);

    if (editingQuote) {
      setCustomer({ id: editingQuote.customer_id, code: '', first_name: editingQuote.customer_name, last_name: '', phone: editingQuote.customer_phone });
      setDependentId(editingQuote.customer_dependent_id ?? '');
      setBranchId(editingQuote.branch_id ?? board.branches[0]?.id ?? '');
      setProfessionalId(editingQuote.professional_id ?? '');
      setTitle(editingQuote.title ?? '');
      setValidUntil(editingQuote.valid_until ?? '');
      setNotes(editingQuote.notes ?? '');
      setSendNow(editingQuote.status === 'sent');
      setLines(
        editingQuote.items.map((item) => ({
          key: makeKey(),
          item_type: item.item_type,
          reference_id: item.reference_id ?? '',
          description: item.description,
          quantity: String(item.quantity),
          unit_price: String(item.unit_price),
          discount: String(item.discount || 0),
          sessions_total: String(item.sessions_total || 0),
          zone: item.zone ?? '',
          phase: item.phase ?? '',
        })),
      );
      if (editingQuote.installments.length > 0) {
        setUseInstallments(true);
        setInstallmentsCount(String(editingQuote.installments.length));
        setInstallments(
          editingQuote.installments.map((inst) => ({
            key: makeKey(),
            due_date: inst.due_date,
            amount: String(inst.amount),
          })),
        );
      } else {
        setUseInstallments(false);
        setInstallmentsCount('2');
        setInstallments([]);
      }
      return;
    }

    const firstService = board.services[0];
    const firstBranch = board.branches[0]?.id ?? '';
    setCustomer(initialCustomer);
    setDependentId('');
    setBranchId(firstBranch);
    setProfessionalId(board.professionals.find((p) => !firstBranch || !p.branch_ids?.length || p.branch_ids.includes(firstBranch))?.id ?? '');
    setTitle('');
    setValidUntil(board.rules.validity_days > 0 ? addDaysIso(board.rules.validity_days) : '');
    setNotes('');
    setSendNow(false);
    setLines([
      {
        key: makeKey(),
        item_type: firstService ? 'service' : 'other',
        reference_id: firstService?.id ?? '',
        description: firstService?.name ?? '',
        quantity: '1',
        unit_price: firstService ? String(firstService.branch_prices?.[firstBranch] ?? firstService.price) : '0',
        discount: '0',
        sessions_total: '1',
        zone: '',
        phase: '',
      },
    ]);
    setUseInstallments(false);
    setInstallmentsCount('2');
    setInstallments([]);
  }, [isOpen, editingQuote, board, initialCustomer]);

  useEffect(() => {
    if (!isOpen || !usesDependents || !customerId) {
      setDependents([]);
      return;
    }
    api.get<ClientesSchemas['CustomerDependent'][]>(`/customers/${customerId}/dependents`)
      .then((res) => setDependents((Array.isArray(res.data) ? res.data : []).flatMap((d) => (d.id ? [{ id: d.id, name: d.name }] : []))))
      .catch(() => setDependents([]));
  }, [isOpen, usesDependents, customerId]);

  const limit = board.discount_limit;
  const lineSign = (type: string, ref: string | null, qty: number, price: number, disc: number) => [type, ref ?? '', qty.toFixed(2), price.toFixed(2), disc.toFixed(2)].join('|');
  const overLimit = (() => {
    if (!limit || limit.can_exceed) return [];
    const saved = new Map<string, number>();
    for (const item of editingQuote?.items ?? []) {
      const key = lineSign(item.item_type, item.reference_id, item.quantity, item.unit_price, item.discount);
      saved.set(key, (saved.get(key) ?? 0) + 1);
    }
    return lines.filter((l) => {
      const gross = Math.max(0, Number(l.quantity || 0)) * Math.max(0, Number(l.unit_price || 0));
      const disc = Math.min(gross, Math.max(0, Number(l.discount || 0)));
      const key = lineSign(l.item_type, l.reference_id || null, Number(l.quantity || 0), Number(l.unit_price || 0), disc);
      const left = saved.get(key) ?? 0;
      if (left > 0) {
        saved.set(key, left - 1);
        return false;
      }
      return disc > 0 && gross > 0 && (disc * 100) / gross > limit.max_percent + 0.001;
    });
  })();

  const discountReason = !limit || overLimit.length === 0
    ? ''
    : limit.max_percent <= 0
      ? 'Tu empresa no da descuentos sin autorización. No se puede guardar así: pide a alguien con el permiso «Descuento alto» que lo autorice con su correo y contraseña.'
      : `${overLimit.length === 1 ? 'Una línea tiene' : `${overLimit.length} líneas tienen`} más del ${limit.max_percent} % de descuento, que es tu tope. No se puede guardar así: baja el descuento o pide a alguien con el permiso «Descuento alto» que lo autorice con su correo y contraseña.`;

  const totals = useMemo(() => {
    let gross = 0;
    let discount = 0;
    for (const l of lines) {
      const qty = Math.max(0, Number(l.quantity || 0));
      const price = Math.max(0, Number(l.unit_price || 0));
      const lineGross = qty * price;
      const lineDisc = Math.min(lineGross, Math.max(0, Number(l.discount || 0)));
      gross += lineGross;
      discount += lineDisc;
    }
    const net = Math.max(0, gross - discount);
    const rate = board.tax.rate / 100;
    const tax = board.tax.included ? net - net / (1 + rate) : net * rate;
    const total = board.tax.included ? net : net + tax;
    return {
      subtotal: Number(gross.toFixed(2)),
      discount: Number(discount.toFixed(2)),
      tax: Number(tax.toFixed(2)),
      total: Number(total.toFixed(2)),
    };
  }, [lines, board.tax]);

  const generateInstallments = (count: number, totalAmount: number) => {
    const safeCount = Math.max(1, Math.min(24, count));
    const base = Math.floor((totalAmount / safeCount) * 100) / 100;
    const list: DraftInstallment[] = [];
    let sum = 0;
    for (let i = 0; i < safeCount; i++) {
      const amt = i === safeCount - 1 ? Math.max(0, Number((totalAmount - sum).toFixed(2))) : base;
      sum += amt;
      list.push({
        key: makeKey(),
        due_date: addDaysIso(i * 30),
        amount: amt.toFixed(2),
      });
    }
    setInstallments(list);
  };

  const handleToggleInstallments = (on: boolean) => {
    setUseInstallments(on);
    if (on) {
      generateInstallments(Number(installmentsCount || 2), totals.total);
    } else {
      setInstallments([]);
    }
  };

  const attendsAt = (p: QuotesBoardData['professionals'][number], branch: string) => !branch || !p.branch_ids?.length || p.branch_ids.includes(branch);
  const branchProfessionals = board.professionals.filter((p) => attendsAt(p, branchId) || p.id === professionalId);

  const servicePrice = (s: QuotesBoardData['services'][number]) => s.branch_prices?.[branchId] ?? s.price;

  const updateLine = (key: string, patch: Partial<DraftLine>) => {
    setLines((curr) => curr.map((l) => (l.key === key ? { ...l, ...patch } : l)));
  };

  const handleCatalogPick = (line: DraftLine, refId: string) => {
    if (line.item_type === 'service') {
      const s = board.services.find((x) => x.id === refId);
      updateLine(line.key, {
        reference_id: refId,
        description: s?.name ?? line.description,
        unit_price: s ? String(servicePrice(s)) : line.unit_price,
        sessions_total: line.sessions_total || '1',
      });
    } else if (line.item_type === 'product') {
      const p = board.products.find((x) => x.id === refId);
      updateLine(line.key, {
        reference_id: refId,
        description: p?.name ?? line.description,
        unit_price: p ? String(p.price) : line.unit_price,
        sessions_total: '0',
      });
    } else if (line.item_type === 'package') {
      const pkg = board.packages.find((x) => x.id === refId);
      updateLine(line.key, {
        reference_id: refId,
        description: pkg?.name ?? line.description,
        unit_price: pkg ? String(pkg.price) : line.unit_price,
        sessions_total: pkg ? String(pkg.sessions_total) : '1',
      });
    }
  };

  const addLine = () => {
    const firstService = board.services[0];
    setLines((curr) => [
      ...curr,
      {
        key: makeKey(),
        item_type: firstService ? 'service' : 'other',
        reference_id: firstService?.id ?? '',
        description: firstService?.name ?? '',
        quantity: '1',
        unit_price: firstService ? String(servicePrice(firstService)) : '0',
        discount: '0',
        sessions_total: '1',
        zone: '',
        phase: '',
      },
    ]);
  };

  const removeLine = (key: string) => {
    setLines((curr) => (curr.length > 1 ? curr.filter((l) => l.key !== key) : curr));
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (overLimit.length > 0 && !approval) {
      setApprovalOpen(true);
      return;
    }
    try {
      setSaving(true);
      setError('');

      const payload = {
        customer_id: customerId,
        customer_dependent_id: dependentId || null,
        branch_id: branchId || null,
        professional_id: professionalId || null,
        title: title.trim(),
        valid_until: validUntil || null,
        notes: notes.trim() || null,
        status: sendNow ? 'sent' : 'draft',
        items: lines.map((l) => ({
          item_type: l.item_type,
          reference_id: l.reference_id || null,
          description: l.description.trim(),
          quantity: Number(l.quantity || 1),
          unit_price: Number(l.unit_price || 0),
          discount: Number(l.discount || 0),
          sessions_total: Number(l.sessions_total || 0),
          zone: l.zone.trim() || null,
          phase: l.phase.trim() || null,
        })),
        installments: useInstallments
          ? installments.map((inst) => ({
              due_date: inst.due_date,
              amount: Number(inst.amount || 0),
            }))
          : [],
        discount_approval: approval?.token ?? null,
      };

      const res = editingQuote
        ? await api.put<QuotesBoardData>(`/quotes/${editingQuote.id}`, payload)
        : await api.post<QuotesBoardData>('/quotes', payload);

      onSaved(res.data, editingQuote ? 'Presupuesto actualizado.' : 'Presupuesto creado.');
      onClose();
    } catch (err: any) {
      if (err?.response?.data?.code === 'DISCOUNT_LIMIT') setApproval(null);
      setError(apiError(err, 'No se pudo guardar el presupuesto.'));
    } finally {
      setSaving(false);
    }
  };

  return (
    <>
    <FormDrawer
      isOpen={isOpen}
      onClose={onClose}
      title={editingQuote ? `Editar presupuesto ${editingQuote.code}` : 'Nuevo presupuesto / plan de tratamiento'}
      subtitle={`Arma las sesiones, servicios, productos y cronograma de pagos para el ${vocab.client.toLowerCase()}.`}
      icon={<FileText size={20} />}
    >
      <form onSubmit={handleSubmit} className="space-y-4">
        <ErrorAlert message={error} />

        <div>
          <label className={labelClass} htmlFor="quote-title">Título del presupuesto o plan *</label>
          <input
            id="quote-title"
            required
            maxLength={200}
            placeholder="Ej. Plan de rehabilitación oral integral / Tratamiento facial 6 sesiones"
            value={title}
            onChange={(e) => setTitle(e.target.value)}
            className={inputClass}
          />
        </div>

        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <CustomerPicker value={customer} onChange={(c) => { setCustomer(c); setDependentId(''); }} active={isOpen} />

          <Select
            label="Profesional tratante"
            value={professionalId}
            onChange={(e) => setProfessionalId(String(e.target.value))}
            options={[
              { value: '', label: 'Sin profesional asignado' },
              ...branchProfessionals.map((p) => ({ value: p.id, label: p.display_name })),
            ]}
          />
        </div>

        {usesDependents && dependents.length > 0 && (
          <Select
            label={vocab.dependent}
            value={dependentId}
            onChange={(e) => setDependentId(String(e.target.value))}
            options={[{ value: '', label: `Sin ${vocab.dependent.toLowerCase()}` }, ...dependents.map((d) => ({ value: d.id, label: d.name }))]}
          />
        )}

        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
          {board.branches.length > 1 && (
            <Select
              label="Sede"
              value={branchId}
              onChange={(e) => {
                const next = String(e.target.value);
                setBranchId(next);
                const current = board.professionals.find((p) => p.id === professionalId);
                if (current && !attendsAt(current, next)) setProfessionalId('');
              }}
              options={board.branches.map((b) => ({ value: b.id, label: b.name }))}
            />
          )}

          <div>
            <label className={labelClass} htmlFor="quote-valid-until">Válido hasta</label>
            <DateField id="quote-valid-until" value={validUntil} onChange={setValidUntil} clearable />
          </div>
        </div>

        <div className="space-y-3 pt-2 border-t border-slate-100">
          <div className="flex items-center justify-between">
            <span className="text-xs font-bold uppercase tracking-wider text-slate-500">Líneas del plan de tratamiento</span>
            <button
              type="button"
              onClick={addLine}
              className="inline-flex items-center gap-1 text-xs font-bold text-brand-accent hover:text-brand-ink transition-colors"
            >
              <Plus size={14} /> Agregar línea
            </button>
          </div>

          {lines.map((line, index) => (
            <div key={line.key} className="rounded-xl border border-slate-200 p-3.5 space-y-3 bg-slate-50/40">
              <div className="flex items-center justify-between gap-2">
                <span className="text-xs font-bold text-brand-ink">Línea #{index + 1}</span>
                {lines.length > 1 && (
                  <button
                    type="button"
                    onClick={() => removeLine(line.key)}
                    className="text-xs font-semibold text-rose-600 hover:text-rose-800 inline-flex items-center gap-1"
                  >
                    <Trash2 size={13} /> Quitar
                  </button>
                )}
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                <Select
                  label="Tipo"
                  value={line.item_type}
                  onChange={(e) => {
                    const nextType = String(e.target.value) as DraftLine['item_type'];
                    if (nextType === 'service' && board.services[0]) {
                      const s = board.services[0];
                      updateLine(line.key, { item_type: nextType, reference_id: s.id, description: s.name, unit_price: String(servicePrice(s)), sessions_total: '1' });
                    } else if (nextType === 'product' && board.products[0]) {
                      const p = board.products[0];
                      updateLine(line.key, { item_type: nextType, reference_id: p.id, description: p.name, unit_price: String(p.price), sessions_total: '0' });
                    } else if (nextType === 'package' && board.packages[0]) {
                      const pkg = board.packages[0];
                      updateLine(line.key, { item_type: nextType, reference_id: pkg.id, description: pkg.name, unit_price: String(pkg.price), sessions_total: String(pkg.sessions_total) });
                    } else {
                      updateLine(line.key, { item_type: 'other', reference_id: '', sessions_total: '1' });
                    }
                  }}
                  options={[
                    { value: 'service', label: 'Servicio' },
                    ...(board.products.length > 0 ? [{ value: 'product', label: 'Producto' }] : []),
                    ...(board.packages.length > 0 ? [{ value: 'package', label: 'Paquete' }] : []),
                    { value: 'other', label: 'Concepto libre' },
                  ]}
                />

                {line.item_type === 'service' && (
                  <Select
                    label="Del catálogo"
                    value={line.reference_id}
                    onChange={(e) => handleCatalogPick(line, String(e.target.value))}
                    options={board.services.map((s) => ({ value: s.id, label: `${s.name} (${money(servicePrice(s), board.currency)})` }))}
                  />
                )}
                {line.item_type === 'product' && (
                  <Select
                    label="Del catálogo"
                    value={line.reference_id}
                    onChange={(e) => handleCatalogPick(line, String(e.target.value))}
                    options={board.products.map((p) => ({ value: p.id, label: `${p.name} (${money(p.price, board.currency)})` }))}
                  />
                )}
                {line.item_type === 'package' && (
                  <Select
                    label="Del catálogo"
                    value={line.reference_id}
                    onChange={(e) => handleCatalogPick(line, String(e.target.value))}
                    options={board.packages.map((pkg) => ({ value: pkg.id, label: `${pkg.name} (${money(pkg.price, board.currency)})` }))}
                  />
                )}
              </div>

              <div>
                <label className={labelClass}>Descripción en el presupuesto *</label>
                <input
                  required
                  maxLength={255}
                  value={line.description}
                  onChange={(e) => updateLine(line.key, { description: e.target.value })}
                  className={inputClass}
                />
              </div>

              <div className="grid grid-cols-2 sm:grid-cols-4 gap-2.5">
                <div>
                  <label className={labelClass}>Cant. *</label>
                  <input
                    inputMode="numeric"
                    value={line.quantity}
                    onChange={(e) => {
                      const q = e.target.value.replace(/\D/g, '').slice(0, 4);
                      updateLine(line.key, {
                        quantity: q,
                        ...(line.item_type === 'service' ? { sessions_total: q || '1' } : {}),
                        ...(line.item_type === 'package' ? (() => {
                          const pkg = board.packages.find((x) => x.id === line.reference_id);
                          return pkg ? { sessions_total: String(pkg.sessions_total * Math.max(1, Number(q || 1))) } : {};
                        })() : {}),
                      });
                    }}
                    className={inputClass}
                  />
                </div>
                <div>
                  <label className={labelClass}>Precio unit. *</label>
                  <input
                    inputMode="decimal"
                    value={line.unit_price}
                    onChange={(e) => updateLine(line.key, { unit_price: cleanAmount(e.target.value) })}
                    className={inputClass}
                  />
                </div>
                <div>
                  <label className={labelClass}>Descuento</label>
                  <input
                    inputMode="decimal"
                    value={line.discount}
                    onChange={(e) => updateLine(line.key, { discount: cleanAmount(e.target.value) })}
                    className={inputClass}
                  />
                </div>
                <div>
                  <label className={labelClass}>N.º sesiones</label>
                  <input
                    inputMode="numeric"
                    value={line.sessions_total}
                    onChange={(e) => updateLine(line.key, { sessions_total: e.target.value.replace(/\D/g, '').slice(0, 3) })}
                    className={inputClass}
                  />
                </div>
              </div>

              {board.rules.track_clinical_zones && (
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                  <div>
                    <label className={labelClass}>Pieza dental / Zona corporal</label>
                    <input
                      maxLength={120}
                      placeholder="Ej. Pieza 24 / Rostro completo / Hombro der."
                      value={line.zone}
                      onChange={(e) => updateLine(line.key, { zone: e.target.value })}
                      className={inputClass}
                    />
                  </div>
                  <div>
                    <label className={labelClass}>Etapa / Fase</label>
                    <input
                      maxLength={120}
                      placeholder="Ej. Fase 1: Diagnóstico / Fase 2: Rehabilitación"
                      value={line.phase}
                      onChange={(e) => updateLine(line.key, { phase: e.target.value })}
                      className={inputClass}
                    />
                  </div>
                  {isDental && (
                    <div className="sm:col-span-2">
                      <TeethPicker zone={line.zone} onChange={(zone) => updateLine(line.key, { zone })} />
                    </div>
                  )}
                </div>
              )}
            </div>
          ))}
        </div>

        {overLimit.length > 0 && limit && !approval && (
          <div role="alert" data-discount-over className="flex flex-wrap items-start justify-between gap-2 text-xs text-amber-900 bg-amber-50 border border-amber-200 rounded-xl px-3 py-2.5">
            <span className="flex items-start gap-2 flex-1 min-w-[12rem]">
              <AlertTriangle size={14} className="shrink-0 mt-0.5" />
              {discountReason}
            </span>
            <button type="button" data-ask-approval onClick={() => setApprovalOpen(true)} className="px-3 py-1.5 text-xs font-bold rounded-lg bg-brand text-white hover:bg-brand-hover">Pedir autorización</button>
          </div>
        )}
        {approval && overLimit.length > 0 && (
          <p className="text-xs text-emerald-800 bg-emerald-50 border border-emerald-200 rounded-lg px-3 py-2" data-discount-approved>Descuento autorizado por {approval.name}.</p>
        )}

        <div className="rounded-xl bg-brand text-white p-4 space-y-1.5 text-sm">
          <div className="flex justify-between text-slate-300 text-xs">
            <span>Subtotal</span>
            <span>{money(totals.subtotal, board.currency)}</span>
          </div>
          {totals.discount > 0 && (
            <div className="flex justify-between text-brand-soft text-xs">
              <span>Descuento</span>
              <span>− {money(totals.discount, board.currency)}</span>
            </div>
          )}
          <div className="flex justify-between text-slate-300 text-xs">
            <span>IGV ({board.tax.rate}% {board.tax.included ? 'incluido' : 'adicional'})</span>
            <span>{money(totals.tax, board.currency)}</span>
          </div>
          <div className="flex justify-between font-black text-base pt-1.5 border-t border-white/15">
            <span>Total del presupuesto</span>
            <span>{money(totals.total, board.currency)}</span>
          </div>
        </div>

        {board.rules.allow_installments && (
          <div className="rounded-xl border border-slate-200 p-3.5 space-y-3">
            <div className="flex items-center justify-between gap-3">
              <div>
                <span className="block text-sm font-bold text-brand-ink">Fraccionar en cuotas de pago</span>
                <span className="block text-xs text-slate-500">Define las fechas y montos de cada cuota acordada con el {vocab.client.toLowerCase()}.</span>
              </div>
              <Switch
                checked={useInstallments}
                onChange={handleToggleInstallments}
                label="Fraccionar en cuotas de pago"
              />
            </div>

            {useInstallments && (
              <div className="space-y-2.5 pt-2 border-t border-slate-100">
                <div className="flex items-center gap-2">
                  <label className="text-xs font-semibold text-slate-700" htmlFor="inst-count">Número de cuotas:</label>
                  <input
                    id="inst-count"
                    inputMode="numeric"
                    value={installmentsCount}
                    onChange={(e) => {
                      const val = e.target.value.replace(/\D/g, '').slice(0, 2);
                      setInstallmentsCount(val);
                      if (Number(val) >= 1) {
                        generateInstallments(Number(val), totals.total);
                      }
                    }}
                    className="w-20 text-xs text-center border border-slate-200 rounded-lg px-2.5 py-1.5 font-bold text-brand-ink"
                  />
                  <button
                    type="button"
                    onClick={() => generateInstallments(Number(installmentsCount || 2), totals.total)}
                    className="text-xs font-bold text-brand-accent hover:underline"
                  >
                    Repartir en partes iguales
                  </button>
                </div>

                <div className="space-y-2">
                  {installments.map((inst, idx) => (
                    <div key={inst.key} className="grid grid-cols-12 gap-2 items-center">
                      <span className="col-span-3 text-xs font-bold text-slate-600 flex items-center gap-1">
                        <Calendar size={12} /> Cuota #{idx + 1}
                      </span>
                      <div className="col-span-5">
                        <DateField
                          ariaLabel={`Fecha de la cuota ${idx + 1}`}
                          size="compact"
                          value={inst.due_date}
                          onChange={(value) =>
                            setInstallments((curr) =>
                              curr.map((row) => (row.key === inst.key ? { ...row, due_date: value } : row)),
                            )
                          }
                        />
                      </div>
                      <div className="col-span-4">
                        <input
                          inputMode="decimal"
                          required
                          value={inst.amount}
                          onChange={(e) =>
                            setInstallments((curr) =>
                              curr.map((row) => (row.key === inst.key ? { ...row, amount: cleanAmount(e.target.value) } : row)),
                            )
                          }
                          className={inputClass}
                        />
                      </div>
                    </div>
                  ))}
                </div>
              </div>
            )}
          </div>
        )}

        <div>
          <label className={labelClass} htmlFor="quote-notes">Observaciones / Indicaciones clínicas</label>
          <textarea
            id="quote-notes"
            rows={2}
            maxLength={2000}
            placeholder="Condiciones de pago, recomendaciones o notas para el paciente..."
            value={notes}
            onChange={(e) => setNotes(e.target.value)}
            className={inputClass}
          />
        </div>

        {!editingQuote && (
          <div className="flex items-center justify-between gap-3 rounded-xl bg-slate-50 border border-slate-200/80 px-3.5 py-2.5">
            <div>
              <span className="block text-xs font-bold text-slate-800">Marcar como &quot;Enviado al {vocab.client.toLowerCase()}&quot; al guardar</span>
              <span className="block text-[11px] text-slate-500">Si lo dejas apagado, se guardará como borrador.</span>
            </div>
            <Switch checked={sendNow} onChange={setSendNow} label="Marcar como enviado al guardar" />
          </div>
        )}

        <div className="flex items-center justify-end gap-3 pt-4 border-t border-slate-100">
          <Button type="button" variant="secondary" onClick={onClose}>
            Cancelar
          </Button>
          <Button type="submit" variant="primary" disabled={saving || !customerId || !title.trim() || lines.length === 0}>
            {saving ? 'Guardando...' : overLimit.length > 0 && !approval ? 'Pedir autorización' : editingQuote ? 'Guardar cambios' : 'Crear presupuesto'}
          </Button>
        </div>
      </form>
    </FormDrawer>

    <DiscountApprovalDrawer
      isOpen={isOpen && approvalOpen}
      reason={discountReason}
      endpoint="/quotes/discount-approval"
      note="La autorización sirve para guardar este presupuesto durante unos minutos y queda en el historial y en la auditoría con el nombre de quien autorizó. La contraseña no se guarda."
      onClose={() => setApprovalOpen(false)}
      onApproved={(granted) => { setApproval({ token: granted.token, name: granted.name }); setError(''); }}
    />
    </>
  );
}
