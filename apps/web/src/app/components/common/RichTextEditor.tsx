'use client';

import { useEffect, useImperativeHandle, useRef, useState, type Ref } from 'react';
import { EditorContent, useEditor, useEditorState } from '@tiptap/react';
import StarterKit from '@tiptap/starter-kit';
import Image from '@tiptap/extension-image';
import { Bold, ImagePlus, Italic, Link2, List, ListOrdered, Loader2, RemoveFormatting, Trash2, Underline, Unlink, Upload } from 'lucide-react';
import { BLOG_IMAGE, toHtml } from '@/lib/richText';

export interface RichTextHandle {
  insert: (text: string) => void;
  focus: () => void;
}

interface RichTextEditorProps {
  id?: string;
  value: string;
  onChange: (html: string) => void;
  onFocus?: () => void;
  disabled?: boolean;
  minHeight?: number;
  linkVariables?: { token: string; label: string }[];
  sitePaths?: boolean;
  onImageUpload?: (file: File) => Promise<string>;
  ref?: Ref<RichTextHandle>;
}

const TOKEN = /^\[[^\]\s]+\]$/;

const SITE_PATH = /^\/(?!\/)\S*$/;

const normalizeUrl = (raw: string, sitePaths = false) => {
  const url = raw.trim();
  if (!url || TOKEN.test(url) || /^(https?:\/\/|mailto:)/i.test(url) || (sitePaths && SITE_PATH.test(url))) return url;
  if (/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(url)) return `mailto:${url}`;
  return `https://${url}`;
};

function ToolButton({ active = false, disabled, label, onClick, children }: { active?: boolean; disabled?: boolean; label: string; onClick: () => void; children: React.ReactNode }) {
  return (
    <button
      type="button"
      title={label}
      aria-label={label}
      aria-pressed={active}
      disabled={disabled}
      onMouseDown={(e) => e.preventDefault()}
      onClick={onClick}
      className={`h-8 min-w-8 px-1.5 flex items-center justify-center rounded-md text-sm transition-colors disabled:opacity-40 ${active ? 'bg-brand text-white' : 'text-slate-600 hover:bg-slate-100'}`}
    >
      {children}
    </button>
  );
}

export default function RichTextEditor({ id, value, onChange, onFocus, disabled = false, minHeight = 200, linkVariables = [], sitePaths = false, onImageUpload, ref }: RichTextEditorProps) {
  const emitted = useRef<string | null>(null);
  const imageInput = useRef<HTMLInputElement>(null);
  const [imaging, setImaging] = useState(false);
  const [imageAlt, setImageAlt] = useState('');
  const [imageUrl, setImageUrl] = useState('');
  const [imageBusy, setImageBusy] = useState(false);
  const [imageError, setImageError] = useState('');
  const [linking, setLinking] = useState(false);
  const [url, setUrl] = useState('');

  const editor = useEditor({
    immediatelyRender: false,
    editable: !disabled,
    extensions: [
      StarterKit.configure({
        heading: { levels: [2, 3] },
        blockquote: false,
        code: false,
        codeBlock: false,
        horizontalRule: false,
        strike: false,
        link: {
          openOnClick: false,
          autolink: true,
          defaultProtocol: 'https',
          HTMLAttributes: { rel: 'noopener', target: null },
          isAllowedUri: (uri, ctx) => TOKEN.test(uri) || (sitePaths && SITE_PATH.test(uri)) || ctx.defaultValidate(uri),
        },
      }),
      ...(onImageUpload ? [Image.configure({ inline: false, allowBase64: false })] : []),
    ],
    content: toHtml(value),
    editorProps: { attributes: { class: 'rich-text focus:outline-none', ...(id ? { id } : {}), 'aria-multiline': 'true', role: 'textbox' } },
    onUpdate: ({ editor: current }) => {
      const html = current.isEmpty ? '' : current.getHTML();
      emitted.current = html;
      onChange(html);
    },
    onFocus: () => onFocus?.(),
    onSelectionUpdate: ({ editor: current }) => {
      if (!onImageUpload || !current.isActive('image')) return;
      const attrs = current.getAttributes('image');
      setImaging(true);
      setImageError('');
      setImageAlt(String(attrs.alt ?? ''));
      setImageUrl(BLOG_IMAGE.test(String(attrs.src ?? '')) ? '' : String(attrs.src ?? ''));
    },
  });

  useEffect(() => {
    if (!editor || value === emitted.current) return;
    emitted.current = value;
    editor.commands.setContent(toHtml(value), { emitUpdate: false });
  }, [editor, value]);

  useEffect(() => {
    editor?.setEditable(!disabled);
  }, [editor, disabled]);

  useImperativeHandle(ref, () => ({
    insert: (text: string) => { editor?.chain().focus().insertContent(text).run(); },
    focus: () => { editor?.commands.focus(); },
  }), [editor]);

  const state = useEditorState({
    editor,
    selector: ({ editor: current }) => ({
      bold: current?.isActive('bold') ?? false,
      italic: current?.isActive('italic') ?? false,
      underline: current?.isActive('underline') ?? false,
      title: current?.isActive('heading', { level: 2 }) ?? false,
      subtitle: current?.isActive('heading', { level: 3 }) ?? false,
      bullets: current?.isActive('bulletList') ?? false,
      numbers: current?.isActive('orderedList') ?? false,
      link: current?.isActive('link') ?? false,
      href: (current?.getAttributes('link').href as string | undefined) ?? '',
      image: current?.isActive('image') ?? false,
    }),
  });

  const imageSelected = Boolean(state?.image);



  const run = (fn: (chain: ReturnType<NonNullable<typeof editor>['chain']>) => ReturnType<NonNullable<typeof editor>['chain']>) => {
    if (editor) fn(editor.chain().focus()).run();
  };

  const openLink = () => {
    setUrl(state?.href ?? '');
    setLinking(true);
  };

  const applyLink = (target = url) => {
    const href = normalizeUrl(target, sitePaths);
    if (!editor) return;
    if (!href) {
      editor.chain().focus().extendMarkRange('link').unsetLink().run();
    } else if (editor.state.selection.empty && !state?.link) {
      editor.chain().focus().insertContent({ type: 'text', text: linkVariables.find((v) => v.token === href)?.label ?? (TOKEN.test(href) || SITE_PATH.test(href) ? 'Abrir enlace' : href), marks: [{ type: 'link', attrs: { href } }] }).run();
    } else {
      editor.chain().focus().extendMarkRange('link').setLink({ href }).run();
    }
    setLinking(false);
  };

  const putImage = (src: string) => {
    if (!editor) return;
    editor.chain().focus().setImage({ src, alt: imageAlt.trim() }).run();
    editor.commands.setTextSelection(editor.state.selection.to);
    setImaging(false);
    setImageAlt('');
    setImageUrl('');
  };

  const addImage = async (file: File | undefined) => {
    if (!file || !onImageUpload) return;
    try {
      setImageBusy(true);
      setImageError('');
      putImage(await onImageUpload(file));
    } catch (err) {
      const data = (err as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } }).response?.data;
      setImageError(data?.errors ? Object.values(data.errors)[0]?.[0] ?? '' : data?.message ?? 'No se pudo subir la imagen.');
    } finally {
      setImageBusy(false);
      if (imageInput.current) imageInput.current.value = '';
    }
  };

  const linkImage = () => {
    const url = imageUrl.trim();
    if (!/^https:\/\/[^\s"<>]+$/i.test(url)) {
      setImageError('Pega la dirección completa de la imagen, que empiece con https://');
      return;
    }
    setImageError('');
    putImage(url);
  };

  const saveAlt = () => {
    if (!editor) return;
    editor.chain().focus().updateAttributes('image', { alt: imageAlt.trim() }).run();
    editor.commands.setTextSelection(editor.state.selection.to);
    setImaging(false);
  };

  const removeImage = () => {
    editor?.chain().focus().deleteSelection().run();
    setImaging(false);
    setImageAlt('');
    setImageUrl('');
  };

  const closeImage = () => {
    setImaging(false);
    setImageError('');
  };

  const size = state?.title ? 'title' : state?.subtitle ? 'subtitle' : 'normal';
  const sizes: { key: string; label: string; apply: () => void }[] = [
    { key: 'normal', label: 'Normal', apply: () => run((c) => c.setParagraph()) },
    { key: 'subtitle', label: 'Subtítulo', apply: () => run((c) => c.setHeading({ level: 3 })) },
    { key: 'title', label: 'Título', apply: () => run((c) => c.setHeading({ level: 2 })) },
  ];

  return (
    <div className={`rounded-lg border border-slate-200 bg-white focus-within:ring-2 focus-within:ring-brand/20 focus-within:border-brand ${disabled ? 'opacity-70' : ''}`} data-rich-editor>
      <div className="flex flex-wrap items-center gap-0.5 px-1.5 py-1 border-b border-slate-100" role="toolbar" aria-label="Formato del texto">
        <div className="flex items-center rounded-md border border-slate-200 overflow-hidden mr-1" role="radiogroup" aria-label="Tamaño del texto">
          {sizes.map((s) => (
            <button key={s.key} type="button" role="radio" aria-checked={size === s.key} data-size={s.key} disabled={disabled} onMouseDown={(e) => e.preventDefault()} onClick={s.apply}
              className={`h-7 px-2 text-xs font-semibold transition-colors ${size === s.key ? 'bg-brand text-white' : 'text-slate-600 hover:bg-slate-100'}`}>
              {s.label}
            </button>
          ))}
        </div>
        <ToolButton label="Negrita" active={state?.bold} disabled={disabled} onClick={() => run((c) => c.toggleBold())}><Bold size={15} /></ToolButton>
        <ToolButton label="Cursiva" active={state?.italic} disabled={disabled} onClick={() => run((c) => c.toggleItalic())}><Italic size={15} /></ToolButton>
        <ToolButton label="Subrayado" active={state?.underline} disabled={disabled} onClick={() => run((c) => c.toggleUnderline())}><Underline size={15} /></ToolButton>
        <span className="w-px h-5 bg-slate-200 mx-1" />
        <ToolButton label="Lista con viñetas" active={state?.bullets} disabled={disabled} onClick={() => run((c) => c.toggleBulletList())}><List size={15} /></ToolButton>
        <ToolButton label="Lista numerada" active={state?.numbers} disabled={disabled} onClick={() => run((c) => c.toggleOrderedList())}><ListOrdered size={15} /></ToolButton>
        <span className="w-px h-5 bg-slate-200 mx-1" />
        <ToolButton label="Enlace" active={state?.link || linking} disabled={disabled} onClick={openLink}><Link2 size={15} /></ToolButton>
        {state?.link && <ToolButton label="Quitar enlace" disabled={disabled} onClick={() => run((c) => c.extendMarkRange('link').unsetLink())}><Unlink size={15} /></ToolButton>}
        {onImageUpload && <ToolButton label={imageSelected ? 'Cambiar imagen' : 'Imagen'} active={imaging || imageSelected} disabled={disabled} onClick={() => { if (imaging) { closeImage(); return; } setImaging(true); setImageError(''); if (!imageSelected) { setImageAlt(''); setImageUrl(''); } }}><ImagePlus size={15} /></ToolButton>}
        <ToolButton label="Quitar formato" disabled={disabled} onClick={() => run((c) => c.unsetAllMarks().clearNodes())}><RemoveFormatting size={15} /></ToolButton>
      </div>

      {linking && (
        <div className="px-3 py-2.5 border-b border-slate-100 bg-slate-50/70 space-y-2" data-link-panel>
          <div className="flex flex-wrap items-center gap-2">
            <input
              autoFocus
              aria-label="Dirección del enlace"
              placeholder="https://tuempresa.com/promocion"
              className="flex-1 min-w-48 text-sm border border-slate-200 rounded-lg px-3 py-1.5 focus:outline-none focus:border-brand bg-white"
              value={url}
              onChange={(e) => setUrl(e.target.value)}
              onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); applyLink(); } if (e.key === 'Escape') setLinking(false); }}
            />
            <button type="button" data-apply-link onClick={() => applyLink()} className="px-3 py-1.5 text-xs font-bold bg-brand text-white rounded-lg hover:bg-brand-hover">Aplicar</button>
            <button type="button" onClick={() => setLinking(false)} className="px-3 py-1.5 text-xs font-semibold text-slate-600 border border-slate-200 rounded-lg hover:bg-white">Cancelar</button>
          </div>
          {linkVariables.length > 0 && (
            <div className="flex flex-wrap items-center gap-1.5">
              <span className="text-xs text-slate-500">O que lleve a:</span>
              {linkVariables.map((v) => (
                <button key={v.token} type="button" data-link-variable={v.token} onClick={() => applyLink(v.token)}
                  className="px-2 py-0.5 text-xs font-semibold rounded-md border border-brand-soft bg-brand-soft/15 text-brand-ink hover:bg-brand-soft/30">
                  {v.label}
                </button>
              ))}
            </div>
          )}
          <p className="text-xs text-slate-500">Selecciona primero las palabras que quieres convertir en enlace, por ejemplo &quot;Reserva aquí&quot;.</p>
        </div>
      )}

      {imaging && onImageUpload && (
        <div className="px-3 py-2.5 border-b border-slate-100 bg-slate-50/70 space-y-2.5" data-image-panel data-image-mode={imageSelected ? 'edit' : 'new'}>
          <p className="text-xs font-bold text-slate-700">{imageSelected ? 'Cambiar la imagen elegida' : 'Poner una imagen donde está el cursor'}</p>
          <input
            autoFocus
            aria-label="Qué se ve en la imagen"
            placeholder="Qué se ve en la imagen, por ejemplo: sillón de la barbería recién renovado"
            maxLength={200}
            className="w-full text-sm border border-slate-200 rounded-lg px-3 py-1.5 focus:outline-none focus:border-brand bg-white"
            value={imageAlt}
            onChange={(e) => setImageAlt(e.target.value)}
            onKeyDown={(e) => { if (e.key === 'Escape') closeImage(); }}
          />
          <div className="flex flex-wrap items-center gap-2">
            <input ref={imageInput} type="file" accept="image/png,image/jpeg,image/webp" className="hidden" onChange={(e) => addImage(e.target.files?.[0])} />
            <button type="button" data-pick-image disabled={imageBusy} onClick={() => imageInput.current?.click()} className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-bold bg-brand text-white rounded-lg hover:bg-brand-hover disabled:opacity-60">
              {imageBusy ? <Loader2 size={13} className="animate-spin" /> : <Upload size={13} />} {imageSelected ? 'Subir otra imagen' : 'Subir imagen'}
            </button>
            <span className="text-xs text-slate-500">o</span>
            <input
              aria-label="Enlace de la imagen"
              placeholder="Pega el enlace de una imagen: https://..."
              className="flex-1 min-w-48 text-sm border border-slate-200 rounded-lg px-3 py-1.5 focus:outline-none focus:border-brand bg-white"
              value={imageUrl}
              onChange={(e) => setImageUrl(e.target.value)}
              onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); linkImage(); } if (e.key === 'Escape') closeImage(); }}
            />
            <button type="button" data-link-image onClick={linkImage} className="px-3 py-1.5 text-xs font-bold text-brand-ink border border-slate-200 bg-white rounded-lg hover:border-brand">Usar enlace</button>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            {imageSelected && <button type="button" data-save-alt onClick={saveAlt} className="px-3 py-1.5 text-xs font-bold text-brand-ink border border-slate-200 bg-white rounded-lg hover:border-brand">Guardar solo la descripción</button>}
            {imageSelected && <button type="button" data-remove-image onClick={removeImage} className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-rose-700 rounded-lg hover:bg-rose-50"><Trash2 size={13} /> Quitar imagen</button>}
            <button type="button" onClick={closeImage} className="px-3 py-1.5 text-xs font-semibold text-slate-600 border border-slate-200 rounded-lg hover:bg-white">Cerrar</button>
          </div>
          {imageError && <p className="text-xs text-rose-700" role="alert">{imageError}</p>}
          <p className="text-xs text-slate-500">{imageSelected ? 'La nueva imagen reemplaza a la elegida.' : 'Para cambiar una imagen después, haz clic sobre ella.'} Subida: PNG, JPG o WEBP de hasta 3 MB. Por enlace: una dirección que empiece con https://. La descripción ayuda a Google y a quien usa lector de pantalla.</p>
        </div>
      )}

      <EditorContent editor={editor} className="px-3.5 py-2.5 text-sm text-slate-800 cursor-text" style={{ minHeight }} onClick={() => editor?.commands.focus()} />
    </div>
  );
}
