'use client';

import { useEffect, useState } from 'react';
import QRCode from 'qrcode';
import { Check, Copy, Download } from 'lucide-react';
import type { InboxSettings } from '../messages';

const small = 'inline-flex items-center gap-1.5 rounded-lg border border-slate-200 px-3 py-2 text-xs font-semibold text-brand-ink hover:bg-slate-50';

export default function InboxLinks({ links }: { links: InboxSettings['links'] }) {
  const [qr, setQr] = useState('');
  const [copied, setCopied] = useState<'' | 'ok' | 'error'>('');

  useEffect(() => {
    if (!links.qr) return;
    QRCode.toDataURL(links.qr, { width: 1024, margin: 2 }).then(setQr).catch(() => setQr(''));
  }, [links.qr]);

  if (!links.microsite || !links.qr) return <p className="text-sm text-slate-600">Cuando conectes el WhatsApp de tu negocio, aquí tendrás tu enlace y tu código QR.</p>;

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(links.microsite!);
      setCopied('ok');
      setTimeout(() => setCopied(''), 2000);
    } catch {
      setCopied('error');
    }
  };

  return (
    <div className="flex flex-wrap items-start gap-4" data-inbox-links>
      {qr && (
        <div className="space-y-2 text-center">
          {/* eslint-disable-next-line @next/next/no-img-element */}
          <img src={qr} alt="Código QR que abre tu WhatsApp" className="h-28 w-28 rounded-lg border border-slate-200" />
          <a href={qr} download="qr-whatsapp.png" className={small}><Download size={13} /> Descargar</a>
        </div>
      )}
      <div className="min-w-0 flex-1 basis-52 space-y-2">
        <p className="text-sm text-slate-600">Quien escanea el código o toca el enlace abre tu WhatsApp con un mensaje listo. Ese mensaje lleva una marca corta: así se sabe de dónde llegó.</p>
        <p className="break-all text-xs text-slate-700">{links.microsite}</p>
        <button type="button" onClick={copy} className={small}>{copied === 'ok' ? <><Check size={13} /> Copiado</> : <><Copy size={13} /> Copiar el enlace para tu página</>}</button>
        {copied === 'error' && <p className="text-xs text-rose-700">No se pudo copiar: selecciona el enlace y cópialo.</p>}
      </div>
    </div>
  );
}
