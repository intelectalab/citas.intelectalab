'use client';

import { useState } from 'react';
import Link from 'next/link';
import { AlertTriangle, CalendarCheck, ChevronRight, History, Mail, MailCheck, Pencil, Power } from 'lucide-react';
import { CustomerLink } from '@/app/components/common/PersonLink';
import Badge from '@/app/components/common/Badge';
import Switch from '@/app/components/common/Switch';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { DataTable, type Column, type ExportColumn, type MetricCardItem } from '@/app/components/ui/table/DataTable';
import { api } from '@/lib/axios';
import { useLoad } from '@/hooks/useLoad';
import { useAuth } from '@/hooks/useAuth';
import { apiError } from '@/features/appointments/appointments';
import { momentOf } from '@/features/sales/sales';
import { EMAIL_NOTICE } from '@/features/campaigns/campaigns';
import AutomationForm from './AutomationForm';
import { ORIGIN_BADGES, RUN_BADGES, channelLabel, repeatLabel, timingLabel, type Automation, type AutomationItem, type AutomationRun, type AutomationsPayload } from '../automations';
import { useVocabulary } from '@/hooks/useVocabulary';

const iconButton = 'p-1.5 text-slate-500 rounded-lg transition-colors disabled:opacity-50';

export default function AutomationsBoard() {
  const vocab = useVocabulary();
  const { can } = useAuth();
  const [editing, setEditing] = useState<Automation | null>(null);
  const [busyId, setBusyId] = useState<string | null>(null);
  const [onlyActive, setOnlyActive] = useState(false);
  const [tab, setTab] = useState('all');
  const [historySearch, setHistorySearch] = useState('');
  const [historyFilters, setHistoryFilters] = useState<Record<string, string>>({ result: '', automation: '' });
  const [notice, setNotice] = useState('');

  const { data, setData, error, setError, reload } = useLoad<AutomationsPayload>(() => api.get<AutomationsPayload>('/automations').then((res) => res.data), [], (err) => apiError(err, 'No se pudieron cargar las automatizaciones.'));

  const automations = data?.automations ?? [];
  const items = data?.items ?? [];
  const ruleOf = (item: AutomationItem) => (item.origin === 'base' ? automations.find((a) => a.id === item.id) ?? null : null);

  const toggle = async (item: AutomationItem, active: boolean) => {
    try {
      setBusyId(item.id);
      setError('');
      setNotice('');
      if (item.origin === 'base') {
        const res = await api.put<AutomationsPayload>(`/automations/${item.id}`, { active });
        setData(res.data);
      } else {
        await api.put(item.origin === 'survey' ? '/surveys/settings' : `/messaging/notices/${item.trigger_event}`, { enabled: active });
        await reload();
      }
      setNotice(active ? `«${item.name}» quedó encendida.` : `«${item.name}» quedó apagada.`);
    } catch (err) {
      setError(apiError(err, 'No se pudo cambiar la automatización.'));
    } finally {
      setBusyId(null);
    }
  };

  const rows = items.filter((i) => (tab === 'all' || i.type === tab) && (!onlyActive || i.is_active));
  const sentMonth = items.reduce((sum, i) => sum + i.sent_30_days, 0);
  const bookedMonth = items.reduce((sum, i) => sum + (i.booked ?? 0), 0);
  const types = (data?.types ?? []).filter((t) => items.some((i) => i.type === t.key));
  const tabs = [
    { id: 'all', label: 'Todas', count: items.length },
    ...types.map((t) => ({ id: t.key as string, label: t.label, count: items.filter((i) => i.type === t.key).length })),
    { id: 'history', label: 'Historial', count: data?.history.length ?? 0 },
  ];

  const metricCards: MetricCardItem[] = [
    {
      title: `Encendidas de ${items.length}`,
      value: items.filter((i) => i.is_active).length,
      icon: <Power size={18} />,
      iconColorClass: 'text-emerald-600',
      borderColorClass: onlyActive ? 'border-emerald-500 ring-2 ring-emerald-500/20' : 'hover:border-emerald-300',
      onClick: () => setOnlyActive((current) => !current),
    },
    { title: 'Mensajes en 30 días', value: sentMonth, icon: <MailCheck size={18} />, iconColorClass: 'text-sky-600', borderColorClass: '' },
    { title: 'Reservas que trajeron', value: bookedMonth, icon: <CalendarCheck size={18} />, iconColorClass: 'text-brand-accent', borderColorClass: '' },
    { title: 'Promociones con error', value: data?.month?.failed ?? 0, icon: <AlertTriangle size={18} />, iconColorClass: 'text-rose-600', borderColorClass: '', onClick: () => { setTab('history'); setHistoryFilters({ result: 'failed', automation: '' }); } },
    { title: 'Promociones del mes', value: data?.month?.runs ?? 0, icon: <History size={18} />, iconColorClass: 'text-violet-600', borderColorClass: tab === 'history' ? 'border-violet-500 ring-2 ring-violet-500/20' : '', onClick: () => setTab(tab === 'history' ? 'all' : 'history') },
  ];

  const history = data?.history ?? [];
  const historyTerm = historySearch.trim().toLowerCase();
  const historyRows = history.filter((h) =>
    (!historyFilters.result || h.result === historyFilters.result) &&
    (!historyFilters.automation || h.automation === historyFilters.automation) &&
    (!historyTerm || `${h.automation} ${h.customer?.name ?? ''} ${h.reason ?? ''}`.toLowerCase().includes(historyTerm)));

  const historyColumns: Column<AutomationRun>[] = [
    { header: 'Fecha', cell: (h) => <span key={`at-${h.id}`} className="text-xs text-slate-600">{momentOf(h.at)}</span> },
    { header: 'Automatización', cell: (h) => <span key={`a-${h.id}`} className="text-sm font-semibold text-slate-800">{h.automation}</span> },
    { header: vocab.client, cell: (h) => <span key={`c-${h.id}`} className="text-sm">{h.customer ? <CustomerLink id={h.customer.id}>{h.customer.name}</CustomerLink> : '—'}</span> },
    { header: 'Canal', cell: (h) => <span key={`ch-${h.id}`} className="text-sm text-slate-700">{h.channel}</span> },
    {
      header: 'Resultado',
      cell: (h) => (
        <div key={`r-${h.id}`}>
          <Badge tone={RUN_BADGES[h.result]} nowrap>{h.result_label}</Badge>
          {h.reason && <span className="block text-xs text-slate-500 mt-0.5 max-w-xs">{h.reason}</span>}
        </div>
      ),
    },
  ];

  const timingOf = (item: AutomationItem) => {
    const rule = ruleOf(item);
    return item.timing ?? (rule ? timingLabel(rule) : '');
  };

  const switchOf = (i: AutomationItem) => (
    <Switch checked={i.is_active} disabled={busyId !== null} onChange={(next) => toggle(i, next)} label={`${i.is_active ? 'Apagar' : 'Encender'} ${i.name}`} />
  );

  const columns: Column<AutomationItem>[] = [
    {
      header: 'Automatización',
      cell: (i) => (
        <div key={`name-${i.id}`} className="max-w-md space-y-1" data-automation={i.trigger_event} data-origin={i.origin}>
          <span className="flex flex-wrap items-center gap-2">
            <span className="text-sm font-semibold text-slate-800">{i.name}</span>
            <Badge tone={ORIGIN_BADGES[i.origin]} nowrap>{i.origin_label}</Badge>
          </span>
          {i.can_edit && <span className="flex items-center gap-2 py-1 text-xs font-semibold text-slate-600 sm:hidden">{switchOf(i)} {i.is_active ? 'Encendida' : 'Apagada'}</span>}
          <span className="flex flex-wrap items-center gap-1 text-xs text-slate-600">
            {[i.when.replace(/\.$/, ''), timingOf(i), channelLabel(i.channel)].filter(Boolean).map((step, index) => (
              <span key={index} className="inline-flex items-center gap-1">{index > 0 && <ChevronRight size={12} className="text-slate-500" />}{step}</span>
            ))}
          </span>
          {i.is_active && i.blocked_reason && <span className="flex items-center gap-1 text-xs font-semibold text-amber-800" data-blocked><AlertTriangle size={12} /> {i.blocked_reason}</span>}
        </div>
      ),
    },
    {
      header: 'Mensajes en 30 días',
      cell: (i) => <span key={`sent-${i.id}`} className="text-sm font-bold text-brand-ink">{i.sent_30_days}</span>,
    },
    {
      header: 'Reservas',
      cell: (i) => <span key={`booked-${i.id}`} className="text-sm font-bold text-brand-ink">{i.booked ?? '—'}</span>,
    },
    {
      header: 'Estado',
      cell: (i) => (
        <div key={`state-${i.id}`} className="flex items-center gap-2">
          {i.can_edit && switchOf(i)}
          <Badge tone={i.is_active ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'} nowrap data-state={i.is_active ? 'on' : 'off'}>
            {i.is_active ? 'Encendida' : 'Apagada'}
          </Badge>
        </div>
      ),
    },
    {
      header: 'Acciones',
      cell: (i) => {
        const rule = ruleOf(i);
        if (!i.can_edit) return <span key={`actions-${i.id}`} className="text-sm text-slate-500">—</span>;
        return rule ? (
          <button key={`actions-${i.id}`} type="button" title="Editar" aria-label={`Editar ${i.name}`} data-edit-automation={i.trigger_event} onClick={() => { setNotice(''); setEditing(rule); }} className={`${iconButton} hover:text-brand-ink hover:bg-slate-100`}>
            <Pencil size={16} />
          </button>
        ) : (
          <Link key={`actions-${i.id}`} href={i.origin === 'survey' ? '/surveys' : '/settings#correo'} title={i.origin === 'survey' ? 'Editar en Encuestas y reseñas' : 'Editar el texto en Configuración'} aria-label={`Editar ${i.name}`} data-edit-automation={i.trigger_event} className={`${iconButton} inline-flex hover:text-brand-ink hover:bg-slate-100`}>
            <Pencil size={16} />
          </Link>
        );
      },
    },
  ];

  const exportColumns: ExportColumn<AutomationItem>[] = [
    { header: 'Automatización', value: (i) => i.name },
    { header: 'Origen', value: (i) => i.origin_label },
    { header: 'Tipo', value: (i) => i.type_label },
    { header: 'Cuándo', value: (i) => i.when },
    { header: 'Envío', value: (i) => timingOf(i) },
    { header: 'Repetición', value: (i) => { const rule = ruleOf(i); return rule ? repeatLabel(rule.repeat_days) : ''; } },
    { header: 'Canal', value: (i) => channelLabel(i.channel) },
    { header: 'Estado', value: (i) => (i.is_active ? 'Encendida' : 'Apagada') },
    { header: 'Mensajes en 30 días', type: 'number', value: (i) => i.sent_30_days },
    { header: 'Reservas', type: 'number', value: (i) => i.booked ?? 0 },
  ];

  return (
    <div className="space-y-6 mb-8" data-automations>
      {data && data.email.state !== 'ok' && (
        <div className={`flex flex-wrap items-center justify-between gap-3 rounded-2xl border px-4 py-3 ${EMAIL_NOTICE[data.email.state]}`} data-email-state={data.email.state}>
          <span className="flex items-center gap-2 text-sm font-semibold"><Mail size={16} /> {data.email.label}</span>
          {can('settings.view') && <Link href="/settings#correo" className="text-xs font-bold underline underline-offset-2">Configurar el correo</Link>}
        </div>
      )}

      <ErrorAlert message={error} />
      <SuccessAlert message={notice} />

      {tab === 'history' ? (
        <DataTable<AutomationRun>
          title="Historial de ejecuciones"
          tabs={tabs}
          activeTab={tab}
          onTabChange={setTab}
          searchTerm={historySearch}
          onSearchChange={setHistorySearch}
          filterConfigs={[
            { id: 'result', label: 'Resultado', type: 'select', options: [{ value: 'sent', label: 'Enviado' }, { value: 'failed', label: 'Con error' }, { value: 'retrying', label: 'Reintentando' }, { value: 'skipped', label: 'No se envió' }] },
            { id: 'automation', label: 'Automatización', type: 'select', options: [...new Set(history.map((h) => h.automation))].map((name) => ({ value: name, label: name })) },
          ]}
          filterValues={historyFilters}
          onFilterChange={(id, value) => setHistoryFilters((current) => ({ ...current, [id]: String(value ?? '') }))}
          dateFilters={[{ id: 'at', label: 'Fecha', value: (h) => h.at }]}
          columns={historyColumns}
          data={historyRows}
          getItemKey={(h) => h.id}
          entityLabel={historyRows.length === 1 ? 'ejecución' : 'ejecuciones'}
          metricCards={metricCards}
          exportTitle="Historial_Automatizaciones"
          exportScreen="automation_runs"
          exportColumns={[
            { header: 'Fecha', type: 'datetime', value: (h) => h.at },
            { header: 'Automatización', value: (h) => h.automation },
            { header: vocab.client, value: (h) => h.customer?.name ?? '' },
            { header: 'Canal', value: (h) => h.channel },
            { header: 'Resultado', value: (h) => h.result_label },
            { header: 'Motivo', value: (h) => h.reason ?? '' },
          ]}
        />
      ) : (
        <DataTable<AutomationItem>
          title="Automatizaciones"
          tabs={tabs}
          activeTab={tab}
          onTabChange={setTab}
          columns={columns}
          data={rows}
          getItemKey={(i) => i.id}
          entityLabel="automatizaciones"
          metricCards={metricCards}
          exportTitle="Automatizaciones"
          exportScreen="automations"
          exportColumns={exportColumns}
        />
      )}

      <p className="text-sm text-slate-500 px-1">
        Los avisos y las encuestas acompañan cada cita. Las promociones vienen apagadas con un texto de ejemplo: les llegan solo a quienes aceptaron recibir promociones, de {data?.hours.from ?? 9}:00 a {data?.hours.until ?? 20}:00, y cada {vocab.client.toLowerCase()} recibe como máximo una por día. &quot;Reservas&quot; cuenta a quienes reservaron en los {data?.booked_days ?? 7} días siguientes al mensaje.
      </p>

      <AutomationForm
        automation={editing}
        options={data}
        onClose={() => setEditing(null)}
        onSaved={(payload) => { setData(payload); setNotice(payload.message ?? 'Automatización guardada.'); }}
      />
    </div>
  );
}
