'use client';

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { Megaphone } from 'lucide-react';
import { api } from '@/lib/axios';
import { useVocabulary } from '@/hooks/useVocabulary';
import type { Audience, CampaignChannel } from '@/features/campaigns/campaigns';
import { segmentLabel } from '../insights';

export const audienceChannel = (audience: Audience): CampaignChannel => {
  const email = audience.channels?.email?.eligible ?? 0;
  const whatsapp = audience.channels?.whatsapp?.eligible ?? 0;
  if (email > 0 && whatsapp > 0) return 'both';
  return whatsapp > 0 ? 'whatsapp' : 'email';
};

export default function SegmentBar({ segment }: { segment: string }) {
  const vocab = useVocabulary();
  const [audience, setAudience] = useState<Audience | null>(null);

  useEffect(() => {
    let current = true;
    setAudience(null);
    api.post<Audience>('/campaigns/audience', { group: segment, channel: 'both' })
      .then((res) => { if (current) setAudience(res.data); })
      .catch(() => { if (current) setAudience(null); });
    return () => { current = false; };
  }, [segment]);

  if (!audience || audience.total === 0) return null;

  const { eligible, total } = audience;
  const one = eligible === 1;

  return (
    <div className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white px-4 py-3" data-segment-bar={segment} data-eligible={eligible}>
      <p className="text-sm text-slate-700">
        <span className="font-bold text-brand-ink">{segmentLabel(segment, vocab.pick)}.</span>{' '}
        {eligible > 0
          ? `Puedes escribirle a ${eligible} de ${total}: ${one ? 'aceptó' : 'aceptaron'} recibir promociones y ${one ? 'tiene' : 'tienen'} correo o celular.`
          : `Todavía nadie de este grupo aceptó recibir promociones, así que no se les puede escribir.`}
      </p>
      {eligible > 0 && (
        <Link href={`/campaigns?grupo=${segment}&canal=${audienceChannel(audience)}`} data-action="write-segment" className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-brand text-white text-sm font-bold hover:bg-brand-hover">
          <Megaphone size={16} /> {one ? `Escríbele a ${eligible}` : `${vocab.pick('client', 'Escríbeles a los', 'Escríbeles a las')} ${eligible}`}
        </Link>
      )}
    </div>
  );
}
