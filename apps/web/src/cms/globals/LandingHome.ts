import type { Field, GlobalConfig } from 'payload';
import { anyone, refreshGlobal, signedIn } from '../access';

const ICONS: [string, string][] = [
  ['calendar', 'Agenda'], ['users', 'Personas'], ['wallet', 'Cobros'], ['chart', 'Reportes'], ['shield', 'Seguridad'], ['sparkles', 'Novedad'],
  ['clock', 'Tiempo'], ['boxes', 'Inventario'], ['heart', 'Cuidado'], ['star', 'Calidad'], ['message', 'Mensajes'], ['check', 'Listo'],
  ['building', 'Empresa'], ['layers', 'Módulos'], ['file', 'Documentos'], ['award', 'Logros'],
];

const half = (field: Field): Field => ({ ...field, admin: { ...(field.admin ?? {}), width: '50%' } } as Field);

export const LandingHome: GlobalConfig = {
  slug: 'landing-home',
  label: 'Portada del sitio',
  admin: { group: 'Sitio', description: 'Los textos de la página principal. El logo, los colores y el nombre del producto siguen en Personalización → Marca; los planes y precios, en Planes SaaS.' },
  access: { read: anyone, update: signedIn },
  hooks: { afterChange: [refreshGlobal] },
  fields: [
    {
      type: 'tabs',
      tabs: [
        {
          label: 'Encabezado',
          fields: [
            { name: 'tag', label: 'Etiqueta sobre el título', type: 'text' },
            { type: 'row', fields: [
              half({ name: 'title', label: 'Título', type: 'text', required: true }),
              half({ name: 'highlight', label: 'Palabra resaltada', type: 'text', admin: { description: 'Va al final del título, con otro color.' } }),
            ] },
            { name: 'description', label: 'Descripción', type: 'textarea', admin: { description: 'También sale en el pie del sitio.' } },
            { type: 'row', fields: [
              half({ name: 'primaryButton', label: 'Botón principal', type: 'text' }),
              half({ name: 'secondaryButton', label: 'Botón secundario', type: 'text' }),
            ] },
            { name: 'image', label: 'Imagen', type: 'upload', relationTo: 'media' },
            { name: 'heroVideo', label: 'Video del botón «Ver cómo funciona»', type: 'text', admin: { description: 'Enlace de YouTube o Vimeo.' } },
            {
              name: 'cards',
              label: 'Tarjetas junto a la agenda',
              labels: { singular: 'Tarjeta', plural: 'Tarjetas' },
              type: 'array',
              maxRows: 3,
              fields: [
                { type: 'row', fields: [
                  { name: 'icon', label: 'Ícono', type: 'select', required: true, defaultValue: 'calendar', options: ICONS.map(([value, label]) => ({ value, label })), admin: { width: '30%' } },
                  { name: 'title', label: 'Título', type: 'text', required: true, admin: { width: '70%' } },
                ] },
                { name: 'text', label: 'Texto', type: 'text' },
              ],
            },
          ],
        },
        {
          label: 'Secciones',
          fields: [
            { type: 'row', fields: [
              half({ name: 'rubrosTitle', label: 'Título de «rubros»', type: 'text' }),
              half({ name: 'rubrosText', label: 'Texto de «rubros»', type: 'textarea' }),
            ] },
            { type: 'row', fields: [
              half({ name: 'plansTitle', label: 'Título de los planes en la portada', type: 'text' }),
              half({ name: 'plansText', label: 'Texto de los planes en la portada', type: 'textarea' }),
            ] },
            { type: 'row', fields: [
              half({ name: 'pricingTitle', label: 'Título de la página de precios', type: 'text' }),
              half({ name: 'pricingText', label: 'Texto de la página de precios', type: 'textarea' }),
            ] },
            { type: 'row', fields: [
              half({ name: 'ctaTitle', label: 'Título de la invitación final', type: 'text' }),
              half({ name: 'ctaText', label: 'Texto de la invitación final', type: 'textarea' }),
            ] },
            {
              name: 'video',
              label: 'Video con capítulos',
              type: 'group',
              fields: [
                { type: 'row', fields: [
                  half({ name: 'url', label: 'Enlace (YouTube o Vimeo)', type: 'text' }),
                  half({ name: 'title', label: 'Título', type: 'text' }),
                ] },
                {
                  name: 'chapters',
                  label: 'Capítulos',
                  labels: { singular: 'Capítulo', plural: 'Capítulos' },
                  type: 'array',
                  maxRows: 12,
                  fields: [{ type: 'row', fields: [
                    { name: 'time', label: 'Minuto (m:ss)', type: 'text', required: true, admin: { width: '30%' }, validate: (value: unknown) => (typeof value === 'string' && /^\d{1,2}:\d{2}$/.test(value) ? true : 'Escríbelo como 1:30.') },
                    { name: 'label', label: 'Qué se ve', type: 'text', required: true, admin: { width: '70%' } },
                  ] }],
                },
              ],
            },
          ],
        },
        {
          label: 'Confianza',
          fields: [
            {
              name: 'trustBadges',
              label: 'Sellos de confianza',
              labels: { singular: 'Sello', plural: 'Sellos' },
              type: 'array',
              maxRows: 8,
              fields: [{ type: 'row', fields: [half({ name: 'label', label: 'Sello', type: 'text', required: true }), half({ name: 'detail', label: 'Detalle', type: 'text' })] }],
            },
            {
              name: 'results',
              label: 'Resultados en números',
              labels: { singular: 'Resultado', plural: 'Resultados' },
              type: 'array',
              maxRows: 6,
              fields: [{ type: 'row', fields: [half({ name: 'value', label: 'Número', type: 'text', required: true, admin: { description: 'Por ejemplo «-40 %».' } }), half({ name: 'label', label: 'Qué mide', type: 'text', required: true })] }],
            },
            {
              name: 'testimonials',
              label: 'Testimonios',
              labels: { singular: 'Testimonio', plural: 'Testimonios' },
              type: 'array',
              maxRows: 12,
              admin: { description: 'Solo testimonios reales. Si eliges un rubro, también sale en la página de ese rubro.' },
              fields: [
                { name: 'text', label: 'Lo que dijo', type: 'textarea', required: true },
                { type: 'row', fields: [half({ name: 'name', label: 'Nombre', type: 'text', required: true }), half({ name: 'business', label: 'Negocio', type: 'text' })] },
                { type: 'row', fields: [
                  half({ name: 'rubro', label: 'Rubro', type: 'relationship', relationTo: 'rubros-landing' }),
                  half({ name: 'result', label: 'Resultado', type: 'text', admin: { description: 'Por ejemplo «30 % menos inasistencias».' } }),
                ] },
              ],
            },
            {
              name: 'partners',
              label: 'Programa de partners',
              type: 'group',
              fields: [
                { name: 'enabled', label: 'Mostrar en la portada', type: 'checkbox', defaultValue: false },
                { name: 'title', label: 'Título', type: 'text' },
                { name: 'text', label: 'Texto', type: 'textarea' },
                { name: 'conditions', label: 'Condiciones', type: 'textarea' },
              ],
            },
          ],
        },
        {
          label: 'Preguntas frecuentes',
          fields: [
            {
              name: 'faq',
              label: 'Preguntas frecuentes',
              labels: { singular: 'Pregunta', plural: 'Preguntas' },
              type: 'array',
              maxRows: 20,
              admin: { description: 'Salen en la portada y en Google como preguntas frecuentes.' },
              fields: [
                { name: 'q', label: 'Pregunta', type: 'text', required: true },
                { name: 'a', label: 'Respuesta', type: 'textarea', required: true },
              ],
            },
          ],
        },
      ],
    },
    { name: 'seededAt', type: 'date', admin: { hidden: true } },
  ],
};
