<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SaaSPlan;
use App\Support\Currency;
use App\Support\DemoPage;
use App\Support\DemoRequests;
use App\Support\HomePage;
use App\Support\LeadProposals;
use App\Support\PlanCoupons;
use App\Support\RichText;
use App\Support\SitePreview;
use App\Support\WebLeads;
use App\Support\WebPosts;
use App\Support\WebRubros;
use App\Support\WebSite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class WebController extends Controller
{
    public function site()
    {
        return response()->json($this->sitePayload());
    }

    private function sitePayload(?array $draft = null): array
    {
        return [
            'site'           => WebSite::publicPayload($draft['site'] ?? null, $draft['landing'] ?? null),
            'plans'          => WebSite::plans(),
            'business_types' => WebSite::businessTypes(),
            'posts'          => WebPosts::published(3),
            'images'         => \App\Support\SiteImages::publicMap(),
            'addons'         => WebSite::addons(),
            'rubro_groups'   => collect(\App\Models\BusinessType::GROUPS)->map(fn ($name) => ['name' => $name, 'benefits' => \App\Support\WebRubros::GROUP_BENEFITS[$name] ?? []])->values(),
            'heard_from'     => collect(WebLeads::HEARD_FROM)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
        ];
    }

    public function preview(string $token)
    {
        $data = SitePreview::read($token);
        abort_unless($data !== null, 410, 'La vista previa venció. Ábrela otra vez desde la consola.');

        if ($data['kind'] === 'home') {
            return response()->json(['kind' => 'home', 'data' => $this->sitePayload(HomePage::preview())])->header('Cache-Control', 'no-store');
        }

        $post = DB::table('web_posts')->where('id', $data['id'])->first();
        abort_unless($post, 404, 'No encontramos ese artículo.');
        $revision = is_string($post->revision) ? (array) json_decode($post->revision, true) : [];
        unset($revision['slug'], $revision['saved_at']);

        return response()->json(['kind' => 'post', 'data' => $this->postPayload((object) array_merge((array) $post, array_filter($revision, fn ($value) => $value !== null)))])->header('Cache-Control', 'no-store');
    }

    public function demo()
    {
        return response()->json(DemoPage::publicPayload() + ['examples' => \App\Support\DemoBusinesses::publicPayload()]);
    }

    public function businessType(string $slug)
    {
        $type = collect(WebSite::businessTypes(true))->firstWhere('slug', $slug);
        abort_unless($type, 404, 'No encontramos ese rubro.');

        return response()->json([
            'business_type' => $type,
            'image'         => \App\Support\SiteImages::one(\App\Support\SiteImages::RUBRO . $slug),
            'testimonials'  => collect(WebSite::settings()['testimonials'])->where('rubro', $slug)->values(),
            'others'        => collect(WebSite::businessTypes())->where('slug', '!=', $slug)->values(),
            'posts'         => WebPosts::published(3, $slug),
        ]);
    }

    public function businessTypeImage(string $slug)
    {
        $url = WebRubros::imageUrl($slug);
        abort_if($url === null, 404);

        return redirect()->away($url, 302, ['Cache-Control' => 'no-store']);
    }

    public function posts(Request $request)
    {
        $rubro = $request->query('rubro');

        return response()->json([
            'items'          => WebPosts::published(60, is_string($rubro) && $rubro !== '' ? $rubro : null),
            'business_types' => WebSite::businessTypes(),
            'with_posts'     => WebPosts::businessTypes(),
        ]);
    }

    private function postPayload(object $post): array
    {
        $related = collect(WebPosts::published(4, $post->business_type));

        if ($related->where('id', '!=', $post->id)->count() < 3) {
            $related = $related->concat(WebPosts::published(8))->unique('id');
        }

        return [
            'post'          => WebPosts::present($post, true),
            'related'       => $related->where('id', '!=', $post->id)->take(3)->values(),
            'business_type' => $post->business_type ? collect(WebSite::businessTypes())->firstWhere('slug', $post->business_type) : null,
            'image'         => $post->business_type ? \App\Support\SiteImages::one(\App\Support\SiteImages::RUBRO . $post->business_type) : null,
        ];
    }

    public function post(string $slug)
    {
        $post = WebPosts::visible()->where('slug', $slug)->first();
        abort_unless($post !== null, 404, 'No encontramos ese artículo.');

        return response()->json($this->postPayload($post));
    }

    public function cover(string $post)
    {
        abort_unless(\Illuminate\Support\Str::isUuid($post), 404);
        $path = DB::table('web_posts')->where('id', $post)->value('cover_path');
        abort_unless($path && \App\Support\Files::disk()->exists($path), 404);

        return \App\Support\Files::serve($path, ['Cache-Control' => 'public, max-age=86400']);
    }

    public function sitemap()
    {
        return response()->json([
            'plans_updated_at' => DB::table('saas_plans')->where('status', 'active')->where('is_public_catalog', true)->max('updated_at'),
            'business_types'   => collect(WebSite::businessTypes())
                ->map(fn ($type) => $type + ['page' => WebRubros::stored($type['slug'])])
                ->reject(fn ($type) => !empty($type['page']['noindex']) || !empty($type['page']['canonical']))
                ->map(fn ($type) => ['slug' => $type['slug'], 'updated_at' => collect([$type['updated_at'], $type['page']['updated_at'] ?? null])->filter()->sortBy(fn ($date) => strtotime((string) $date))->last()])
                ->values(),
            'posts'            => WebPosts::visible()->orderByDesc('published_at')->get(['slug', 'title', 'excerpt', 'seo_description', 'published_at', 'updated_at']),
            'legal_updated_at' => WebSite::settings()['legal_updated_at'],
        ]);
    }

    public function legal(string $page)
    {
        abort_unless(array_key_exists($page, WebSite::LEGAL), 404);
        $site = WebSite::settings();

        return response()->json([
            'title'      => WebSite::LEGAL[$page],
            'html'       => RichText::clean(WebSite::fill((string) ($site['legal'][$page] ?? ''))),
            'updated_at' => $site['legal_updated_at'],
        ]);
    }

    public function visit(Request $request)
    {
        $values = $request->validate([
            'page'          => ['required', Rule::in(WebLeads::PAGES)],
            'business_type' => 'nullable|string|max:50|alpha_dash',
            'utm_source'    => 'nullable|string|max:80',
            'referrer'      => 'nullable|string|max:500',
            'post'          => ['nullable', 'string', 'max:90', 'regex:/^[a-z0-9-]+$/'],
        ]);

        WebLeads::recordVisit($values['page'], WebLeads::sourceOf($values['utm_source'] ?? null, $values['referrer'] ?? null, $request->getHost()), $values['business_type'] ?? null);

        if ($values['page'] === 'post' && !empty($values['post'])) {
            WebPosts::countView($values['post']);
        }

        return response()->noContent();
    }

    public function lead(Request $request)
    {
        abort_unless(WebSite::settings()['contact_form'], 404);
        $openings = $request->input('form') === 'demo' ? DemoRequests::openings() : [];
        $day = is_string($request->input('preferred_on')) ? $request->input('preferred_on') : '';

        $values = $request->validate([
            'name'          => 'required|string|min:2|max:150',
            'phone'         => 'required|string|min:6|max:30',
            'email'         => 'nullable|email|max:190',
            'business'      => 'nullable|string|max:200',
            'business_type' => 'nullable|string|max:50|exists:business_types,slug',
            'professionals' => 'nullable|integer|min:1|max:1000',
            'consent'       => 'accepted',
            'utm'           => 'nullable|array',
            'website'       => 'nullable|max:0',
            'form'          => 'nullable|in:contact,demo',
            'preferred_on'   => ['nullable', 'required_if:form,demo', 'date_format:Y-m-d', Rule::in(array_keys($openings))],
            'preferred_slot' => ['nullable', 'required_if:form,demo', Rule::in(array_keys($openings[$day] ?? DemoRequests::SLOTS))],
        ], [
            'preferred_on.required_if'   => 'Elige un día para la demostración.',
            'preferred_on.in'            => 'Ese día no está disponible. Elige uno de los que ves en la página.',
            'preferred_slot.required_if' => 'Elige en qué parte del día te acomoda.',
            'preferred_slot.in'          => 'Ese horario no está disponible ese día. Elige otro.',
            'name.required'  => 'Escribe tu nombre.',
            'phone.required' => 'Escribe tu celular para que te llamemos.',
            'consent.accepted' => 'Para llamarte necesitamos que aceptes la política de privacidad.',
            'website.max'    => 'No pudimos enviar tus datos.',
        ]);

        if (($values['form'] ?? null) === 'demo') {
            DemoRequests::submit(['name' => trim($values['name']), 'phone' => trim($values['phone'])] + $values);

            return response()->json([
                'message' => '¡Gracias! Te escribiremos para confirmar el día y la hora.',
                'summary' => 'Preferencia: ' . DemoRequests::describe($values['preferred_on'], $values['preferred_slot']) . '.',
            ], 201);
        }

        if (WebLeads::askedAgain($values)) {
            return response()->json(['message' => '¡Gracias! Te llamaremos pronto.'], 201);
        }

        WebLeads::create([
            'name'          => trim($values['name']),
            'phone'         => trim($values['phone']),
            'email'         => $values['email'] ?? null,
            'business'      => $values['business'] ?? null,
            'business_type' => $values['business_type'] ?? null,
            'professionals' => $values['professionals'] ?? null,
            'source'        => 'contacto',
            'utm'           => $values['utm'] ?? [],
            'note'          => 'Pidió que lo llamen desde el sitio web.',
        ]);

        return response()->json(['message' => '¡Gracias! Te llamaremos pronto.'], 201);
    }

    public function proposal(string $token)
    {
        $proposal = LeadProposals::open($token);
        abort_if($proposal === null, 404, 'No encontramos esa propuesta. Pide que te la envíen de nuevo.');

        return response()->json($proposal);
    }

    public function coupon(Request $request)
    {
        $values = $request->validate([
            'code'    => 'required|string|max:30',
            'plan_id' => 'nullable|uuid',
            'cycle'   => 'nullable|in:monthly,yearly',
        ], ['code.required' => 'Escribe el cupón.']);

        $coupon = PlanCoupons::check($values['code'], $values['plan_id'] ?? null, 'code');
        $plan = !empty($values['plan_id']) ? SaaSPlan::find($values['plan_id']) : null;
        $cycle = $values['cycle'] ?? 'monthly';
        $preview = null;

        if ($plan) {
            $price = $cycle === 'yearly' ? (float) $plan->price_yearly : (float) $plan->price_monthly;
            $redemption = (object) ['percent_off' => $coupon->percent_off, 'amount_off' => $coupon->amount_off, 'cycles_left' => $coupon->months];
            $preview = ['price' => round($price, 2), 'first_charge' => round($price - PlanCoupons::discount($redemption, $price, $cycle), 2), 'currency' => $plan->currency, 'symbol' => Currency::present($plan->currency)['symbol']];
        }

        return response()->json(['code' => $coupon->code, 'text' => PlanCoupons::text($coupon), 'preview' => $preview]);
    }
}
