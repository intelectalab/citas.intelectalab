'use client';

import { useState } from 'react';
import { ExternalLink, Loader2, PenSquare } from 'lucide-react';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';

export async function openCms(): Promise<void> {
  const res = await api.post('/admin/cms/ticket');
  const form = document.createElement('form');
  form.method = 'POST';
  form.action = res.data.url ?? '/cms/entrar';
  const input = document.createElement('input');
  input.type = 'hidden';
  input.name = 'ticket';
  input.value = res.data.ticket;
  form.appendChild(input);
  document.body.appendChild(form);
  form.submit();
  form.remove();
}

export default function CmsLink({ what }: { what: string }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const open = async () => {
    try {
      setBusy(true);
      setError('');
      await openCms();
    } catch (err) {
      setError(apiError(err, 'No se pudo abrir el gestor de contenidos.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <section className="bg-brand-soft/15 border border-brand-soft/40 rounded-2xl p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-3" data-cms-link>
      <div className="space-y-1 min-w-0">
        <p className="font-bold text-brand-ink flex items-center gap-2"><PenSquare size={17} className="text-brand-accent shrink-0" /> {what} se edita en el gestor de contenidos</p>
        <p className="text-xs text-slate-600">Ahí están los textos de la portada, las páginas de cada rubro, las imágenes, las preguntas frecuentes y lo que ve Google. El blog se escribe aquí, en Plataforma → Blog. Entras con tu mismo usuario; con «Salir» vuelves aquí.</p>
        {error && <p className="text-xs text-rose-700" role="alert">{error}</p>}
      </div>
      <button type="button" onClick={open} disabled={busy} data-cms-open className="shrink-0 inline-flex items-center justify-center gap-2 bg-brand hover:bg-brand-hover text-white font-bold text-sm px-4 py-2.5 rounded-xl cursor-pointer disabled:opacity-60">
        {busy ? <Loader2 size={16} className="animate-spin" /> : <ExternalLink size={16} />} Abrir el gestor de contenidos
      </button>
    </section>
  );
}
