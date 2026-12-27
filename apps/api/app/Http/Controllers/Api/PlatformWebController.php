<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PlatformSetting;
use App\Support\Audit;
use App\Support\BlogStudio;
use App\Support\PlanCoupons;
use App\Support\RichText;
use App\Support\SitePreview;
use App\Support\WebLeads;
use App\Support\WebPosts;
use App\Support\WebSite;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PlatformWebController extends Controller
{
    private function plans(): array
    {
        return DB::table('saas_plans')->orderBy('presentation_order')->get(['id', 'name'])->map(fn ($p) => ['value' => $p->id, 'label' => $p->name])->all();
    }

    private function couponRow(object $row, array $plans): array
    {
        $ids = PlanCoupons::planIds($row);
        $state = !$row->active ? 'inactive' : (PlanCoupons::problem($row) ? ($row->max_uses !== null && $row->used >= $row->max_uses ? 'exhausted' : 'expired') : 'active');

        return [
            'id'          => $row->id,
            'code'        => $row->code,
            'description' => $row->description,
            'kind'        => $row->percent_off !== null ? 'percent' : 'amount',
            'value'       => (float) ($row->percent_off ?? $row->amount_off),
            'months'      => (int) $row->months,
            'max_uses'    => $row->max_uses !== null ? (int) $row->max_uses : null,
            'used'        => (int) $row->used,
            'valid_until' => $row->valid_until,
            'active'      => (bool) $row->active,
            'plan_ids'    => $ids,
            'plan_names'  => collect($plans)->whereIn('value', $ids)->pluck('label')->values(),
            'state'       => $state,
            'text'        => PlanCoupons::text($row),
            'created_at'  => $row->created_at,
        ];
    }

    public function coupons()
    {
        $plans = $this->plans();

        $tenants = DB::table('saas_coupon_redemptions as r')->join('tenants as t', 't.id', '=', 'r.tenant_id')
            ->orderByDesc('r.created_at')->get(['r.coupon_id', 't.id', 't.name', 'r.created_at', 'r.cycles_left'])->groupBy('coupon_id');

        return response()->json([
            'ready' => true,
            'plans' => $plans,
            'items' => DB::table('saas_coupons')->orderByDesc('created_at')->get()->map(fn ($row) => $this->couponRow($row, $plans) + [
                'tenants' => ($tenants[$row->id] ?? collect())->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'at' => $t->created_at, 'cycles_left' => (int) $t->cycles_left])->values(),
            ])->values(),
        ]);
    }

    private function couponValues(Request $request, ?string $id = null): array
    {
        $request->merge(['code' => PlanCoupons::normalize($request->input('code'))]);
        $values = $request->validate([
            'code'        => ['required', 'regex:/^[A-Z0-9_-]{4,30}$/', Rule::unique('saas_coupons', 'code')->ignore($id)],
            'description' => 'nullable|string|max:200',
            'kind'        => 'required|in:percent,amount',
            'value'       => 'required|numeric|min:0.01' . ($request->input('kind') === 'percent' ? '|max:100' : '|max:99999'),
            'months'      => 'required|integer|min:1|max:36',
            'max_uses'    => 'nullable|integer|min:1|max:1000000',
            'valid_until' => 'nullable|date_format:Y-m-d',
            'active'      => 'boolean',
            'plan_ids'    => 'array',
            'plan_ids.*'  => 'uuid|exists:saas_plans,id',
        ], [
            'code.regex'   => 'El código lleva de 4 a 30 letras o números, sin espacios ni tildes.',
            'code.unique'  => 'Ya existe un cupón con ese código.',
            'value.max'    => 'El porcentaje va de 1 a 100.',
            'value.min'    => 'Escribe cuánto descuenta.',
            'months.max'   => 'Un cupón vale como mucho 36 meses.',
        ]);

        return [
            'code'        => $values['code'],
            'description' => $values['description'] ?? null,
            'percent_off' => $values['kind'] === 'percent' ? $values['value'] : null,
            'amount_off'  => $values['kind'] === 'amount' ? $values['value'] : null,
            'months'      => $values['months'],
            'max_uses'    => $values['max_uses'] ?? null,
            'valid_until' => $values['valid_until'] ?? null,
            'active'      => $values['active'] ?? true,
            'plan_ids'    => json_encode(array_values(array_unique($values['plan_ids'] ?? []))),
        ];
    }

    public function storeCoupon(Request $request)
    {
        $values = $this->couponValues($request);
        $id = (string) Str::uuid();
        DB::table('saas_coupons')->insert($values + ['id' => $id, 'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);
        $row = DB::table('saas_coupons')->where('id', $id)->first();
        Audit::log($request, 'plan_coupon.created', ['entity_type' => 'plan_coupon', 'entity_id' => $id, 'entity_label' => $row->code, 'after' => ['code' => $row->code, 'text' => PlanCoupons::text($row)]]);

        return response()->json(['item' => $this->couponRow($row, $this->plans())], 201);
    }

    public function updateCoupon(Request $request, string $coupon)
    {
        $before = DB::table('saas_coupons')->where('id', $coupon)->first();
        abort_unless($before, 404);
        $values = $this->couponValues($request, $coupon);

        if ($values['max_uses'] !== null && $values['max_uses'] < (int) $before->used) {
            throw ValidationException::withMessages(['max_uses' => "Ya se usó {$before->used} veces: los usos máximos no pueden ser menos."]);
        }

        if ((int) $before->used > 0 && $values['code'] !== $before->code) {
            throw ValidationException::withMessages(['code' => 'Este cupón ya se usó: no se le puede cambiar el código.']);
        }

        DB::table('saas_coupons')->where('id', $coupon)->update($values + ['updated_at' => now()]);
        $row = DB::table('saas_coupons')->where('id', $coupon)->first();
        Audit::log($request, 'plan_coupon.updated', ['entity_type' => 'plan_coupon', 'entity_id' => $coupon, 'entity_label' => $row->code, 'before' => ['text' => PlanCoupons::text($before), 'active' => (bool) $before->active, 'max_uses' => $before->max_uses, 'valid_until' => $before->valid_until], 'after' => ['text' => PlanCoupons::text($row), 'active' => (bool) $row->active, 'max_uses' => $row->max_uses, 'valid_until' => $row->valid_until]]);

        return response()->json(['item' => $this->couponRow($row, $this->plans())]);
    }

    public function destroyCoupon(Request $request, string $coupon)
    {
        $row = DB::table('saas_coupons')->where('id', $coupon)->first();
        abort_unless($row, 404);
        abort_if((int) $row->used > 0 || DB::table('saas_coupon_redemptions')->where('coupon_id', $coupon)->exists(), 422, 'Este cupón ya se usó y no se puede eliminar. Puedes desactivarlo para que nadie más lo use.');
        DB::table('saas_coupons')->where('id', $coupon)->delete();
        Audit::log($request, 'plan_coupon.deleted', ['entity_type' => 'plan_coupon', 'entity_id' => $coupon, 'entity_label' => $row->code]);

        return response()->noContent();
    }

    public function funnel(Request $request)
    {
        $values = $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d']);

        return response()->json(['ready' => true] + WebLeads::funnel($values['from'] ?? null, $values['to'] ?? null));
    }

    public function settings()
    {
        return response()->json(['values' => WebSite::settings(), 'defaults' => WebSite::defaults(), 'legal_pages' => WebSite::LEGAL]);
    }

    public function updateSettings(Request $request)
    {
        if (is_string($request->input('google_verification')) && preg_match('/content=["\']([^"\']+)["\']/i', $request->input('google_verification'), $found)) {
            $request->merge(['google_verification' => $found[1]]);
        }

        $values = $request->validate([
            'url'              => 'nullable|url|max:190',
            'phone'            => 'nullable|string|max:30',
            'whatsapp'         => ['nullable', 'string', 'max:30', 'regex:/^\+?[0-9 ]{8,20}$/'],
            'whatsapp_message' => 'nullable|string|max:300',
            'email'            => 'nullable|email|max:190',
            'seo_title'        => 'nullable|string|max:70',
            'seo_description'  => 'nullable|string|max:' . WebPosts::SEO_DESCRIPTION_MAX,
            'canonical'        => ['nullable', 'url', 'max:190', 'regex:#^https://#i'],
            'noindex'          => 'boolean',
            'socials'          => 'array:' . implode(',', array_keys(WebSite::SOCIALS)),
            ...collect(WebSite::SOCIALS)->mapWithKeys(fn ($network, $key) => ["socials.{$key}" => ['nullable', 'string', 'max:190', 'url', function ($attribute, $value, $fail) use ($key, $network) {
                if (!WebSite::isSocialUrl($key, $value)) {
                    $fail("El enlace de {$network[0]} debe empezar con https:// y ser de {$network[1][0]}.");
                }
            }]])->all(),
            'google_verification' => ['nullable', 'string', 'regex:/^[A-Za-z0-9_-]{20,100}$/'],
            'rubros_title'     => 'required|string|max:120',
            'rubros_text'      => 'nullable|string|max:300',
            'pricing_title'    => 'required|string|max:120',
            'pricing_text'     => 'nullable|string|max:300',
            'cta_title'        => 'required|string|max:120',
            'cta_text'         => 'nullable|string|max:300',
            'contact_form'     => 'boolean',
            'chat_enabled'     => 'boolean',
            'chat_greeting'    => 'nullable|string|max:300',
            'faq'              => 'array|max:12',
            'faq.*.q'          => 'required|string|max:200',
            'faq.*.a'          => 'required|string|max:1000',
            'ga4_id'           => ['nullable', 'regex:/^G-[A-Z0-9]{4,20}$/'],
            'meta_pixel_id'    => ['nullable', 'regex:/^[0-9]{6,20}$/'],
            'cookie_banner'    => 'boolean',
            'cookie_text'      => 'required|string|max:400',
            'legal'            => 'array',
            'legal.terminos'   => 'nullable|string|max:60000',
            'legal.reserva'    => 'nullable|string|max:60000',
            'legal.privacidad' => 'nullable|string|max:60000',
            'legal.cookies'    => 'nullable|string|max:60000',
            'promo_enabled'    => 'boolean',
            'promo_text'       => 'nullable|string|max:160',
            'promo_coupon'     => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9_-]+$/'],
            'hero_video_url'   => ['nullable', 'string', 'max:300', 'regex:#^https://#i'],
            'video_url'        => ['nullable', 'string', 'max:300', 'regex:#^https://#i'],
            'video_title'      => 'nullable|string|max:120',
            'video_chapters'   => 'array|max:12',
            'video_chapters.*.time'  => ['required', 'string', 'regex:/^\d{1,2}:\d{2}$/'],
            'video_chapters.*.label' => 'required|string|max:80',
            'trust_badges'     => 'array|max:8',
            'trust_badges.*.label'  => 'required|string|max:60',
            'trust_badges.*.detail' => 'nullable|string|max:120',
            'results'          => 'array|max:6',
            'results.*.value'  => 'required|string|max:20',
            'results.*.label'  => 'required|string|max:100',
            'testimonials'     => 'array|max:12',
            'testimonials.*.text'     => 'required|string|max:400',
            'testimonials.*.name'     => 'required|string|max:80',
            'testimonials.*.business' => 'nullable|string|max:120',
            'testimonials.*.rubro'    => 'nullable|string|max:50|exists:business_types,slug',
            'testimonials.*.result'   => 'nullable|string|max:80',
            'partners_enabled'    => 'boolean',
            'partners_title'      => 'nullable|string|max:120',
            'partners_text'       => 'nullable|string|max:400',
            'partners_conditions' => 'nullable|string|max:2000',
            'popup_enabled'    => 'boolean',
            'popup_title'      => 'nullable|string|max:100',
            'popup_text'       => 'nullable|string|max:300',
            'popup_delay'      => 'nullable|integer|min:5|max:120',
            'demo_enabled'     => 'boolean',
        ], [
            'promo_coupon.regex'            => 'El cupón lleva solo letras, números y guiones.',
            'hero_video_url.regex'          => 'El video debe ser un enlace que empiece con https://',
            'video_url.regex'               => 'El video debe ser un enlace que empiece con https://',
            'video_chapters.*.time.regex'   => 'Escribe el minuto de cada capítulo como 0:00 o 12:30.',
            'video_chapters.*.label.required' => 'Ponle un nombre a cada capítulo.',
            'trust_badges.*.label.required' => 'Cada sello necesita su nombre.',
            'results.*.value.required'      => 'Cada resultado necesita su cifra.',
            'results.*.label.required'      => 'Cada resultado necesita su descripción.',
            'testimonials.*.text.required'  => 'Cada testimonio necesita su texto.',
            'testimonials.*.name.required'  => 'Cada testimonio necesita el nombre de quien lo dice.',
            'url.url'            => 'Escribe la dirección completa, por ejemplo https://www.tusitio.com.',
            'canonical.url'      => 'Escribe la dirección principal completa, por ejemplo https://www.tusitio.com.',
            'canonical.regex'    => 'La dirección principal debe empezar con https://',
            'socials.*.url'      => 'Pega el enlace completo de tu perfil, tal como sale en el navegador.',
            'whatsapp.regex'     => 'Escribe el WhatsApp solo con números, con el código del país (ej. +51 999 888 777).',
            'ga4_id.regex'       => 'El código de Google Analytics empieza con G- (ej. G-AB12CD34EF).',
            'google_verification.regex' => 'Pega el código que te da Google Search Console en «Etiqueta HTML», tal como lo copias.',
            'meta_pixel_id.regex' => 'El número del píxel de Meta lleva solo números.',
            'seo_description.max' => 'La descripción para buscadores no debe pasar de ' . WebPosts::SEO_DESCRIPTION_MAX . ' caracteres.',
            'faq.*.q.required'   => 'Cada pregunta frecuente necesita su pregunta.',
            'faq.*.a.required'   => 'Cada pregunta frecuente necesita su respuesta.',
        ]);

        $before = WebSite::settings();
        $next = array_merge($before, $values, WebSite::cleanContent($values));
        $next['popup_delay'] = (int) ($next['popup_delay'] ?? 20) ?: 20;
        $next['promo_coupon'] = !empty($next['promo_coupon']) ? mb_strtoupper(trim($next['promo_coupon'])) : null;
        $next['url'] = $next['url'] ? rtrim($next['url'], '/') : null;
        $next['canonical'] = $next['canonical'] ? rtrim($next['canonical'], '/') : null;
        $next['noindex'] = (bool) $next['noindex'];
        $next['socials'] = array_map(fn ($url) => trim((string) $url) ?: null, array_merge($before['socials'], $values['socials'] ?? []));
        $next['legal'] = array_merge($before['legal'], collect($values['legal'] ?? [])->map(fn ($html) => RichText::normalize((string) $html))->all());

        if ($next['legal'] !== $before['legal']) {
            $next['legal_updated_at'] = now()->toIso8601String();
        }

        PlatformSetting::put(['site' => $next]);
        $changed = collect(array_keys($next))->filter(fn ($key) => ($before[$key] ?? null) !== ($next[$key] ?? null) && $key !== 'legal_updated_at')->values();
        Audit::log($request, 'web.settings_changed', ['after' => ['campos' => $changed->implode(', ')]]);

        return $this->settings();
    }

    private function postRow(object $post): array
    {
        return WebPosts::present($post, true) + ['seo_warnings' => WebPosts::seoWarnings($post), 'revision' => is_string($post->revision ?? null) ? json_decode($post->revision, true) : null];
    }

    public function posts()
    {
        return response()->json([
            'ready'          => true,
            'items'          => (function () { $stats = WebPosts::stats(); return DB::table('web_posts')->orderByDesc('updated_at')->get()->map(fn ($post) => $this->postRow($post) + ($stats[$post->slug] ?? ['leads' => 0, 'signups' => 0]))->values(); })(),
            'business_types' => $this->postTypes(),
            'ai'             => BlogStudio::writer() !== null,
        ]);
    }

    private function postTypes(): Collection
    {
        return DB::table('business_types')->orderBy('sort_order')->get(['slug', 'name'])->map(fn ($b) => ['value' => $b->slug, 'label' => $b->name]);
    }

    private function findPost(string $id): object
    {
        $post = DB::table('web_posts')->where('id', $id)->first();
        abort_unless($post !== null, 404, 'No encontramos ese artículo.');

        return $post;
    }

    public function showPost(string $post)
    {
        $row = $this->findPost($post);

        return response()->json([
            'item'           => $this->postRow($row) + (WebPosts::stats()[$row->slug] ?? ['leads' => 0, 'signups' => 0]),
            'business_types' => $this->postTypes(),
            'ai'             => BlogStudio::writer() !== null,
            'token'          => SitePreview::token('post', $row->id),
        ]);
    }

    public function autosavePost(Request $request, ?string $post = null)
    {
        $before = $post ? $this->findPost($post) : null;
        $values = $request->validate([
            'title'           => 'nullable|string|max:160',
            'slug'            => 'nullable|string|max:90',
            'excerpt'         => 'nullable|string|max:300',
            'body'            => 'nullable|string|max:200000',
            'business_type'   => 'nullable|string|exists:business_types,slug',
            'seo_title'       => 'nullable|string|max:120',
            'seo_description' => 'nullable|string|max:300',
            'author'          => 'nullable|string|max:150',
            'keyword'         => 'nullable|string|max:80',
        ]);
        $values = array_merge(array_fill_keys(['title', 'slug', 'excerpt', 'body', 'business_type', 'seo_title', 'seo_description', 'author', 'keyword'], null), $values);
        $values['body'] = RichText::cleanForSite((string) $values['body']);
        $values['keyword'] = trim((string) $values['keyword']) !== '' ? mb_strtolower(trim((string) $values['keyword'])) : null;

        if ($before && $before->status === 'published') {
            DB::table('web_posts')->where('id', $post)->update(['revision' => json_encode($values + ['saved_at' => now()->toIso8601String()], JSON_UNESCAPED_UNICODE)]);

            return $this->showPost($post);
        }

        $values['title'] = trim((string) $values['title']) ?: 'Artículo sin título';
        $values['slug'] = BlogStudio::freeSlug($values['slug'] ?: $values['title'], $post);

        if ($before) {
            DB::table('web_posts')->where('id', $post)->update($values + ['updated_at' => now()]);

            return $this->showPost($post);
        }

        $id = (string) Str::uuid();
        DB::table('web_posts')->insert($values + ['id' => $id, 'status' => 'draft', 'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);
        Audit::log($request, 'web.post_created', ['entity_type' => 'web_post', 'entity_id' => $id, 'entity_label' => $values['title']]);

        return $this->showPost($id)->setStatusCode(201);
    }

    public function dropRevision(string $post)
    {
        $this->findPost($post);
        DB::table('web_posts')->where('id', $post)->update(['revision' => null]);

        return $this->showPost($post);
    }

    public function ideas()
    {
        return response()->json(['items' => BlogStudio::ideas(), 'business_types' => $this->postTypes(), 'ai' => BlogStudio::writer() !== null]);
    }

    public function saveIdeas(Request $request)
    {
        $values = $request->validate([
            'items'                 => 'present|array|max:' . BlogStudio::MAX_IDEAS,
            'items.*.id'            => 'nullable|string|max:20|alpha_num',
            'items.*.business_type' => 'nullable|string|exists:business_types,slug',
            'items.*.topic'         => 'required|string|max:160',
            'items.*.keyword'       => 'nullable|string|max:80',
        ], ['items.*.topic.required' => 'Escribe el tema de cada idea.', 'items.max' => 'Puedes guardar hasta ' . BlogStudio::MAX_IDEAS . ' ideas.']);
        BlogStudio::saveIdeas($values['items']);

        return $this->ideas();
    }

    public function writePost(Request $request)
    {
        $values = $request->validate([
            'topic'         => 'required|string|min:5|max:300',
            'business_type' => 'nullable|string|exists:business_types,slug',
            'keyword'       => 'nullable|string|max:80',
        ], ['topic.required' => 'Escribe de qué quieres que trate.', 'topic.min' => 'Cuenta un poco más de qué quieres que trate.']);
        $writer = BlogStudio::writer();
        abort_unless($writer !== null, 422, 'Aún no hay un proveedor de inteligencia artificial conectado. Conéctalo en Configuración para usar esta ayuda.');

        try {
            $answer = $writer->write(BlogStudio::instructions($values['business_type'] ?? null), "Tema: {$values['topic']}" . (!empty($values['keyword']) ? "\nPalabra clave: {$values['keyword']}" : ''));
        } catch (\RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        $draft = BlogStudio::parse($answer);
        abort_unless($draft !== null, 422, 'La inteligencia artificial no devolvió un artículo completo. Prueba otra vez o cambia el tema.');
        $id = (string) Str::uuid();
        DB::table('web_posts')->insert($draft + [
            'id' => $id, 'slug' => BlogStudio::freeSlug($draft['title']), 'business_type' => $values['business_type'] ?? null, 'status' => 'draft',
            'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        Audit::log($request, 'web.post_created', ['entity_type' => 'web_post', 'entity_id' => $id, 'entity_label' => $draft['title'], 'after' => ['origen' => 'Borrador con IA']]);

        return response()->json(['item' => $this->postRow($this->findPost($id)), 'doubts' => BlogStudio::doubts($draft['body'])], 201);
    }

    private function postValues(Request $request, ?string $id = null): array
    {
        if (!$request->filled('slug') && $request->filled('title')) {
            $request->merge(['slug' => WebPosts::slug((string) $request->input('title'))]);
        } else {
            $request->merge(['slug' => WebPosts::slug((string) $request->input('slug'))]);
        }

        $values = $request->validate([
            'title'           => 'required|string|min:5|max:160',
            'slug'            => ['required', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/', 'max:80', Rule::unique('web_posts', 'slug')->ignore($id)],
            'excerpt'         => 'nullable|string|max:300',
            'body'            => 'required|string|max:200000',
            'business_type'   => 'nullable|string|exists:business_types,slug',
            'seo_title'       => 'nullable|string|max:120',
            'seo_description' => 'nullable|string|max:300',
            'author'          => 'nullable|string|max:150',
            'keyword'         => 'nullable|string|max:80',
            'status'          => 'required|in:draft,published',
            'published_at'    => ['nullable', 'date', function ($attribute, $value, $fail) use ($request) {
                if ($request->input('status') === 'published' && strtotime((string) $value) <= now()->timestamp) {
                    $fail('Elige una fecha y una hora que todavía no pasaron.');
                }
            }],
        ], [
            'title.required' => 'Escribe el título del artículo.',
            'body.required'  => 'Escribe el contenido del artículo.',
            'published_at.date' => 'Elige la fecha y la hora en que debe salir.',
            'slug.unique'    => 'Ya hay un artículo con esa dirección. Cámbiala un poco.',
            'slug.regex'     => 'La dirección lleva solo letras sin tildes, números y guiones.',
        ]);

        $values['body'] = RichText::cleanForSite($values['body']);
        $values['published_at'] = $values['status'] === 'published' && !empty($values['published_at']) ? Carbon::parse($values['published_at'])->utc() : null;

        $values['keyword'] = trim((string) ($values['keyword'] ?? '')) !== '' ? mb_strtolower(trim($values['keyword'])) : null;

        return $values;
    }

    public function storePost(Request $request)
    {
        $values = $this->postValues($request);
        $id = (string) Str::uuid();
        $scheduled = $values['published_at'] !== null;
        $values['published_at'] ??= $values['status'] === 'published' ? now() : null;
        DB::table('web_posts')->insert($values + [
            'id' => $id,
            'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        Audit::log($request, $scheduled ? 'web.post_scheduled' : ($values['status'] === 'published' ? 'web.post_published' : 'web.post_created'), ['entity_type' => 'web_post', 'entity_id' => $id, 'entity_label' => $values['title']]);

        return response()->json(['item' => $this->postRow(DB::table('web_posts')->where('id', $id)->first())], 201);
    }

    public function updatePost(Request $request, string $post)
    {
        $before = DB::table('web_posts')->where('id', $post)->first();
        abort_unless($before, 404);
        $values = $this->postValues($request, $post);
        $state = WebPosts::state($before);
        $scheduled = $values['published_at'] !== null;
        $values['published_at'] ??= match (true) {
            $values['status'] === 'published' && $state === 'published' => $before->published_at,
            $values['status'] === 'published'                          => now(),
            $state === 'scheduled'                                     => null,
            default                                                    => $before->published_at,
        };
        DB::table('web_posts')->where('id', $post)->update($values + ['revision' => null, 'updated_at' => now()]);

        $action = match (true) {
            $scheduled                                                 => 'web.post_scheduled',
            $values['status'] === 'published' && $state !== 'published' => 'web.post_published',
            $values['status'] === 'draft' && $state !== 'draft'         => 'web.post_unpublished',
            default                                                    => 'web.post_updated',
        };
        Audit::log($request, $action, ['entity_type' => 'web_post', 'entity_id' => $post, 'entity_label' => $values['title']]);

        return response()->json(['item' => $this->postRow(DB::table('web_posts')->where('id', $post)->first())]);
    }

    public function destroyPost(Request $request, string $post)
    {
        $row = DB::table('web_posts')->where('id', $post)->first();
        abort_unless($row, 404);

        if ($row->cover_path) {
            \App\Support\Files::disk()->delete($row->cover_path);
        }

        DB::table('web_posts')->where('id', $post)->delete();
        Audit::log($request, 'web.post_deleted', ['entity_type' => 'web_post', 'entity_id' => $post, 'entity_label' => $row->title]);

        return response()->noContent();
    }

    public function uploadCover(Request $request, string $post)
    {
        $row = DB::table('web_posts')->where('id', $post)->first();
        abort_unless($row, 404);
        $file = $request->validate(['file' => 'required|file|mimes:png,jpg,jpeg,webp|max:3072'], [
            'file.required' => 'Elige la imagen.',
            'file.mimes'    => 'La portada debe ser PNG, JPG o WEBP.',
            'file.max'      => 'La portada pesa más de 3 MB. Usa una más liviana.',
        ])['file'];
        $size = @getimagesize($file->getRealPath());
        abort_unless($size, 422, 'Ese archivo no es una imagen válida.');
        abort_if($size[0] < 600 || $size[1] < 300, 422, "La portada es muy pequeña ({$size[0]}×{$size[1]} px): usa una de al menos 1200×630 px para que se vea nítida al compartirla.");

        if ($row->cover_path) {
            \App\Support\Files::disk()->delete($row->cover_path);
        }

        $path = $file->storeAs('web-posts', $post . '-' . Str::random(6) . '.' . \App\Support\Uploads::extension($file, 'jpg'), \App\Support\Files::name());
        DB::table('web_posts')->where('id', $post)->update(['cover_path' => $path, 'updated_at' => now()]);
        Audit::log($request, 'web.post_updated', ['entity_type' => 'web_post', 'entity_id' => $post, 'entity_label' => $row->title, 'after' => ['portada' => 'nueva']]);

        return response()->json(['item' => $this->postRow(DB::table('web_posts')->where('id', $post)->first())]);
    }

    public function removeCover(Request $request, string $post)
    {
        $row = DB::table('web_posts')->where('id', $post)->first();
        abort_unless($row !== null, 404);

        if ($row->cover_path) {
            \App\Support\Files::disk()->delete($row->cover_path);
        }

        DB::table('web_posts')->where('id', $post)->update(['cover_path' => null, 'updated_at' => now()]);

        return response()->json(['item' => $this->postRow(DB::table('web_posts')->where('id', $post)->first())]);
    }
}
