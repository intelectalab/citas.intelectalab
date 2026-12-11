'use client';

import { useState } from 'react';
import { ClipboardList, Download, Loader2 } from 'lucide-react';
import SectionTitle from '@/app/components/common/SectionTitle';
import { PagedList } from '@/app/components/common/Pager';
import { api } from '@/lib/axios';

import type { PortalSchemas } from '@/types/panel';
export type PortalRecordsData = PortalSchemas['PortalRecordsData'];
type PortalRecord = PortalSchemas['PortalRecord'];

const day = (value: string | null) => (value ? new Date(value.length === 10 ? `${value}T12:00:00` : value).toLocaleDateString('es-PE', { day: 'numeric', month: 'long', year: 'numeric' }) : '');

export default function PortalRecords({ data }: { data: PortalRecordsData }) {
  const [downloading, setDownloading] = useState<string | null>(null);
  const [error, setError] = useState('');

  const download = async (record: PortalRecord) => {
    try {
      setDownloading(record.id);
      setError('');
      const res = await api.get(`/portal/records/${record.id}/pdf`, { responseType: 'blob' });
      const url = URL.createObjectURL(res.data);
      const link = document.createElement('a');
      link.href = url;
      link.download = `${record.name ?? 'Ficha'} ${record.date?.slice(0, 10) ?? ''}`.trim() + '.pdf';
      document.body.appendChild(link);
      link.click();
      link.remove();
      URL.revokeObjectURL(url);
    } catch {
      setError('No se pudo descargar la ficha.');
    } finally {
      setDownloading(null);
    }
  };

  return (
    <section className="bg-white rounded-3xl border border-slate-200/80 shadow-xs overflow-hidden" data-card="portal-records">
      <div className="px-5 pt-5 pb-3">
        <SectionTitle><ClipboardList size={16} className="text-brand-accent" /> Mis indicaciones</SectionTitle>
        <p className="text-xs text-slate-500 mt-1">Lo que te dejaron en cada atención y las fichas que compartieron contigo.</p>
        {error && <p role="alert" className="mt-3 text-sm text-red-600 bg-red-50 border border-red-100 rounded-xl px-4 py-3">{error}</p>}
      </div>
      <div className="border-t border-slate-100">
        <PagedList
          items={data.records}
          empty="Aún no tienes indicaciones."
          renderRow={(record) => (
            <li key={record.id} className="px-5 py-4 space-y-2.5" data-portal-record={record.name ?? ''}>
              <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                  <span className="block text-sm font-bold text-slate-800">{record.service ?? record.name}</span>
                  <span className="block text-xs text-slate-500 first-letter:uppercase">
                    {[day(record.date), record.professional, record.dependent].filter(Boolean).join(' · ')}
                  </span>
                </div>
                {record.shared && (
                  <button
                    type="button"
                    data-action="record-pdf"
                    disabled={downloading === record.id}
                    onClick={() => download(record)}
                    className="inline-flex items-center gap-1.5 px-3 py-2 text-xs font-semibold text-slate-600 border border-slate-200 rounded-xl hover:border-slate-300 disabled:opacity-50 shrink-0"
                  >
                    {downloading === record.id ? <Loader2 size={13} className="animate-spin" /> : <Download size={13} />} Ficha en PDF
                  </button>
                )}
              </div>
              {record.indications.length > 0 && (
                <div className="rounded-xl bg-brand-soft/15 border border-brand-soft/50 px-3 py-2 space-y-1.5" data-record-indications>
                  {record.indications.map((line, index) => (
                    <div key={index} className="text-xs">
                      <span className="block font-bold text-brand-ink">{line.label}</span>
                      <span className="block text-slate-700 whitespace-pre-line">{line.value}</span>
                    </div>
                  ))}
                </div>
              )}
              {record.details.length > 0 && (
                <dl className="rounded-xl border border-slate-100 divide-y divide-slate-100 text-xs" data-record-details>
                  {record.details.map((line, index) => (
                    <div key={index} className="px-3 py-2">
                      <dt className="font-semibold text-slate-600">{line.label}</dt>
                      <dd className="text-slate-700 whitespace-pre-line">{line.value}</dd>
                    </div>
                  ))}
                </dl>
              )}
            </li>
          )}
        />
      </div>
    </section>
  );
}
