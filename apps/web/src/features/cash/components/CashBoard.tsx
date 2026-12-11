'use client';

import Badge from '@/app/components/common/Badge';
import { ErrorAlert } from '@/app/components/common/Alert';
import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { AlertTriangle, ArrowLeftRight, CheckCircle2, ClipboardCheck, Edit2, Eye, Globe, Lock, Plus, Scale, Unlock, Wallet } from 'lucide-react';
import { DataTable, type Column, type ExportColumn, type FilterConfig, type MetricCardItem } from '@/app/components/ui/table/DataTable';
import styles from '@/app/components/ui/table/DataTable.module.css';
import { api } from '@/lib/axios';
import type { VentasSchemas } from '@/types/panel';
import { apiError } from '@/features/appointments/appointments';
import { money, momentOf, type CashBoardData, type CashRegister, type CashSession } from '@/features/sales/sales';
import { CashMovementPanel, CashSessionPanel, CloseCashPanel, OpenCashPanel, RegisterPanel } from './CashPanels';
import OnlineCashPanel from './OnlineCashPanel';

const staleShift = (openedAt: string | null | undefined) => {
  if (!openedAt) return false;
  const opened = new Date(openedAt);
  const today = new Date();
  return new Date(opened.getFullYear(), opened.getMonth(), opened.getDate()) < new Date(today.getFullYear(), today.getMonth(), today.getDate());
};

const ghostButton = 'flex items-center gap-1.5 px-3 py-2 text-sm font-medium border border-slate-200 rounded-lg text-slate-700 hover:bg-slate-50 transition-colors';
const iconButton = 'p-1.5 text-slate-500 rounded-lg hover:text-brand-ink hover:bg-slate-100 transition-colors';

const squared = (session: CashSession) => (session.difference ?? 0) === 0;

export default function CashBoard() {
  const [data, setData] = useState<CashBoardData | null>(null);
  const [error, setError] = useState('');
  const [searchTerm, setSearchTerm] = useState('');
  const [filters, setFilters] = useState<Record<string, string>>({ branch_id: '', register_id: '' });
  const [activeCard, setActiveCard] = useState('');

  const [opening, setOpening] = useState<CashRegister | null>(null);
  const [moving, setMoving] = useState<CashRegister | null>(null);
  const [closing, setClosing] = useState<CashRegister | null>(null);
  const [viewing, setViewing] = useState<string | null>(null);
  const [registerOpen, setRegisterOpen] = useState(false);
  const [editing, setEditing] = useState<CashRegister | null>(null);
  const [onlineBranch, setOnlineBranch] = useState<{ id: string; name: string } | null>(null);

  const load = useCallback(() => {
    api.get<VentasSchemas['CashBoardData']>('/cash')
      .then((res) => { setData(res.data); setError(''); })
      .catch((err) => setError(apiError(err, 'No se pudo cargar la caja.')));
  }, []);

  useEffect(() => { load(); }, [load]);

  const registers = data?.registers ?? [];
  const sessions = data?.sessions ?? [];
  const canManage = Boolean(data?.can_manage);
  const canOperate = Boolean((data as { can_operate?: boolean } | null)?.can_operate);
  const seesOthers = (data as { sees_others?: boolean } | null)?.sees_others !== false;
  const term = searchTerm.trim().toLowerCase();

  const rows = sessions.filter((session) =>
    (!filters.branch_id || session.branch_id === filters.branch_id) &&
    (!filters.register_id || session.register_id === filters.register_id) &&
    (activeCard !== 'difference' || !squared(session)) &&
    (activeCard !== 'squared' || squared(session)) &&
    (activeCard !== 'review' || session.review_status === 'pending') &&
    (!term || `${session.register_name ?? ''} ${session.branch_name ?? ''} ${session.opened_by ?? ''} ${session.closed_by ?? ''}`.toLowerCase().includes(term)),
  );

  const branchOptions = [...new Map(registers.map((r) => [r.branch_id, r.branch_name ?? 'Sede'])).entries()].map(([value, label]) => ({ value, label }));

  const filterConfigs: FilterConfig[] = [
    ...(branchOptions.length > 1 ? [{ id: 'branch_id', label: 'Sede', type: 'select' as const, options: branchOptions }] : []),
    ...(registers.length > 1 ? [{ id: 'register_id', label: 'Caja', type: 'select' as const, options: registers.map((r) => ({ value: r.id, label: branchOptions.length > 1 ? `${r.name} · ${r.branch_name ?? ''}` : r.name })) }] : []),
  ];

  const toggleCard = (id: string) => setActiveCard((current) => (current === id ? '' : id));

  const metricCards: MetricCardItem[] = [
    {
      title: 'Turnos cerrados',
      value: sessions.length,
      icon: <Lock size={18} />,
      iconColorClass: 'text-brand-accent',
      borderColorClass: !activeCard ? 'border-brand-accent ring-2 ring-brand-accent/20' : 'hover:border-slate-300',
      onClick: () => setActiveCard(''),
    },
    {
      title: 'Cuadraron',
      value: sessions.filter(squared).length,
      icon: <CheckCircle2 size={18} />,
      iconColorClass: 'text-emerald-600',
      borderColorClass: activeCard === 'squared' ? 'border-emerald-500 ring-2 ring-emerald-500/20' : 'hover:border-slate-300',
      onClick: () => toggleCard('squared'),
    },
    {
      title: 'Con diferencia',
      value: sessions.filter((s) => !squared(s)).length,
      icon: <AlertTriangle size={18} />,
      iconColorClass: 'text-rose-600',
      borderColorClass: activeCard === 'difference' ? 'border-rose-500 ring-2 ring-rose-500/20' : 'hover:border-slate-300',
      onClick: () => toggleCard('difference'),
    },
    ...((data?.review_over ?? 0) > 0 || sessions.some((s) => s.review_status) ? [{
      title: 'En revisión',
      value: sessions.filter((s) => s.review_status === 'pending').length,
      icon: <ClipboardCheck size={18} />,
      iconColorClass: 'text-amber-600',
      borderColorClass: activeCard === 'review' ? 'border-amber-500 ring-2 ring-amber-500/20' : 'hover:border-slate-300',
      onClick: () => toggleCard('review'),
    }] : []),
  ];

  const exportColumns: ExportColumn<CashSession>[] = [
    { header: 'Caja', value: (c) => c.register_name ?? 'Caja' },
    { header: 'Sede', value: (c) => c.branch_name },
    { header: 'Apertura', type: 'datetime', value: (c) => c.opened_at },
    { header: 'Abrió', value: (c) => c.opened_by },
    { header: 'Monto inicial', type: 'money', total: true, value: (c) => c.opening_amount },
    { header: 'Cierre', type: 'datetime', value: (c) => c.closed_at },
    { header: 'Cerró', value: (c) => c.closed_by },
    { header: 'Debía haber', type: 'money', total: true, value: (c) => c.expected_amount },
    { header: 'Contado', type: 'money', total: true, value: (c) => c.closing_amount },
    { header: 'Diferencia', type: 'money', total: true, value: (c) => c.difference ?? 0 },
    { header: 'Resultado', value: (c) => (squared(c) ? 'Cuadró' : (c.difference ?? 0) < 0 ? 'Faltó' : 'Sobró') },
    { header: 'Nota del cierre', value: (c) => c.closing_notes },
    { header: 'Revisión', value: (c) => c.review_label ?? '' },
    { header: 'Nota de la revisión', value: (c) => c.review_notes },
  ];

  const columns: Column<CashSession>[] = [
    {
      header: 'Caja',
      cell: (session) => (
        <div key={`register-${session.id}`}>
          <button type="button" data-view={session.id} onClick={() => setViewing(session.id)} className={`${styles.customerName} hover:text-brand-accent transition-colors text-left`}>
            {session.register_name ?? 'Caja'}
          </button>
          <Link href={`/branches/${session.branch_id}`} className="block text-xs text-slate-500 hover:text-brand-accent hover:underline underline-offset-2 transition-colors">
            {session.branch_name ?? '—'}
          </Link>
        </div>
      ),
    },
    {
      header: 'Apertura',
      cell: (session) => (
        <div key={`opened-${session.id}`}>
          <span className="block text-sm text-slate-700">{momentOf(session.opened_at)}</span>
          <span className="block text-xs text-slate-500">{session.opened_by ?? '—'} · {money(session.opening_amount, session?.currency)}</span>
        </div>
      ),
    },
    {
      header: 'Cierre',
      cell: (session) => (
        <div key={`closed-${session.id}`}>
          <span className="block text-sm text-slate-700">{momentOf(session.closed_at)}</span>
          <span className="block text-xs text-slate-500">{session.closed_by ?? '—'}</span>
        </div>
      ),
    },
    {
      header: 'Debía haber',
      cell: (session) => <span key={`expected-${session.id}`} className="text-sm text-slate-700 tabular-nums">{money(session.expected_amount, session?.currency)}</span>,
    },
    {
      header: 'Contado',
      cell: (session) => <span key={`counted-${session.id}`} className="text-sm font-semibold text-slate-800 tabular-nums">{money(session.closing_amount, session?.currency)}</span>,
    },
    {
      header: 'Resultado',
      cell: (session) => (
        <Badge
          key={`result-${session.id}`}
          data-result={squared(session) ? 'squared' : 'difference'}
          title={session.closing_notes ?? undefined} tone={squared(session) ? 'bg-emerald-50 text-emerald-600' : 'bg-rose-50 text-rose-600'} nowrap
        >
          {squared(session) ? 'Cuadró' : `${(session.difference ?? 0) < 0 ? 'Faltaron' : 'Sobraron'} ${money(Math.abs(session.difference ?? 0), session?.currency)}`}
        </Badge>
      ),
    },
    {
      header: 'Revisión',
      cell: (session) => (session.review_status ? (
        <Badge
          key={`review-${session.id}`}
          data-review-status={session.review_status}
          title={session.review_notes ?? undefined}
          tone={session.review_status === 'pending' ? 'bg-amber-50 text-amber-700' : session.review_status === 'approved' ? 'bg-emerald-50 text-emerald-600' : 'bg-rose-50 text-rose-600'}
          nowrap
        >
          {session.review_label}
        </Badge>
      ) : <span key={`review-${session.id}`} className="text-xs text-slate-500">—</span>),
    },
    {
      header: 'Acciones',
      cell: (session) => (
        <button key={`actions-${session.id}`} title="Ver el turno" onClick={() => setViewing(session.id)} className={iconButton}>
          <Eye size={16} />
        </button>
      ),
    },
  ];

  const openCount = registers.filter((r) => r.session).length;

  return (
    <div className="space-y-6 mb-8">
      <div className="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold text-brand-ink">Caja</h1>
          <p className="text-sm text-slate-500 mt-1">
            {registers.length === 0
              ? 'El efectivo de cada turno: apertura, cobros, gastos y cierre con arqueo.'
              : `${openCount} de ${registers.length} ${registers.length === 1 ? 'caja abierta' : 'cajas abiertas'}. Cada turno se cierra contando el efectivo.`}
          </p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
        <Link href="/cash/reconciliation" data-link="reconciliation" className={ghostButton}>
          <Scale size={15} /> Conciliar pagos
        </Link>
        {canManage && (
          <button type="button" data-new-register onClick={() => { setEditing(null); setRegisterOpen(true); }} className="flex items-center gap-1.5 px-4 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover shadow-sm transition-colors">
            <Plus size={16} className="stroke-[2.5]" /> Nueva caja
          </button>
        )}
        </div>
      </div>

      <ErrorAlert message={error} />

      <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4" data-registers>
        {registers.map((register) => {
          const session = register.session;
          const inactive = register.status !== 'active';

          return (
            <article
              key={register.id}
              data-register={register.name}
              data-register-state={session ? 'open' : inactive ? 'inactive' : 'closed'}
              className={`rounded-2xl rounded-tr-[2rem] border p-5 flex flex-col gap-4 ${session ? 'bg-brand border-brand text-white' : 'bg-white border-slate-200/80'} ${inactive ? 'opacity-60' : ''}`}
            >
              <div className="flex items-start justify-between gap-3">
                <div className="flex items-center gap-3 min-w-0">
                  <span className={`p-2.5 rounded-xl shrink-0 ${session ? 'bg-white/10 text-brand-soft' : 'bg-brand-soft/20 text-brand-ink'}`}><Wallet size={18} /></span>
                  <div className="min-w-0">
                    <span className={`block text-sm font-bold truncate ${session ? 'text-white' : 'text-brand-ink'}`}>{register.name}</span>
                    <Link href={`/branches/${register.branch_id}`} className={`block text-xs truncate hover:underline underline-offset-2 ${session ? 'text-brand-soft' : 'text-slate-500 hover:text-brand-accent'}`}>
                      {register.branch_name ?? '—'}
                    </Link>
                  </div>
                </div>
                <div className="flex items-center gap-1 shrink-0">
                  <Badge tone={session ? 'bg-emerald-400/20 text-emerald-200' : inactive ? 'bg-slate-100 text-slate-600' : 'bg-slate-100 text-slate-600'} bold>
                    {session ? 'Abierta' : inactive ? 'Fuera de uso' : 'Cerrada'}
                  </Badge>
                  {canManage && !session && (
                    <button type="button" title={`Editar ${register.name}`} data-edit-register={register.id} onClick={() => { setEditing(register); setRegisterOpen(true); }} className={iconButton}>
                      <Edit2 size={15} />
                    </button>
                  )}
                </div>
              </div>

              {session?.hidden ? (
                <div data-register-other className="mt-auto">
                  <span className="block text-sm font-semibold">La abrió {session.opened_by ?? 'otra persona'}</span>
                  <span className="block text-xs text-slate-300 mt-1">Desde {momentOf(session.opened_at)}. Solo quien la abrió o el gerente pueden verla y cerrarla.</span>
                </div>
              ) : session ? (
                <>
                  <div>
                    <span className="block text-[11px] font-bold text-brand-soft uppercase tracking-wider">Debe haber en efectivo</span>
                    <span className="block text-3xl font-black tabular-nums" data-expected>{money(session.expected_amount, session?.currency)}</span>
                    <span className="block text-xs text-slate-300 mt-1">Abrió {session.opened_by ?? '—'} · {momentOf(session.opened_at)}</span>
                    {staleShift(session.opened_at) && (
                      <span data-stale-shift className="mt-2 flex items-start gap-1.5 rounded-lg bg-amber-300/20 px-2.5 py-1.5 text-xs font-semibold text-amber-100">
                        <AlertTriangle size={14} className="shrink-0 mt-px" /> Este turno es de un día anterior. Ciérralo con el conteo y abre uno nuevo para hoy.
                      </span>
                    )}
                  </div>

                  <dl className="grid grid-cols-3 gap-2 text-xs">
                    {([['Apertura', session.opening_amount], ['Cobros', session.sales + session.income], ['Salidas', session.expense + session.withdrawal + session.refund]] as [string, number][]).map(([label, value]) => (
                      <div key={label} className="rounded-lg bg-white/10 px-2.5 py-2">
                        <dt className="text-slate-300">{label}</dt>
                        <dd className="font-bold tabular-nums">{money(value, session?.currency)}</dd>
                      </div>
                    ))}
                  </dl>

                  <div className="flex flex-wrap gap-2 mt-auto">
                    {canOperate && (<button type="button" data-action="move" onClick={() => setMoving(register)} className="flex items-center gap-1.5 px-3 py-2 text-sm font-medium rounded-lg bg-white/10 hover:bg-white/20 transition-colors">
                      <ArrowLeftRight size={15} /> Movimiento
                    </button>)}
                    <button type="button" data-action="view" onClick={() => setViewing(session.id)} className="flex items-center gap-1.5 px-3 py-2 text-sm font-medium rounded-lg bg-white/10 hover:bg-white/20 transition-colors">
                      <Eye size={15} /> Ver turno
                    </button>
                    {canOperate && (<button type="button" data-action="close" onClick={() => setClosing(register)} className="flex items-center gap-1.5 px-3 py-2 text-sm font-bold rounded-lg bg-brand-soft text-brand-ink hover:bg-white transition-colors ml-auto">
                      <Lock size={15} /> Cerrar caja
                    </button>)}
                  </div>
                </>
              ) : (
                <>
                  <p className="text-sm text-slate-500">
                    {inactive ? 'Esta caja está fuera de uso.' : 'Sin turno abierto. Ábrela para cobrar en efectivo en esta sede.'}
                  </p>
                  {!inactive && canOperate && (
                    <button type="button" data-action="open" onClick={() => setOpening(register)} className={`${ghostButton} self-start mt-auto`}>
                      <Unlock size={15} /> Abrir caja
                    </button>
                  )}
                </>
              )}
            </article>
          );
        })}
        {(data?.online?.branches ?? []).map((online) => (
          <article
            key={`online-${online.branch_id}`}
            data-online-register={online.branch_name}
            className="rounded-2xl rounded-tr-[2rem] border border-slate-200/80 bg-white p-5 flex flex-col gap-4"
          >
            <div className="flex items-start justify-between gap-3">
              <div className="flex items-center gap-3 min-w-0">
                <span className="p-2.5 rounded-xl shrink-0 bg-sky-50 text-sky-700"><Globe size={18} /></span>
                <div className="min-w-0">
                  <span className="block text-sm font-bold truncate text-brand-ink">En línea</span>
                  <Link href={`/branches/${online.branch_id}`} className="block text-xs truncate text-slate-500 hover:text-brand-accent hover:underline underline-offset-2">
                    {online.branch_name}
                  </Link>
                </div>
              </div>
              <Badge tone="bg-sky-50 text-sky-700" bold>Siempre abierta</Badge>
            </div>
            <div>
              <span className="block text-[11px] font-bold text-slate-500 uppercase tracking-wider">Cobrado hoy en línea</span>
              <span className="block text-3xl font-black tabular-nums text-brand-ink" data-online-net>{money(online.net, data?.online?.currency)}</span>
              <span className="block text-xs text-slate-500 mt-1">
                {online.count} {online.count === 1 ? 'pago' : 'pagos'} con link o adelanto{online.refunded ? ` · ${money(online.refunded, data?.online?.currency)} devueltos` : ''}. No se suma al efectivo de los turnos.
              </span>
            </div>
            <button type="button" data-action="view-online" onClick={() => setOnlineBranch({ id: online.branch_id, name: online.branch_name })} className={`${ghostButton} self-start mt-auto`}>
              <Eye size={15} /> Ver pagos
            </button>
          </article>
        ))}
      </div>

      {data && registers.length === 0 && (
        <p className="text-sm text-slate-500 px-1">Tu empresa aún no tiene una sucursal activa donde abrir una caja.</p>
      )}

      {(data?.review_over ?? 0) > 0 && data?.review_ready === false && (
        <p className="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2" data-review-not-ready>
          Tu empresa pide revisar los cierres con diferencia, pero falta actualizar la base de datos (php artisan migrate): mientras tanto los cierres no quedan en revisión.
        </p>
      )}

      <DataTable<CashSession>
        title={seesOthers ? 'Turnos cerrados' : 'Mis turnos cerrados'}
        searchTerm={searchTerm}
        onSearchChange={setSearchTerm}
        filterConfigs={filterConfigs}
        filterValues={filters}
        onFilterChange={(id, value) => setFilters((current) => ({ ...current, [id]: value }))}
        dateFilters={[{ id: 'closed_at', label: 'Fecha de cierre', value: (s) => s.closed_at }]}
        sortOptions={[
          { id: 'closed_at', label: 'Fecha de cierre', type: 'date', value: (s) => s.closed_at },
          { id: 'register', label: 'Caja', value: (s) => s.register_name },
          { id: 'branch', label: 'Sede', value: (s) => s.branch_name },
          { id: 'counted', label: 'Efectivo contado', type: 'number', value: (s) => s.closing_amount },
          { id: 'difference', label: 'Diferencia', type: 'number', value: (s) => Math.abs(s.difference ?? 0) },
        ]}
        columns={columns}
        data={rows}
        exportTitle="Turnos de caja"
        exportScreen="cash"
        exportFilters={activeCard ? [activeCard === 'squared' ? 'Tarjeta: Cuadraron' : activeCard === 'review' ? 'Tarjeta: En revisión' : 'Tarjeta: Con diferencia'] : []}
        exportColumns={exportColumns}
        getItemKey={(s) => s.id}
        entityLabel={rows.length === 1 ? 'turno' : 'turnos'}
        metricCards={metricCards}
      />

      <OpenCashPanel register={opening} onClose={() => setOpening(null)} onSaved={load} />
      <CashMovementPanel session={moving?.session ?? null} registerName={moving?.name} onClose={() => setMoving(null)} onSaved={load} />
      <CloseCashPanel session={closing?.session ?? null} registerName={closing?.name} tolerance={data?.tolerance ?? 0} onClose={() => setClosing(null)} onSaved={load} />
      <RegisterPanel isOpen={registerOpen} register={editing} branches={data?.branches ?? []} onClose={() => setRegisterOpen(false)} onSaved={load} />
      <CashSessionPanel sessionId={viewing} onClose={() => setViewing(null)} onChanged={load} />
      <OnlineCashPanel branch={onlineBranch} date={data?.online?.date ?? ''} onClose={() => setOnlineBranch(null)} />
    </div>
  );
}
