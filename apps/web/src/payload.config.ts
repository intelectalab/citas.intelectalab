import path from 'path';
import { fileURLToPath } from 'url';
import sharp from 'sharp';
import { buildConfig } from 'payload';
import { postgresAdapter } from '@payloadcms/db-postgres';
import { lexicalEditor } from '@payloadcms/richtext-lexical';
import { seoPlugin } from '@payloadcms/plugin-seo';
import { es } from '@payloadcms/translations/languages/es';
import { Users } from './cms/collections/Users';
import { Media } from './cms/collections/Media';
import { RubrosLanding } from './cms/collections/RubrosLanding';
import { Posts } from './cms/collections/Posts';
import { BlogCategories } from './cms/collections/BlogCategories';
import { LandingHome } from './cms/globals/LandingHome';
import { SearchSettings } from './cms/globals/SearchSettings';
import { seedOnInit } from './cms/seed';
import { migrations } from './migrations';

const dirname = path.dirname(fileURLToPath(import.meta.url));

export default buildConfig({
  secret: process.env.PAYLOAD_SECRET || 'solo-para-desarrollo-cambiar-en-servidor',
  serverURL: process.env.NEXT_PUBLIC_SITE_URL || '',
  routes: { admin: '/cms', api: '/cms-api', graphQL: '/cms-api/graphql', graphQLPlayground: '/cms-api/graphql-playground' },
  graphQL: { disable: true },
  telemetry: false,
  i18n: { supportedLanguages: { es }, fallbackLanguage: 'es' },
  admin: {
    user: Users.slug,
    importMap: { baseDir: dirname },
    meta: { titleSuffix: ' · Contenidos del sitio' },
    dateFormat: 'dd/MM/yyyy HH:mm',
    components: {
      beforeLogin: ['/cms/components/EnterFromConsole'],
      logout: { Button: '/cms/components/LogoutButton' },
      graphics: { Logo: '/cms/components/Logo', Icon: '/cms/components/Icon' },
    },
  },
  collections: [Posts, BlogCategories, RubrosLanding, Media, Users],
  globals: [LandingHome, SearchSettings],
  editor: lexicalEditor(),
  db: postgresAdapter({
    pool: { connectionString: process.env.CMS_DATABASE_URL || '' },
    prodMigrations: migrations,
    push: false,
  }),
  sharp,
  upload: { limits: { fileSize: 5_000_000 } },
  plugins: [
    seoPlugin({
      collections: [Posts.slug, RubrosLanding.slug],
      globals: [LandingHome.slug],
      uploadsCollection: Media.slug,
      tabbedUI: true,
      generateTitle: ({ doc }) => String((doc as { title?: string; h1?: string })?.title ?? (doc as { h1?: string })?.h1 ?? ''),
      generateDescription: ({ doc }) => String((doc as { excerpt?: string; sub?: string; description?: string })?.excerpt ?? (doc as { sub?: string })?.sub ?? (doc as { description?: string })?.description ?? ''),
      generateURL: ({ doc, collectionSlug }) => {
        const base = (process.env.NEXT_PUBLIC_SITE_URL || '').replace(/\/$/, '');
        const item = doc as { slug?: string; rubro?: string };
        if (collectionSlug === Posts.slug) return `${base}/blog/${item.slug ?? ''}`;
        if (collectionSlug === RubrosLanding.slug) return `${base}/rubros/${item.rubro ?? ''}`;
        return `${base}/`;
      },
    }),
  ],
  onInit: seedOnInit,
  typescript: { outputFile: path.resolve(dirname, 'cms/payload-types.ts') },
});
