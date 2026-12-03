import { MigrateUpArgs, MigrateDownArgs, sql } from '@payloadcms/db-postgres'

export async function up({ db, payload, req }: MigrateUpArgs): Promise<void> {
  await db.execute(sql`
   CREATE TYPE "public"."enum_posts_status" AS ENUM('draft', 'published');
  CREATE TYPE "public"."enum__posts_v_version_status" AS ENUM('draft', 'published');
  CREATE TYPE "public"."enum_landing_home_cards_icon" AS ENUM('calendar', 'users', 'wallet', 'chart', 'shield', 'sparkles', 'clock', 'boxes', 'heart', 'star', 'message', 'check', 'building', 'layers', 'file', 'award');
  CREATE TABLE "posts" (
  	"id" serial PRIMARY KEY NOT NULL,
  	"title" varchar,
  	"excerpt" varchar,
  	"cover_id" integer,
  	"content" jsonb,
  	"slug" varchar,
  	"rubro_id" integer,
  	"category_id" integer,
  	"author" varchar,
  	"published_at" timestamp(3) with time zone,
  	"keyword" varchar,
  	"views" numeric DEFAULT 0,
  	"meta_title" varchar,
  	"meta_description" varchar,
  	"meta_image_id" integer,
  	"updated_at" timestamp(3) with time zone DEFAULT now() NOT NULL,
  	"created_at" timestamp(3) with time zone DEFAULT now() NOT NULL,
  	"_status" "enum_posts_status" DEFAULT 'draft'
  );
  
  CREATE TABLE "_posts_v" (
  	"id" serial PRIMARY KEY NOT NULL,
  	"parent_id" integer,
  	"version_title" varchar,
  	"version_excerpt" varchar,
  	"version_cover_id" integer,
  	"version_content" jsonb,
  	"version_slug" varchar,
  	"version_rubro_id" integer,
  	"version_category_id" integer,
  	"version_author" varchar,
  	"version_published_at" timestamp(3) with time zone,
  	"version_keyword" varchar,
  	"version_views" numeric DEFAULT 0,
  	"version_meta_title" varchar,
  	"version_meta_description" varchar,
  	"version_meta_image_id" integer,
  	"version_updated_at" timestamp(3) with time zone,
  	"version_created_at" timestamp(3) with time zone,
  	"version__status" "enum__posts_v_version_status" DEFAULT 'draft',
  	"created_at" timestamp(3) with time zone DEFAULT now() NOT NULL,
  	"updated_at" timestamp(3) with time zone DEFAULT now() NOT NULL,
  	"latest" boolean
  );
  
  CREATE TABLE "blog_categories" (
  	"id" serial PRIMARY KEY NOT NULL,
  	"name" varchar NOT NULL,
  	"slug" varchar,
  	"updated_at" timestamp(3) with time zone DEFAULT now() NOT NULL,
  	"created_at" timestamp(3) with time zone DEFAULT now() NOT NULL
  );
  
  CREATE TABLE "rubros_landing_pains" (
  	"_order" integer NOT NULL,
  	"_parent_id" integer NOT NULL,
  	"id" varchar PRIMARY KEY NOT NULL,
  	"before" varchar NOT NULL,
  	"after" varchar NOT NULL
  );
  
  CREATE TABLE "rubros_landing_feats" (
  	"_order" integer NOT NULL,
  	"_parent_id" integer NOT NULL,
  	"id" varchar PRIMARY KEY NOT NULL,
  	"title" varchar NOT NULL,
  	"text" varchar
  );
  
  CREATE TABLE "rubros_landing_faq" (
  	"_order" integer NOT NULL,
  	"_parent_id" integer NOT NULL,
  	"id" varchar PRIMARY KEY NOT NULL,
  	"q" varchar NOT NULL,
  	"a" varchar NOT NULL
  );
  
  CREATE TABLE "rubros_landing" (
  	"id" serial PRIMARY KEY NOT NULL,
  	"name" varchar NOT NULL,
  	"rubro" varchar NOT NULL,
  	"h1" varchar NOT NULL,
  	"sub" varchar,
  	"plan" varchar,
  	"meta_title" varchar,
  	"meta_description" varchar,
  	"meta_image_id" integer,
  	"updated_at" timestamp(3) with time zone DEFAULT now() NOT NULL,
  	"created_at" timestamp(3) with time zone DEFAULT now() NOT NULL
  );
  
  CREATE TABLE "media" (
  	"id" serial PRIMARY KEY NOT NULL,
  	"alt" varchar NOT NULL,
  	"updated_at" timestamp(3) with time zone DEFAULT now() NOT NULL,
  	"created_at" timestamp(3) with time zone DEFAULT now() NOT NULL,
  	"url" varchar,
  	"thumbnail_u_r_l" varchar,
  	"filename" varchar,
  	"mime_type" varchar,
  	"filesize" numeric,
  	"width" numeric,
  	"height" numeric,
  	"focal_x" numeric,
  	"focal_y" numeric,
  	"sizes_card_url" varchar,
  	"sizes_card_width" numeric,
  	"sizes_card_height" numeric,
  	"sizes_card_mime_type" varchar,
  	"sizes_card_filesize" numeric,
  	"sizes_card_filename" varchar,
  	"sizes_social_url" varchar,
  	"sizes_social_width" numeric,
  	"sizes_social_height" numeric,
  	"sizes_social_mime_type" varchar,
  	"sizes_social_filesize" numeric,
  	"sizes_social_filename" varchar
  );
  
  CREATE TABLE "users" (
  	"id" serial PRIMARY KEY NOT NULL,
  	"name" varchar,
  	"email" varchar NOT NULL,
  	"updated_at" timestamp(3) with time zone DEFAULT now() NOT NULL,
  	"created_at" timestamp(3) with time zone DEFAULT now() NOT NULL
  );
  
  CREATE TABLE "payload_kv" (
  	"id" serial PRIMARY KEY NOT NULL,
  	"key" varchar NOT NULL,
  	"data" jsonb NOT NULL
  );
  
  CREATE TABLE "payload_locked_documents" (
  	"id" serial PRIMARY KEY NOT NULL,
  	"global_slug" varchar,
  	"updated_at" timestamp(3) with time zone DEFAULT now() NOT NULL,
  	"created_at" timestamp(3) with time zone DEFAULT now() NOT NULL
  );
  
  CREATE TABLE "payload_locked_documents_rels" (
  	"id" serial PRIMARY KEY NOT NULL,
  	"order" integer,
  	"parent_id" integer NOT NULL,
  	"path" varchar NOT NULL,
  	"posts_id" integer,
  	"blog_categories_id" integer,
  	"rubros_landing_id" integer,
  	"media_id" integer,
  	"users_id" integer
  );
  
  CREATE TABLE "payload_preferences" (
  	"id" serial PRIMARY KEY NOT NULL,
  	"key" varchar,
  	"value" jsonb,
  	"updated_at" timestamp(3) with time zone DEFAULT now() NOT NULL,
  	"created_at" timestamp(3) with time zone DEFAULT now() NOT NULL
  );
  
  CREATE TABLE "payload_preferences_rels" (
  	"id" serial PRIMARY KEY NOT NULL,
  	"order" integer,
  	"parent_id" integer NOT NULL,
  	"path" varchar NOT NULL,
  	"users_id" integer
  );
  
  CREATE TABLE "payload_migrations" (
  	"id" serial PRIMARY KEY NOT NULL,
  	"name" varchar,
  	"batch" numeric,
  	"updated_at" timestamp(3) with time zone DEFAULT now() NOT NULL,
  	"created_at" timestamp(3) with time zone DEFAULT now() NOT NULL
  );
  
  CREATE TABLE "landing_home_cards" (
  	"_order" integer NOT NULL,
  	"_parent_id" integer NOT NULL,
  	"id" varchar PRIMARY KEY NOT NULL,
  	"icon" "enum_landing_home_cards_icon" DEFAULT 'calendar' NOT NULL,
  	"title" varchar NOT NULL,
  	"text" varchar
  );
  
  CREATE TABLE "landing_home_video_chapters" (
  	"_order" integer NOT NULL,
  	"_parent_id" integer NOT NULL,
  	"id" varchar PRIMARY KEY NOT NULL,
  	"time" varchar NOT NULL,
  	"label" varchar NOT NULL
  );
  
  CREATE TABLE "landing_home_trust_badges" (
  	"_order" integer NOT NULL,
  	"_parent_id" integer NOT NULL,
  	"id" varchar PRIMARY KEY NOT NULL,
  	"label" varchar NOT NULL,
  	"detail" varchar
  );
  
  CREATE TABLE "landing_home_results" (
  	"_order" integer NOT NULL,
  	"_parent_id" integer NOT NULL,
  	"id" varchar PRIMARY KEY NOT NULL,
  	"value" varchar NOT NULL,
  	"label" varchar NOT NULL
  );
  
  CREATE TABLE "landing_home_testimonials" (
  	"_order" integer NOT NULL,
  	"_parent_id" integer NOT NULL,
  	"id" varchar PRIMARY KEY NOT NULL,
  	"text" varchar NOT NULL,
  	"name" varchar NOT NULL,
  	"business" varchar,
  	"rubro_id" integer,
  	"result" varchar
  );
  
  CREATE TABLE "landing_home_faq" (
  	"_order" integer NOT NULL,
  	"_parent_id" integer NOT NULL,
  	"id" varchar PRIMARY KEY NOT NULL,
  	"q" varchar NOT NULL,
  	"a" varchar NOT NULL
  );
  
  CREATE TABLE "landing_home" (
  	"id" serial PRIMARY KEY NOT NULL,
  	"tag" varchar,
  	"title" varchar NOT NULL,
  	"highlight" varchar,
  	"description" varchar,
  	"primary_button" varchar,
  	"secondary_button" varchar,
  	"image_id" integer,
  	"hero_video" varchar,
  	"rubros_title" varchar,
  	"rubros_text" varchar,
  	"plans_title" varchar,
  	"plans_text" varchar,
  	"pricing_title" varchar,
  	"pricing_text" varchar,
  	"cta_title" varchar,
  	"cta_text" varchar,
  	"video_url" varchar,
  	"video_title" varchar,
  	"partners_enabled" boolean DEFAULT false,
  	"partners_title" varchar,
  	"partners_text" varchar,
  	"partners_conditions" varchar,
  	"meta_title" varchar,
  	"meta_description" varchar,
  	"meta_image_id" integer,
  	"seeded_at" timestamp(3) with time zone,
  	"updated_at" timestamp(3) with time zone,
  	"created_at" timestamp(3) with time zone
  );
  
  CREATE TABLE "search_settings_disallow" (
  	"_order" integer NOT NULL,
  	"_parent_id" integer NOT NULL,
  	"id" varchar PRIMARY KEY NOT NULL,
  	"path" varchar NOT NULL
  );
  
  CREATE TABLE "search_settings" (
  	"id" serial PRIMARY KEY NOT NULL,
  	"block_all" boolean DEFAULT false,
  	"updated_at" timestamp(3) with time zone,
  	"created_at" timestamp(3) with time zone
  );
  
  ALTER TABLE "posts" ADD CONSTRAINT "posts_cover_id_media_id_fk" FOREIGN KEY ("cover_id") REFERENCES "public"."media"("id") ON DELETE set null ON UPDATE no action;
  ALTER TABLE "posts" ADD CONSTRAINT "posts_rubro_id_rubros_landing_id_fk" FOREIGN KEY ("rubro_id") REFERENCES "public"."rubros_landing"("id") ON DELETE set null ON UPDATE no action;
  ALTER TABLE "posts" ADD CONSTRAINT "posts_category_id_blog_categories_id_fk" FOREIGN KEY ("category_id") REFERENCES "public"."blog_categories"("id") ON DELETE set null ON UPDATE no action;
  ALTER TABLE "posts" ADD CONSTRAINT "posts_meta_image_id_media_id_fk" FOREIGN KEY ("meta_image_id") REFERENCES "public"."media"("id") ON DELETE set null ON UPDATE no action;
  ALTER TABLE "_posts_v" ADD CONSTRAINT "_posts_v_parent_id_posts_id_fk" FOREIGN KEY ("parent_id") REFERENCES "public"."posts"("id") ON DELETE set null ON UPDATE no action;
  ALTER TABLE "_posts_v" ADD CONSTRAINT "_posts_v_version_cover_id_media_id_fk" FOREIGN KEY ("version_cover_id") REFERENCES "public"."media"("id") ON DELETE set null ON UPDATE no action;
  ALTER TABLE "_posts_v" ADD CONSTRAINT "_posts_v_version_rubro_id_rubros_landing_id_fk" FOREIGN KEY ("version_rubro_id") REFERENCES "public"."rubros_landing"("id") ON DELETE set null ON UPDATE no action;
  ALTER TABLE "_posts_v" ADD CONSTRAINT "_posts_v_version_category_id_blog_categories_id_fk" FOREIGN KEY ("version_category_id") REFERENCES "public"."blog_categories"("id") ON DELETE set null ON UPDATE no action;
  ALTER TABLE "_posts_v" ADD CONSTRAINT "_posts_v_version_meta_image_id_media_id_fk" FOREIGN KEY ("version_meta_image_id") REFERENCES "public"."media"("id") ON DELETE set null ON UPDATE no action;
  ALTER TABLE "rubros_landing_pains" ADD CONSTRAINT "rubros_landing_pains_parent_id_fk" FOREIGN KEY ("_parent_id") REFERENCES "public"."rubros_landing"("id") ON DELETE cascade ON UPDATE no action;
  ALTER TABLE "rubros_landing_feats" ADD CONSTRAINT "rubros_landing_feats_parent_id_fk" FOREIGN KEY ("_parent_id") REFERENCES "public"."rubros_landing"("id") ON DELETE cascade ON UPDATE no action;
  ALTER TABLE "rubros_landing_faq" ADD CONSTRAINT "rubros_landing_faq_parent_id_fk" FOREIGN KEY ("_parent_id") REFERENCES "public"."rubros_landing"("id") ON DELETE cascade ON UPDATE no action;
  ALTER TABLE "rubros_landing" ADD CONSTRAINT "rubros_landing_meta_image_id_media_id_fk" FOREIGN KEY ("meta_image_id") REFERENCES "public"."media"("id") ON DELETE set null ON UPDATE no action;
  ALTER TABLE "payload_locked_documents_rels" ADD CONSTRAINT "payload_locked_documents_rels_parent_fk" FOREIGN KEY ("parent_id") REFERENCES "public"."payload_locked_documents"("id") ON DELETE cascade ON UPDATE no action;
  ALTER TABLE "payload_locked_documents_rels" ADD CONSTRAINT "payload_locked_documents_rels_posts_fk" FOREIGN KEY ("posts_id") REFERENCES "public"."posts"("id") ON DELETE cascade ON UPDATE no action;
  ALTER TABLE "payload_locked_documents_rels" ADD CONSTRAINT "payload_locked_documents_rels_blog_categories_fk" FOREIGN KEY ("blog_categories_id") REFERENCES "public"."blog_categories"("id") ON DELETE cascade ON UPDATE no action;
  ALTER TABLE "payload_locked_documents_rels" ADD CONSTRAINT "payload_locked_documents_rels_rubros_landing_fk" FOREIGN KEY ("rubros_landing_id") REFERENCES "public"."rubros_landing"("id") ON DELETE cascade ON UPDATE no action;
  ALTER TABLE "payload_locked_documents_rels" ADD CONSTRAINT "payload_locked_documents_rels_media_fk" FOREIGN KEY ("media_id") REFERENCES "public"."media"("id") ON DELETE cascade ON UPDATE no action;
  ALTER TABLE "payload_locked_documents_rels" ADD CONSTRAINT "payload_locked_documents_rels_users_fk" FOREIGN KEY ("users_id") REFERENCES "public"."users"("id") ON DELETE cascade ON UPDATE no action;
  ALTER TABLE "payload_preferences_rels" ADD CONSTRAINT "payload_preferences_rels_parent_fk" FOREIGN KEY ("parent_id") REFERENCES "public"."payload_preferences"("id") ON DELETE cascade ON UPDATE no action;
  ALTER TABLE "payload_preferences_rels" ADD CONSTRAINT "payload_preferences_rels_users_fk" FOREIGN KEY ("users_id") REFERENCES "public"."users"("id") ON DELETE cascade ON UPDATE no action;
  ALTER TABLE "landing_home_cards" ADD CONSTRAINT "landing_home_cards_parent_id_fk" FOREIGN KEY ("_parent_id") REFERENCES "public"."landing_home"("id") ON DELETE cascade ON UPDATE no action;
  ALTER TABLE "landing_home_video_chapters" ADD CONSTRAINT "landing_home_video_chapters_parent_id_fk" FOREIGN KEY ("_parent_id") REFERENCES "public"."landing_home"("id") ON DELETE cascade ON UPDATE no action;
  ALTER TABLE "landing_home_trust_badges" ADD CONSTRAINT "landing_home_trust_badges_parent_id_fk" FOREIGN KEY ("_parent_id") REFERENCES "public"."landing_home"("id") ON DELETE cascade ON UPDATE no action;
  ALTER TABLE "landing_home_results" ADD CONSTRAINT "landing_home_results_parent_id_fk" FOREIGN KEY ("_parent_id") REFERENCES "public"."landing_home"("id") ON DELETE cascade ON UPDATE no action;
  ALTER TABLE "landing_home_testimonials" ADD CONSTRAINT "landing_home_testimonials_rubro_id_rubros_landing_id_fk" FOREIGN KEY ("rubro_id") REFERENCES "public"."rubros_landing"("id") ON DELETE set null ON UPDATE no action;
  ALTER TABLE "landing_home_testimonials" ADD CONSTRAINT "landing_home_testimonials_parent_id_fk" FOREIGN KEY ("_parent_id") REFERENCES "public"."landing_home"("id") ON DELETE cascade ON UPDATE no action;
  ALTER TABLE "landing_home_faq" ADD CONSTRAINT "landing_home_faq_parent_id_fk" FOREIGN KEY ("_parent_id") REFERENCES "public"."landing_home"("id") ON DELETE cascade ON UPDATE no action;
  ALTER TABLE "landing_home" ADD CONSTRAINT "landing_home_image_id_media_id_fk" FOREIGN KEY ("image_id") REFERENCES "public"."media"("id") ON DELETE set null ON UPDATE no action;
  ALTER TABLE "landing_home" ADD CONSTRAINT "landing_home_meta_image_id_media_id_fk" FOREIGN KEY ("meta_image_id") REFERENCES "public"."media"("id") ON DELETE set null ON UPDATE no action;
  ALTER TABLE "search_settings_disallow" ADD CONSTRAINT "search_settings_disallow_parent_id_fk" FOREIGN KEY ("_parent_id") REFERENCES "public"."search_settings"("id") ON DELETE cascade ON UPDATE no action;
  CREATE INDEX "posts_cover_idx" ON "posts" USING btree ("cover_id");
  CREATE UNIQUE INDEX "posts_slug_idx" ON "posts" USING btree ("slug");
  CREATE INDEX "posts_rubro_idx" ON "posts" USING btree ("rubro_id");
  CREATE INDEX "posts_category_idx" ON "posts" USING btree ("category_id");
  CREATE INDEX "posts_meta_meta_image_idx" ON "posts" USING btree ("meta_image_id");
  CREATE INDEX "posts_updated_at_idx" ON "posts" USING btree ("updated_at");
  CREATE INDEX "posts_created_at_idx" ON "posts" USING btree ("created_at");
  CREATE INDEX "posts__status_idx" ON "posts" USING btree ("_status");
  CREATE INDEX "_posts_v_parent_idx" ON "_posts_v" USING btree ("parent_id");
  CREATE INDEX "_posts_v_version_version_cover_idx" ON "_posts_v" USING btree ("version_cover_id");
  CREATE INDEX "_posts_v_version_version_slug_idx" ON "_posts_v" USING btree ("version_slug");
  CREATE INDEX "_posts_v_version_version_rubro_idx" ON "_posts_v" USING btree ("version_rubro_id");
  CREATE INDEX "_posts_v_version_version_category_idx" ON "_posts_v" USING btree ("version_category_id");
  CREATE INDEX "_posts_v_version_meta_version_meta_image_idx" ON "_posts_v" USING btree ("version_meta_image_id");
  CREATE INDEX "_posts_v_version_version_updated_at_idx" ON "_posts_v" USING btree ("version_updated_at");
  CREATE INDEX "_posts_v_version_version_created_at_idx" ON "_posts_v" USING btree ("version_created_at");
  CREATE INDEX "_posts_v_version_version__status_idx" ON "_posts_v" USING btree ("version__status");
  CREATE INDEX "_posts_v_created_at_idx" ON "_posts_v" USING btree ("created_at");
  CREATE INDEX "_posts_v_updated_at_idx" ON "_posts_v" USING btree ("updated_at");
  CREATE INDEX "_posts_v_latest_idx" ON "_posts_v" USING btree ("latest");
  CREATE UNIQUE INDEX "blog_categories_slug_idx" ON "blog_categories" USING btree ("slug");
  CREATE INDEX "blog_categories_updated_at_idx" ON "blog_categories" USING btree ("updated_at");
  CREATE INDEX "blog_categories_created_at_idx" ON "blog_categories" USING btree ("created_at");
  CREATE INDEX "rubros_landing_pains_order_idx" ON "rubros_landing_pains" USING btree ("_order");
  CREATE INDEX "rubros_landing_pains_parent_id_idx" ON "rubros_landing_pains" USING btree ("_parent_id");
  CREATE INDEX "rubros_landing_feats_order_idx" ON "rubros_landing_feats" USING btree ("_order");
  CREATE INDEX "rubros_landing_feats_parent_id_idx" ON "rubros_landing_feats" USING btree ("_parent_id");
  CREATE INDEX "rubros_landing_faq_order_idx" ON "rubros_landing_faq" USING btree ("_order");
  CREATE INDEX "rubros_landing_faq_parent_id_idx" ON "rubros_landing_faq" USING btree ("_parent_id");
  CREATE UNIQUE INDEX "rubros_landing_rubro_idx" ON "rubros_landing" USING btree ("rubro");
  CREATE INDEX "rubros_landing_meta_meta_image_idx" ON "rubros_landing" USING btree ("meta_image_id");
  CREATE INDEX "rubros_landing_updated_at_idx" ON "rubros_landing" USING btree ("updated_at");
  CREATE INDEX "rubros_landing_created_at_idx" ON "rubros_landing" USING btree ("created_at");
  CREATE INDEX "media_updated_at_idx" ON "media" USING btree ("updated_at");
  CREATE INDEX "media_created_at_idx" ON "media" USING btree ("created_at");
  CREATE UNIQUE INDEX "media_filename_idx" ON "media" USING btree ("filename");
  CREATE INDEX "media_sizes_card_sizes_card_filename_idx" ON "media" USING btree ("sizes_card_filename");
  CREATE INDEX "media_sizes_social_sizes_social_filename_idx" ON "media" USING btree ("sizes_social_filename");
  CREATE UNIQUE INDEX "users_email_idx" ON "users" USING btree ("email");
  CREATE INDEX "users_updated_at_idx" ON "users" USING btree ("updated_at");
  CREATE INDEX "users_created_at_idx" ON "users" USING btree ("created_at");
  CREATE UNIQUE INDEX "payload_kv_key_idx" ON "payload_kv" USING btree ("key");
  CREATE INDEX "payload_locked_documents_global_slug_idx" ON "payload_locked_documents" USING btree ("global_slug");
  CREATE INDEX "payload_locked_documents_updated_at_idx" ON "payload_locked_documents" USING btree ("updated_at");
  CREATE INDEX "payload_locked_documents_created_at_idx" ON "payload_locked_documents" USING btree ("created_at");
  CREATE INDEX "payload_locked_documents_rels_order_idx" ON "payload_locked_documents_rels" USING btree ("order");
  CREATE INDEX "payload_locked_documents_rels_parent_idx" ON "payload_locked_documents_rels" USING btree ("parent_id");
  CREATE INDEX "payload_locked_documents_rels_path_idx" ON "payload_locked_documents_rels" USING btree ("path");
  CREATE INDEX "payload_locked_documents_rels_posts_id_idx" ON "payload_locked_documents_rels" USING btree ("posts_id");
  CREATE INDEX "payload_locked_documents_rels_blog_categories_id_idx" ON "payload_locked_documents_rels" USING btree ("blog_categories_id");
  CREATE INDEX "payload_locked_documents_rels_rubros_landing_id_idx" ON "payload_locked_documents_rels" USING btree ("rubros_landing_id");
  CREATE INDEX "payload_locked_documents_rels_media_id_idx" ON "payload_locked_documents_rels" USING btree ("media_id");
  CREATE INDEX "payload_locked_documents_rels_users_id_idx" ON "payload_locked_documents_rels" USING btree ("users_id");
  CREATE INDEX "payload_preferences_key_idx" ON "payload_preferences" USING btree ("key");
  CREATE INDEX "payload_preferences_updated_at_idx" ON "payload_preferences" USING btree ("updated_at");
  CREATE INDEX "payload_preferences_created_at_idx" ON "payload_preferences" USING btree ("created_at");
  CREATE INDEX "payload_preferences_rels_order_idx" ON "payload_preferences_rels" USING btree ("order");
  CREATE INDEX "payload_preferences_rels_parent_idx" ON "payload_preferences_rels" USING btree ("parent_id");
  CREATE INDEX "payload_preferences_rels_path_idx" ON "payload_preferences_rels" USING btree ("path");
  CREATE INDEX "payload_preferences_rels_users_id_idx" ON "payload_preferences_rels" USING btree ("users_id");
  CREATE INDEX "payload_migrations_updated_at_idx" ON "payload_migrations" USING btree ("updated_at");
  CREATE INDEX "payload_migrations_created_at_idx" ON "payload_migrations" USING btree ("created_at");
  CREATE INDEX "landing_home_cards_order_idx" ON "landing_home_cards" USING btree ("_order");
  CREATE INDEX "landing_home_cards_parent_id_idx" ON "landing_home_cards" USING btree ("_parent_id");
  CREATE INDEX "landing_home_video_chapters_order_idx" ON "landing_home_video_chapters" USING btree ("_order");
  CREATE INDEX "landing_home_video_chapters_parent_id_idx" ON "landing_home_video_chapters" USING btree ("_parent_id");
  CREATE INDEX "landing_home_trust_badges_order_idx" ON "landing_home_trust_badges" USING btree ("_order");
  CREATE INDEX "landing_home_trust_badges_parent_id_idx" ON "landing_home_trust_badges" USING btree ("_parent_id");
  CREATE INDEX "landing_home_results_order_idx" ON "landing_home_results" USING btree ("_order");
  CREATE INDEX "landing_home_results_parent_id_idx" ON "landing_home_results" USING btree ("_parent_id");
  CREATE INDEX "landing_home_testimonials_order_idx" ON "landing_home_testimonials" USING btree ("_order");
  CREATE INDEX "landing_home_testimonials_parent_id_idx" ON "landing_home_testimonials" USING btree ("_parent_id");
  CREATE INDEX "landing_home_testimonials_rubro_idx" ON "landing_home_testimonials" USING btree ("rubro_id");
  CREATE INDEX "landing_home_faq_order_idx" ON "landing_home_faq" USING btree ("_order");
  CREATE INDEX "landing_home_faq_parent_id_idx" ON "landing_home_faq" USING btree ("_parent_id");
  CREATE INDEX "landing_home_image_idx" ON "landing_home" USING btree ("image_id");
  CREATE INDEX "landing_home_meta_meta_image_idx" ON "landing_home" USING btree ("meta_image_id");
  CREATE INDEX "search_settings_disallow_order_idx" ON "search_settings_disallow" USING btree ("_order");
  CREATE INDEX "search_settings_disallow_parent_id_idx" ON "search_settings_disallow" USING btree ("_parent_id");`)
}

export async function down({ db, payload, req }: MigrateDownArgs): Promise<void> {
  await db.execute(sql`
   DROP TABLE "posts" CASCADE;
  DROP TABLE "_posts_v" CASCADE;
  DROP TABLE "blog_categories" CASCADE;
  DROP TABLE "rubros_landing_pains" CASCADE;
  DROP TABLE "rubros_landing_feats" CASCADE;
  DROP TABLE "rubros_landing_faq" CASCADE;
  DROP TABLE "rubros_landing" CASCADE;
  DROP TABLE "media" CASCADE;
  DROP TABLE "users" CASCADE;
  DROP TABLE "payload_kv" CASCADE;
  DROP TABLE "payload_locked_documents" CASCADE;
  DROP TABLE "payload_locked_documents_rels" CASCADE;
  DROP TABLE "payload_preferences" CASCADE;
  DROP TABLE "payload_preferences_rels" CASCADE;
  DROP TABLE "payload_migrations" CASCADE;
  DROP TABLE "landing_home_cards" CASCADE;
  DROP TABLE "landing_home_video_chapters" CASCADE;
  DROP TABLE "landing_home_trust_badges" CASCADE;
  DROP TABLE "landing_home_results" CASCADE;
  DROP TABLE "landing_home_testimonials" CASCADE;
  DROP TABLE "landing_home_faq" CASCADE;
  DROP TABLE "landing_home" CASCADE;
  DROP TABLE "search_settings_disallow" CASCADE;
  DROP TABLE "search_settings" CASCADE;
  DROP TYPE "public"."enum_posts_status";
  DROP TYPE "public"."enum__posts_v_version_status";
  DROP TYPE "public"."enum_landing_home_cards_icon";`)
}
