export interface FutureAppointment {
  id: string;
  code: string;
  starts_at: string;
  customer: string | null;
  service: string | null;
  branch: string | null;
}

export interface TransferPreview {
  to: { id: string; display_name: string };
  moved: FutureAppointment[];
  blocked: (FutureAppointment & { reason: string })[];
}

const shortDate = (local: string) => `${local.slice(0, 10).split('-').reverse().join('/')} ${local.slice(11, 16)}`;

export default function TransferPreviewNote({ preview }: { preview: TransferPreview }) {
  const moved = preview.moved.length;
  const blocked = preview.blocked.length;

  return (
    <div data-transfer-preview className="text-xs space-y-1.5">
      <p className={`font-semibold ${moved === 0 ? '' : 'text-emerald-700'}`} data-transfer-headline>
        {moved === 0
          ? `Ninguna cita se puede pasar a ${preview.to.display_name}.`
          : `Se ${moved === 1 ? 'pasa 1 cita' : `pasan ${moved} citas`} a ${preview.to.display_name}.`}
      </p>
      {blocked > 0 && (
        <>
          <p className="font-semibold">No se {blocked === 1 ? 'puede pasar 1 cita' : `pueden pasar ${blocked} citas`}; seguirán a su nombre:</p>
          <ul className="space-y-0.5" data-transfer-blocked>
            {preview.blocked.map((a) => (
              <li key={a.id}><span className="font-semibold">{a.code}</span> · {shortDate(a.starts_at)}{a.customer ? ` · ${a.customer}` : ''}: {a.reason}</li>
            ))}
          </ul>
        </>
      )}
      <p>{moved === 0 ? 'Al guardar, su registro se desactiva y sus citas siguen a su nombre.' : 'Al guardar, se pasan las citas y su registro se desactiva.'}</p>
    </div>
  );
}
