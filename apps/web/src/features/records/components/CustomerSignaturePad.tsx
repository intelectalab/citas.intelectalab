'use client';

import { useEffect, useRef, useState } from 'react';
import { Eraser, PenLine, Trash2 } from 'lucide-react';
import { api } from '@/lib/axios';
import { formatDateTime } from '@/features/appointments/appointments';
import type { CareRecord } from '../records';

interface Props {
  record: CareRecord | null;
  canSign: boolean;
  customerName: string;
  ensureRecord: () => Promise<CareRecord | null>;
  onSaved: (record: CareRecord) => void;
  onError: (message: string) => void;
}

const WIDTH = 600;
const HEIGHT = 200;

export default function CustomerSignaturePad({ record, canSign, customerName, ensureRecord, onSaved, onError }: Props) {
  const canvas = useRef<HTMLCanvasElement>(null);
  const drawing = useRef(false);
  const [drawn, setDrawn] = useState(false);
  const [redo, setRedo] = useState(false);
  const [busy, setBusy] = useState(false);
  const [image, setImage] = useState<string | null>(null);
  const signedAt = record?.customer_signed_at ?? null;
  const isDraft = !record || record.status === 'draft';

  useEffect(() => {
    setImage(null);
    if (!record?.id || !signedAt) return;
    let url: string | null = null;
    api.get<Blob>(`/care-records/${record.id}/customer-signature`, { responseType: 'blob' })
      .then((res) => { url = URL.createObjectURL(res.data); setImage(url); })
      .catch(() => setImage(null));
    return () => { if (url) URL.revokeObjectURL(url); };
  }, [record?.id, signedAt]);

  const showPad = canSign && (!signedAt || redo);

  useEffect(() => {
    if (!showPad) return;
    const ctx = canvas.current?.getContext('2d');
    if (!ctx) return;
    ctx.clearRect(0, 0, WIDTH, HEIGHT);
    ctx.lineWidth = 2.5;
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';
    ctx.strokeStyle = '#0f172a';
    setDrawn(false);
  }, [showPad]);

  const point = (e: React.PointerEvent<HTMLCanvasElement>) => {
    const box = e.currentTarget.getBoundingClientRect();
    return { x: ((e.clientX - box.left) / box.width) * WIDTH, y: ((e.clientY - box.top) / box.height) * HEIGHT };
  };

  const start = (e: React.PointerEvent<HTMLCanvasElement>) => {
    const ctx = canvas.current?.getContext('2d');
    if (!ctx) return;
    e.preventDefault();
    e.currentTarget.setPointerCapture(e.pointerId);
    drawing.current = true;
    const { x, y } = point(e);
    ctx.beginPath();
    ctx.moveTo(x, y);
    ctx.lineTo(x + 0.1, y + 0.1);
    ctx.stroke();
    setDrawn(true);
  };

  const move = (e: React.PointerEvent<HTMLCanvasElement>) => {
    if (!drawing.current) return;
    const ctx = canvas.current?.getContext('2d');
    if (!ctx) return;
    e.preventDefault();
    const { x, y } = point(e);
    ctx.lineTo(x, y);
    ctx.stroke();
  };

  const end = () => {
    drawing.current = false;
  };

  const clear = () => {
    canvas.current?.getContext('2d')?.clearRect(0, 0, WIDTH, HEIGHT);
    setDrawn(false);
  };

  const save = async () => {
    if (!canvas.current || !drawn) return;
    const signature = canvas.current.toDataURL('image/png');
    try {
      setBusy(true);
      const target = record ?? await ensureRecord();
      if (!target) return;
      const res = await api.put<CareRecord>(`/care-records/${target.id}/customer-signature`, { signature });
      setRedo(false);
      onSaved(res.data);
    } catch (err: any) {
      onError(err?.response?.data?.errors?.signature?.[0] || err?.response?.data?.message || 'No se pudo guardar la firma.');
    } finally {
      setBusy(false);
    }
  };

  const remove = async () => {
    if (!record) return;
    try {
      setBusy(true);
      const res = await api.delete<CareRecord>(`/care-records/${record.id}/customer-signature`);
      setRedo(false);
      onSaved(res.data);
    } catch (err: any) {
      onError(err?.response?.data?.errors?.signature?.[0] || err?.response?.data?.message || 'No se pudo borrar la firma.');
    } finally {
      setBusy(false);
    }
  };

  if (!showPad && !signedAt) return null;

  return (
    <div className="space-y-2" data-customer-signature>
      <span className="flex items-center gap-1.5 text-xs font-semibold text-slate-700">
        <PenLine size={13} /> Firma de {customerName}
      </span>

      {showPad ? (
        <>
          <canvas
            ref={canvas}
            width={WIDTH}
            height={HEIGHT}
            aria-label={`Recuadro para que firme ${customerName}`}
            data-signature-pad
            onPointerDown={start}
            onPointerMove={move}
            onPointerUp={end}
            onPointerLeave={end}
            onPointerCancel={end}
            className="w-full h-auto aspect-[3/1] rounded-lg border border-dashed border-slate-300 bg-white cursor-crosshair touch-none"
          />
          <p className="text-xs text-slate-500">Que firme con el dedo, el lápiz o el mouse dentro del recuadro.</p>
          <div className="flex flex-wrap justify-end gap-2">
            {redo && (
              <button type="button" onClick={() => setRedo(false)} className="px-3 py-1.5 text-xs font-semibold text-slate-600 bg-slate-100 hover:bg-slate-200 rounded-lg">
                Cancelar
              </button>
            )}
            <button type="button" data-clear-signature disabled={!drawn || busy} onClick={clear} className="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-semibold text-slate-600 bg-slate-100 hover:bg-slate-200 rounded-lg disabled:opacity-50">
              <Eraser size={13} /> Borrar
            </button>
            <button type="button" data-save-signature disabled={!drawn || busy} onClick={save} className="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-semibold text-white bg-brand hover:bg-brand-hover rounded-lg disabled:opacity-50">
              <PenLine size={13} /> {busy ? 'Guardando...' : 'Guardar firma'}
            </button>
          </div>
        </>
      ) : (
        <div className="flex items-center gap-3 rounded-lg border border-slate-200 bg-white p-2">
          {image ? <img src={image} alt={`Firma de ${customerName}`} className="h-16 w-auto max-w-[60%] object-contain" data-signature-image /> : <span className="h-16" />}
          <div className="flex-1 min-w-0 text-xs text-slate-500">
            Firmó el {signedAt ? formatDateTime(signedAt) : ''}
          </div>
          {canSign && isDraft && (
            <div className="flex gap-1">
              <button type="button" title="Volver a firmar" onClick={() => setRedo(true)} className="p-1.5 text-slate-500 hover:text-brand-ink hover:bg-slate-100 rounded-lg">
                <PenLine size={14} />
              </button>
              <button type="button" title="Quitar la firma" data-remove-signature disabled={busy} onClick={remove} className="p-1.5 text-slate-500 hover:text-red-600 hover:bg-red-50 rounded-lg">
                <Trash2 size={14} />
              </button>
            </div>
          )}
        </div>
      )}
    </div>
  );
}
