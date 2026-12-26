'use client';

import { useRef, useState } from 'react';
import Floating from '@/app/components/common/Floating';
import { fromHsv, toHsv, type Hsv } from '@/lib/brand';

interface ColorPickerProps {
  id: string;
  label: string;
  value: string;
  disabled?: boolean;
  onChange: (value: string) => void;
}

const HUES = 'linear-gradient(to right, #F00, #FF0, #0F0, #0FF, #00F, #F0F, #F00)';
const limit = (value: number, max = 1) => Math.min(max, Math.max(0, value));

export default function ColorPicker({ id, label, value, disabled, onChange }: ColorPickerProps) {
  const anchor = useRef<HTMLButtonElement>(null);
  const [open, setOpen] = useState(false);
  const [held, setHeld] = useState<Hsv | null>(null);
  const hsv = held && fromHsv(held) === value.toUpperCase() ? held : toHsv(value);

  const choose = (next: Hsv) => {
    setHeld(next);
    onChange(fromHsv(next));
  };

  const drag = (apply: (x: number, y: number) => void) => ({
    onPointerDown: (e: React.PointerEvent<HTMLDivElement>) => {
      e.currentTarget.setPointerCapture(e.pointerId);
      const box = e.currentTarget.getBoundingClientRect();
      apply(limit((e.clientX - box.left) / box.width), limit((e.clientY - box.top) / box.height));
    },
    onPointerMove: (e: React.PointerEvent<HTMLDivElement>) => {
      if (!e.currentTarget.hasPointerCapture(e.pointerId)) return;
      const box = e.currentTarget.getBoundingClientRect();
      apply(limit((e.clientX - box.left) / box.width), limit((e.clientY - box.top) / box.height));
    },
  });

  const keys = (move: (x: number, y: number) => void) => (e: React.KeyboardEvent) => {
    const step = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[e.key];
    if (!step) return;
    e.preventDefault();
    move(step[0], step[1]);
  };

  return (
    <>
      <button ref={anchor} type="button" disabled={disabled} aria-label={`${label}: elegir en la paleta`} aria-expanded={open} data-color-open={id} onClick={() => setOpen((v) => !v)} className="w-11 h-11 rounded-lg border border-slate-300 shrink-0 cursor-pointer disabled:cursor-default" style={{ backgroundColor: value }} />
      <Floating anchorRef={anchor} open={open} onClose={() => setOpen(false)} role="dialog" ariaLabel={label} className="w-64 bg-white border border-slate-200 rounded-2xl shadow-xl p-3">
        <div className="space-y-3" data-color-picker={id}>
          <div
            role="slider"
            tabIndex={0}
            aria-label={`${label}: intensidad y brillo`}
            aria-valuenow={Math.round(hsv[1] * 100)}
            aria-valuetext={`Intensidad ${Math.round(hsv[1] * 100)} %, brillo ${Math.round(hsv[2] * 100)} %`}
            className="relative h-36 rounded-lg cursor-crosshair touch-none"
            style={{ backgroundColor: fromHsv([hsv[0], 1, 1]), backgroundImage: 'linear-gradient(to top, #000, transparent), linear-gradient(to right, #FFF, transparent)' }}
            onKeyDown={keys((x, y) => choose([hsv[0], limit(hsv[1] + x * 0.03), limit(hsv[2] - y * 0.03)]))}
            {...drag((x, y) => choose([hsv[0], x, 1 - y]))}
          >
            <span className="absolute w-4 h-4 -ml-2 -mt-2 rounded-full border-2 border-pure ring-1 ring-black/40 pointer-events-none" style={{ left: `${hsv[1] * 100}%`, top: `${(1 - hsv[2]) * 100}%`, backgroundColor: value }} />
          </div>
          <div
            role="slider"
            tabIndex={0}
            aria-label={`${label}: tono`}
            aria-valuemin={0}
            aria-valuemax={360}
            aria-valuenow={Math.round(hsv[0])}
            className="relative h-5 rounded-lg cursor-pointer touch-none"
            style={{ backgroundImage: HUES }}
            onKeyDown={keys((x, y) => choose([limit(hsv[0] + (x - y) * 4, 359), hsv[1], hsv[2]]))}
            {...drag((x) => choose([x * 359, hsv[1], hsv[2]]))}
          >
            <span className="absolute top-0 bottom-0 w-2 -ml-1 rounded-sm border-2 border-pure ring-1 ring-black/40 pointer-events-none" style={{ left: `${(hsv[0] / 359) * 100}%` }} />
          </div>
        </div>
      </Floating>
    </>
  );
}
