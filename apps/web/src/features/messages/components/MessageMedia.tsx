'use client';

import { useEffect, useRef, useState } from 'react';
import { Paperclip, Pause, Play } from 'lucide-react';
import { api } from '@/lib/axios';
import type { WhatsAppMessage } from '../messages';

export default function MessageMedia({ id, media }: { id: string; media: NonNullable<WhatsAppMessage['media']> }) {
  const [busy, setBusy] = useState(false);
  const [failed, setFailed] = useState(false);
  const [playing, setPlaying] = useState(false);
  const player = useRef<HTMLAudioElement | null>(null);
  const url = useRef('');
  const audio = Boolean(media.mime?.startsWith('audio/'));

  useEffect(() => () => {
    player.current?.pause();
    if (url.current) URL.revokeObjectURL(url.current);
  }, []);

  const fetchUrl = async () => {
    const res = await api.get(`/whatsapp/messages/${id}/media`, { responseType: 'blob' });
    return URL.createObjectURL(res.data as Blob);
  };

  const run = async (action: () => Promise<void>) => {
    try {
      setBusy(true);
      setFailed(false);
      await action();
    } catch {
      setFailed(true);
      setPlaying(false);
    } finally {
      setBusy(false);
    }
  };

  const open = () => run(async () => {
    const link = await fetchUrl();
    window.open(link, '_blank', 'noopener');
    setTimeout(() => URL.revokeObjectURL(link), 60000);
  });

  const listen = () => run(async () => {
    if (playing) {
      player.current?.pause();
      return;
    }
    if (!player.current) {
      url.current = await fetchUrl();
      const sound = new Audio(url.current);
      sound.onplay = () => setPlaying(true);
      sound.onpause = () => setPlaying(false);
      sound.onended = () => setPlaying(false);
      player.current = sound;
    }
    await player.current.play();
  });

  return (
    <span className="mt-1 block">
      <button type="button" data-media={id} disabled={busy} onClick={audio ? listen : open} className="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-semibold text-brand-ink hover:bg-slate-50 disabled:opacity-50">
        {audio ? (playing ? <Pause size={13} /> : <Play size={13} />) : <Paperclip size={13} />}
        {busy ? 'Abriendo...' : audio ? (playing ? 'Pausar el audio' : 'Escuchar el audio') : media.image ? 'Ver la foto' : media.name ?? 'Abrir el archivo'}
      </button>
      {failed && <span className="mt-1 block text-xs text-rose-700">Este archivo ya no está disponible.</span>}
    </span>
  );
}
