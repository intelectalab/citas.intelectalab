'use client';

import { useEffect, useMemo, useRef, useState } from 'react';
import { Minus, Plus } from 'lucide-react';

export type MapPoint = { latitude: number; longitude: number; label?: string; id?: string };

const TILE = 256;
const TILES = process.env.NEXT_PUBLIC_MAP_TILES || 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
export const LIMA_CENTER: MapPoint = { latitude: -12.1211, longitude: -77.0297 };

export const DISTRICT_CENTERS: Record<string, MapPoint> = {
  miraflores: { latitude: -12.1211, longitude: -77.0297 },
  'san-isidro': { latitude: -12.0977, longitude: -77.0365 },
  barranco: { latitude: -12.1449, longitude: -77.0206 },
  surquillo: { latitude: -12.1136, longitude: -77.0151 },
  'santiago-de-surco': { latitude: -12.1460, longitude: -76.9930 },
  'san-borja': { latitude: -12.1003, longitude: -76.9990 },
  lince: { latitude: -12.0828, longitude: -77.0359 },
  'jesus-maria': { latitude: -12.0760, longitude: -77.0480 },
  'magdalena-del-mar': { latitude: -12.0910, longitude: -77.0700 },
  'san-miguel': { latitude: -12.0770, longitude: -77.0910 },
  'la-molina': { latitude: -12.0860, longitude: -76.9360 },
  'pueblo-libre': { latitude: -12.0740, longitude: -77.0630 },
  'cercado-de-lima': { latitude: -12.0464, longitude: -77.0428 },
  lima: { latitude: -12.0464, longitude: -77.0428 },
  'los-olivos': { latitude: -11.9910, longitude: -77.0700 },
  'san-juan-de-lurigancho': { latitude: -12.0000, longitude: -77.0000 },
  chorrillos: { latitude: -12.1700, longitude: -77.0200 },
  'san-martin-de-porres': { latitude: -12.0200, longitude: -77.0800 },
  ate: { latitude: -12.0260, longitude: -76.9180 },
  callao: { latitude: -12.0560, longitude: -77.1180 },
};

export const districtSlug = (name?: string | null) =>
  (name ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');

const project = (lat: number, lng: number, zoom: number) => {
  const scale = TILE * 2 ** zoom;
  const sin = Math.sin((lat * Math.PI) / 180);
  return { x: ((lng + 180) / 360) * scale, y: (0.5 - Math.log((1 + sin) / (1 - sin)) / (4 * Math.PI)) * scale };
};

const unproject = (x: number, y: number, zoom: number) => {
  const scale = TILE * 2 ** zoom;
  const lng = (x / scale) * 360 - 180;
  const n = Math.PI - (2 * Math.PI * y) / scale;
  return { latitude: (180 / Math.PI) * Math.atan(0.5 * (Math.exp(n) - Math.exp(-n))), longitude: lng };
};

export default function TileMap({
  points,
  center,
  zoom: initialZoom = 15,
  height = 260,
  onPick,
  selected,
  onSelect,
  label = 'Mapa',
}: {
  points: MapPoint[];
  center?: MapPoint | null;
  zoom?: number;
  height?: number;
  onPick?: (point: MapPoint) => void;
  selected?: string | null;
  onSelect?: (id: string) => void;
  label?: string;
}) {
  const box = useRef<HTMLDivElement>(null);
  const [width, setWidth] = useState(600);
  const [zoom, setZoom] = useState(initialZoom);
  const [offset, setOffset] = useState({ x: 0, y: 0 });
  const drag = useRef<{ x: number; y: number; ox: number; oy: number; moved: boolean } | null>(null);

  useEffect(() => {
    if (!box.current) return;
    const el = box.current;
    const update = () => setWidth(el.clientWidth || 600);
    update();
    const observer = new ResizeObserver(update);
    observer.observe(el);
    return () => observer.disconnect();
  }, []);

  const focus = center ?? points[0] ?? LIMA_CENTER;
  const focusKey = `${focus.latitude.toFixed(5)},${focus.longitude.toFixed(5)}`;
  const viewKey = `${focusKey}@${zoom}`;
  const [shownKey, setShownKey] = useState(viewKey);
  if (shownKey !== viewKey) {
    setShownKey(viewKey);
    setOffset({ x: 0, y: 0 });
  }

  const origin = useMemo(() => {
    const c = project(focus.latitude, focus.longitude, zoom);
    return { x: c.x - width / 2 - offset.x, y: c.y - height / 2 - offset.y };
  }, [focus.latitude, focus.longitude, zoom, width, height, offset]);

  const tiles = useMemo(() => {
    const list: { key: string; src: string; left: number; top: number }[] = [];
    const max = 2 ** zoom;
    const x0 = Math.floor(origin.x / TILE);
    const y0 = Math.floor(origin.y / TILE);
    const x1 = Math.floor((origin.x + width) / TILE);
    const y1 = Math.floor((origin.y + height) / TILE);
    for (let x = x0; x <= x1; x++) {
      for (let y = y0; y <= y1; y++) {
        if (y < 0 || y >= max) continue;
        const wx = ((x % max) + max) % max;
        list.push({ key: `${zoom}-${x}-${y}`, src: TILES.replace('{z}', String(zoom)).replace('{x}', String(wx)).replace('{y}', String(y)), left: x * TILE - origin.x, top: y * TILE - origin.y });
      }
    }
    return list;
  }, [origin, zoom, width, height]);

  const pointer = (e: React.PointerEvent<HTMLDivElement>) => {
    const rect = e.currentTarget.getBoundingClientRect();
    return { x: e.clientX - rect.left, y: e.clientY - rect.top };
  };

  return (
    <div
      ref={box}
      role="application"
      aria-label={label}
      className="relative w-full overflow-hidden rounded-xl border border-slate-200 bg-slate-100 select-none touch-none"
      style={{ height, cursor: onPick ? 'crosshair' : 'grab' }}
      onPointerDown={(e) => {
        if ((e.target as HTMLElement).closest('button')) return;
        drag.current = { x: e.clientX, y: e.clientY, ox: offset.x, oy: offset.y, moved: false };
        e.currentTarget.setPointerCapture(e.pointerId);
      }}
      onPointerMove={(e) => {
        const d = drag.current;
        if (!d) return;
        const dx = e.clientX - d.x;
        const dy = e.clientY - d.y;
        if (Math.abs(dx) + Math.abs(dy) > 4) d.moved = true;
        if (d.moved) setOffset({ x: d.ox + dx, y: d.oy + dy });
      }}
      onPointerUp={(e) => {
        const d = drag.current;
        drag.current = null;
        if (!d || d.moved || !onPick) return;
        const p = pointer(e);
        const at = unproject(origin.x + p.x, origin.y + p.y, zoom);
        onPick({ latitude: Number(at.latitude.toFixed(6)), longitude: Number(at.longitude.toFixed(6)) });
      }}
    >
      {tiles.map((t) => (
        <img key={t.key} src={t.src} alt="" draggable={false} className="absolute max-w-none pointer-events-none" style={{ left: t.left, top: t.top, width: TILE, height: TILE }} />
      ))}
      {points.map((p, i) => {
        const at = project(p.latitude, p.longitude, zoom);
        const left = at.x - origin.x;
        const top = at.y - origin.y;
        const active = selected != null && p.id === selected;
        return (
          <button
            key={p.id ?? i}
            type="button"
            title={p.label}
            aria-label={p.label ?? 'Ubicación'}
            data-map-point={p.id ?? i}
            onClick={() => p.id && onSelect?.(p.id)}
            className="absolute -translate-x-1/2 -translate-y-full"
            style={{ left, top, zIndex: active ? 3 : 2 }}
          >
            <svg width={active ? 34 : 28} height={active ? 44 : 36} viewBox="0 0 28 36" aria-hidden="true">
              <path d="M14 0C6.3 0 0 6.1 0 13.7 0 24 14 36 14 36s14-12 14-22.3C28 6.1 21.7 0 14 0z" fill={active ? 'var(--brand-solid)' : 'var(--brand-link)'} stroke="var(--color-pure)" strokeWidth="2" />
              <circle cx="14" cy="13.5" r="5" fill="var(--color-pure)" />
            </svg>
          </button>
        );
      })}
      <div className="absolute right-2 top-2 z-10 flex flex-col overflow-hidden rounded-lg border border-slate-200 bg-white shadow-sm">
        <button type="button" aria-label="Acercar" className="p-1.5 text-slate-700 hover:bg-slate-50" onClick={() => setZoom((z) => Math.min(18, z + 1))}><Plus size={16} /></button>
        <button type="button" aria-label="Alejar" className="border-t border-slate-200 p-1.5 text-slate-700 hover:bg-slate-50" onClick={() => setZoom((z) => Math.max(10, z - 1))}><Minus size={16} /></button>
      </div>
      <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noreferrer" className="absolute bottom-0 right-0 z-10 bg-white/85 px-1.5 py-0.5 text-[10px] text-slate-600">© OpenStreetMap</a>
    </div>
  );
}
