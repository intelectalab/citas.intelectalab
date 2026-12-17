'use client';

import { useEffect, useState } from 'react';
import QRCode from 'qrcode';
import { Check, Copy, Download, ExternalLink } from 'lucide-react';
import Button from '@/app/components/common/Button';

export default function ListingShare({ url, slug }: { url: string; slug: string }) {
  const [qr, setQr] = useState('');
  const [copied, setCopied] = useState<'' | 'ok' | 'error'>('');

  useEffect(() => {
    QRCode.toDataURL(url, { width: 1024, margin: 2 }).then(setQr).catch(() => setQr(''));
  }, [url]);

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(url);
      setCopied('ok');
      setTimeout(() => setCopied(''), 2000);
    } catch {
      setCopied('error');
    }
  };

  const download = () => {
    if (!qr) return;
    const link = document.createElement('a');
    link.href = qr;
    link.download = `qr-ficha-${slug}.png`;
    link.click();
  };

  return (
    <div className="mt-3 flex flex-wrap items-center gap-4" data-marketplace-share>
      <div className="space-y-2 min-w-0">
        <p className="text-xs text-slate-500">Comparte tu ficha en tus redes, en WhatsApp o imprime el código en tu local: quien la abre ve tus servicios, tus reseñas y reserva.</p>
        <p className="text-xs font-semibold text-slate-700 break-all" data-marketplace-url>{url}</p>
        <div className="flex flex-wrap gap-2">
          <a href={url} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1.5 text-sm font-semibold text-brand-accent hover:text-brand-ink" data-marketplace-view>
            <ExternalLink size={14} /> Ver mi ficha
          </a>
          <Button variant="secondary" type="button" onClick={copy} className="inline-flex items-center gap-1.5" data-action="copy-listing">
            {copied === 'ok' ? <><Check size={15} /> Copiado</> : <><Copy size={15} /> Copiar enlace</>}
          </Button>
        </div>
        {copied === 'error' && <p className="text-xs text-amber-800" data-copy-failed>Tu navegador no dejó copiar. Selecciona el enlace de arriba y cópialo a mano.</p>}
      </div>
      {qr && (
        <div className="flex items-center gap-3">
          <img src={qr} alt="Código QR de tu ficha" className="w-24 h-24 rounded-xl border border-slate-200" data-marketplace-qr />
          <Button variant="secondary" type="button" onClick={download} className="inline-flex items-center gap-1.5" data-action="download-listing-qr">
            <Download size={15} /> Descargar QR
          </Button>
        </div>
      )}
    </div>
  );
}
