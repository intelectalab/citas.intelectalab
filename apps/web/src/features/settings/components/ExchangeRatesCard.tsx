'use client';

import { useCallback, useEffect, useState } from 'react';
import { ArrowLeftRight, PencilLine, RefreshCw, Trash2 } from 'lucide-react';
import { api } from '@/lib/axios';
import Button from '@/app/components/common/Button';
import Select from '@/app/components/common/Select';
import DateField from '@/app/components/common/DateField';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { PagedList } from '@/app/components/common/Pager';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import type { ConfiguracionSchemas } from '@/types/panel';

type Rates = ConfiguracionSchemas['ExchangeRates'];
type Saved = ConfiguracionSchemas['ExchangeRatesSaved'];

const cleanRate = (text: string) => {
  const [whole, ...rest] = text.replace(',', '.').replace(/[^\d.]/g, '').split('.');
  return rest.length ? `${whole}.${rest.join('').slice(0, 6)}` : whole;
};
const shown = (value: number) => Number(value.toFixed(value >= 1 ? 4 : 6)).toString();
const day = (iso: string) => {
  const [y, m, d] = iso.split('-');
  return `${d}/${m}/${y}`;
};

interface ExchangeRatesCardProps {
  canEdit: boolean;
  baseCode: string;
  onDirtyChange?: (dirty: boolean) => void;
}

export default function ExchangeRatesCard({ canEdit, baseCode, onDirtyChange }: ExchangeRatesCardProps) {
  const [data, setData] = useState<Rates | null>(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [open, setOpen] = useState(false);
  const [currency, setCurrency] = useState('');
  const [rate, setRate] = useState('');
  const [date, setDate] = useState('');
  const [formError, setFormError] = useState('');
  const [saving, setSaving] = useState(false);
  const [busy, setBusy] = useState('');

  const load = useCallback(() => {
    api.get<Rates>('/currency/rates')
      .then((res) => { setData(res.data); setError(''); })
      .catch((err) => setError(apiError(err, 'No se pudo cargar el tipo de cambio.')));
  }, []);

  useEffect(() => { load(); }, [load, baseCode]);

  const dirty = open && rate.trim() !== '';
  useEffect(() => { onDirtyChange?.(dirty); }, [dirty, onDirtyChange]);

  const openForm = (code?: string) => {
    setCurrency(code ?? data?.current[0]?.currency.code ?? '');
    setRate('');
    setDate(data?.today ?? '');
    setFormError('');
    setOpen(true);
  };

  const save = async () => {
    try {
      setSaving(true);
      setFormError('');
      const res = await api.post<Saved>('/currency/rates', { currency, rate: Number(rate), date });
      setData(res.data);
      setNotice(res.data.message);
      setRate('');
      setOpen(false);
    } catch (err) {
      setFormError(apiError(err, 'No se pudo guardar el tipo de cambio.'));
    } finally {
      setSaving(false);
    }
  };

  const run = async (key: string, call: () => Promise<{ data: Saved }>) => {
    try {
      setBusy(key);
      setError('');
      const res = await call();
      setData(res.data);
      setNotice(res.data.message);
    } catch (err) {
      setError(apiError(err, 'No se pudo completar.'));
    } finally {
      setBusy('');
    }
  };

  if (!data) {
    return error ? <ErrorAlert message={error} /> : null;
  }

  if (data.current.length === 0) return null;

  const base = data.base;
  const picked = data.current.find((c) => c.currency.code === currency);

  return (
    <div className="border border-slate-200 rounded-xl px-4 py-3 space-y-3" data-card="exchange-rates">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0">
          <span className="flex items-center gap-1.5 text-sm font-bold text-slate-800"><ArrowLeftRight size={14} className="text-brand-accent" /> Tipo de cambio del día</span>
          <span className="block text-xs text-slate-500">
            {data.provider
              ? `Se trae solo cada mañana de ${data.provider}. Si lo escribes a mano para un día, vale lo que escribiste.`
              : 'Aún no hay un proveedor conectado: escríbelo a mano cada vez que cambie. Se usa para mostrar cuánto equivale lo cobrado en otra moneda.'}
          </span>
        </div>
        {canEdit && (
          <div className="flex flex-wrap gap-2">
            {data.provider && (
              <Button type="button" variant="secondary" data-action="refresh-rates" disabled={busy === 'refresh'} onClick={() => run('refresh', () => api.post<Saved>('/currency/rates/refresh'))}>
                <RefreshCw size={14} className={busy === 'refresh' ? 'animate-spin' : ''} /> Traer el de hoy
              </Button>
            )}
            <Button type="button" variant="primary" data-action="write-rate" onClick={() => openForm()}>
              <PencilLine size={14} /> Anotar a mano
            </Button>
          </div>
        )}
      </div>

      <SuccessAlert message={notice} />
      <ErrorAlert message={error} />

      <ul className="grid gap-2 sm:grid-cols-2" data-rates-current>
        {data.current.map((row) => (
          <li key={row.currency.code} className="rounded-lg bg-slate-50 border border-slate-100 px-3 py-2" data-rate-current={row.currency.code}>
            {row.rate !== null ? (
              <>
                <span className="block text-sm font-bold text-slate-800">1 {row.currency.symbol} = {shown(row.rate)} {base.symbol}</span>
                <span className={`block text-xs ${row.is_today ? 'text-slate-500' : 'text-amber-700'}`}>
                  {row.is_today ? 'De hoy' : `Del ${day(row.date ?? '')}: aún no hay uno de hoy`} · {row.source}
                </span>
              </>
            ) : (
              <>
                <span className="block text-sm font-semibold text-slate-700">{row.currency.name} ({row.currency.symbol})</span>
                <span className="block text-xs text-slate-500">Sin tipo de cambio anotado.</span>
              </>
            )}
            {canEdit && !row.is_today && (
              <button type="button" onClick={() => openForm(row.currency.code)} className="mt-1 text-[11px] font-semibold text-brand-accent hover:text-brand-ink">Anotar el de hoy</button>
            )}
          </li>
        ))}
      </ul>

      {data.recent.length > 0 && (
        <div className="border border-slate-100 rounded-xl overflow-hidden flex flex-col" data-rates-recent>
          <span className="px-4 pt-3 text-[11px] font-bold text-slate-500">Últimos anotados</span>
          <PagedList
            items={data.recent}
            empty="Sin tipos de cambio."
            renderRow={(row) => (
              <li key={row.id} className="px-4 py-2 text-sm flex items-center justify-between gap-2" data-rate-row={row.id}>
                <div className="min-w-0">
                  <span className="block text-slate-700">{day(row.date)} · 1 {row.currency.symbol} = {shown(row.rate)} {base.symbol}</span>
                  <span className="block text-xs text-slate-500">{row.source}{row.by ? ` · ${row.by}` : ''}</span>
                </div>
                {canEdit && row.manual && (
                  <button
                    type="button"
                    aria-label="Quitar este tipo de cambio"
                    data-remove-rate={row.id}
                    disabled={busy === row.id}
                    onClick={() => run(row.id, () => api.delete<Saved>(`/currency/rates/${row.id}`))}
                    className="p-1.5 text-slate-500 hover:text-red-600 rounded-lg hover:bg-red-50 transition-colors"
                  >
                    <Trash2 size={14} />
                  </button>
                )}
              </li>
            )}
          />
        </div>
      )}

      <FormDrawer isOpen={open} onClose={() => setOpen(false)} title="Anotar el tipo de cambio" subtitle={`Cuántos ${base.symbol} vale cada moneda`} icon={<ArrowLeftRight size={20} />}>
        <div className="flex flex-col h-full justify-between">
          <div className="space-y-5 overflow-y-auto flex-1 pr-1 pb-4">
            <div>
              <span className={labelClass}>Moneda</span>
              <Select ariaLabel="Moneda del tipo de cambio" clearable={false} value={currency} onChange={(e) => setCurrency(String(e.target.value))} options={data.current.map((c) => ({ label: `${c.currency.name} (${c.currency.symbol})`, value: c.currency.code }))} />
            </div>
            <div>
              <label className={labelClass} htmlFor="exchange-rate-value">1 {picked?.currency.symbol ?? ''} equivale a ({base.symbol})</label>
              <input
                id="exchange-rate-value"
                inputMode="decimal"
                className={inputClass}
                value={rate}
                placeholder={picked?.rate ? shown(picked.rate) : 'Por ejemplo 3.75'}
                onChange={(e) => setRate(cleanRate(e.target.value))}
              />
              <p className="text-xs text-slate-500 mt-1.5">Escribe el tipo de cambio que usas para cobrar, por ejemplo el de venta del banco.</p>
            </div>
            <div>
              <span className={labelClass}>Fecha</span>
              <DateField ariaLabel="Fecha del tipo de cambio" value={date} max={data.today} onChange={setDate} />
            </div>
            <ErrorAlert message={formError} />
          </div>
          <div className="flex items-center justify-end gap-3 pt-4 border-t border-slate-100">
            <Button type="button" variant="secondary" onClick={() => setOpen(false)}>Cancelar</Button>
            <Button type="button" variant="primary" data-submit="exchange-rate" disabled={saving || !currency || !(Number(rate) > 0) || !date} onClick={save}>
              {saving ? 'Guardando...' : 'Guardar'}
            </Button>
          </div>
        </div>
      </FormDrawer>
    </div>
  );
}
