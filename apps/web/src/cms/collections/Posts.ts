import type { CollectionConfig } from 'payload';
import { lexicalEditor } from '@payloadcms/richtext-lexical';
import { publishedOrSignedIn, refreshAfterChange, refreshAfterDelete, signedIn } from '../access';
import { slugField } from '../slug';

const HIDDEN = ['upload', 'relationship', 'blockquote', 'horizontalRule', 'checklist', 'inlineCode', 'subscript', 'superscript', 'strikethrough', 'indent', 'align'];

const postPaths = (doc: Record<string, unknown>) => (doc.slug ? [`/blog/${String(doc.slug)}`] : []);

export const Posts: CollectionConfig = {
  slug: 'posts',
  labels: { singular: 'Artículo', plural: 'Artículos' },
  admin: {
    useAsTitle: 'title',
    defaultColumns: ['title', 'rubro', '_status', 'publishedAt', 'views'],
    group: 'Blog',
    description: 'Los artículos del blog del sitio. Guarda como borrador mientras escribes y usa «Publicar» cuando esté listo.',
    listSearchableFields: ['title', 'excerpt', 'slug'],
  },
  versions: { drafts: true, maxPerDoc: 30 },
  access: { read: publishedOrSignedIn, create: signedIn, update: signedIn, delete: signedIn },
  hooks: {
    beforeChange: [
      ({ data }) => {
        if (data?._status === 'published' && !data.publishedAt) data.publishedAt = new Date().toISOString();
        return data;
      },
    ],
    afterChange: [refreshAfterChange(postPaths)],
    afterDelete: [refreshAfterDelete(postPaths)],
  },
  fields: [
    { name: 'title', label: 'Título', type: 'text', required: true },
    { name: 'excerpt', label: 'Resumen', type: 'textarea', maxLength: 300, admin: { description: 'Dos o tres líneas. Se muestra en la lista del blog y debajo del título.' } },
    { name: 'cover', label: 'Portada', type: 'upload', relationTo: 'media', admin: { description: 'Ideal 1200 × 630 px.' } },
    { name: 'content', label: 'Contenido', type: 'richText', editor: lexicalEditor({ features: ({ defaultFeatures }) => defaultFeatures.filter((feature) => !HIDDEN.includes(feature.key)) }) },
    slugField('title'),
    { name: 'rubro', label: 'Rubro', type: 'relationship', relationTo: 'rubros-landing', admin: { position: 'sidebar', description: 'Vacío: sirve para todos los rubros.' } },
    { name: 'category', label: 'Categoría', type: 'relationship', relationTo: 'blog-categories', admin: { position: 'sidebar' } },
    { name: 'author', label: 'Autor', type: 'text', admin: { position: 'sidebar', description: 'Vacío: sale el nombre del producto.' } },
    { name: 'publishedAt', label: 'Fecha de publicación', type: 'date', admin: { position: 'sidebar', date: { pickerAppearance: 'dayAndTime' }, description: 'Se pone sola al publicar.' } },
    { name: 'keyword', label: 'Palabra clave', type: 'text', admin: { position: 'sidebar', description: 'La búsqueda principal en Google para la que escribes este artículo.' } },
    { name: 'views', label: 'Lecturas', type: 'number', defaultValue: 0, admin: { position: 'sidebar', readOnly: true } },
  ],
};
