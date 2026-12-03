<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Audit;
use App\Support\Cms;
use App\Support\PlatformLook;
use App\Support\WebPosts;
use App\Support\WebRubros;
use App\Support\WebSite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CmsController extends Controller
{
    public function ticket(Request $request)
    {
        abort_unless(Cms::enabled(), 404, 'El gestor de contenidos aún no está configurado en este servidor.');
        $user = $request->user();

        Audit::log($request, 'platform.cms_entered', ['entity_type' => 'user', 'entity_id' => $user->id, 'entity_label' => $user->email]);

        return response()->json(['ticket' => Cms::ticket($user->email, $user->name ?? null), 'url' => '/cms/entrar']);
    }

    public function export(Request $request)
    {
        abort_unless(Cms::enabled() && hash_equals(Cms::secret(), (string) $request->header('X-Cms-Key')), 404);

        $site = WebSite::settings();
        $look = PlatformLook::publicPayload()['look']['landing'] ?? [];
        $text = fn ($value) => is_string($value) && trim($value) !== '' ? trim($value) : null;

        $landing = [
            'tag'             => $text($look['tag'] ?? null),
            'title'           => $text($look['title'] ?? null) ?? 'Tu agenda, tus clientes y tu caja en un solo lugar.',
            'highlight'       => $text($look['highlight'] ?? null),
            'description'     => $text($look['description'] ?? null),
            'primaryButton'   => $text($look['primary_button'] ?? null),
            'secondaryButton' => $text($look['secondary_button'] ?? null),
            'cards'           => array_values(array_map(fn ($card) => ['icon' => $card['icon'] ?? 'calendar', 'title' => $card['title'] ?? '', 'text' => $card['text'] ?? null], array_filter((array) ($look['cards'] ?? []), fn ($card) => is_array($card) && !empty($card['title'])))),
            'heroVideo'       => $text($site['hero_video_url']),
            'rubrosTitle'     => $text($site['rubros_title']),
            'rubrosText'      => $text($site['rubros_text']),
            'plansTitle'      => $text($look['plans_title'] ?? null),
            'plansText'       => $text($look['plans_text'] ?? null),
            'pricingTitle'    => $text($site['pricing_title']),
            'pricingText'     => $text($site['pricing_text']),
            'ctaTitle'        => $text($site['cta_title']),
            'ctaText'         => $text($site['cta_text']),
            'video'           => ['url' => $text($site['video_url']), 'title' => $text($site['video_title']), 'chapters' => array_values((array) $site['video_chapters'])],
            'trustBadges'     => array_values((array) $site['trust_badges']),
            'results'         => array_values((array) $site['results']),
            'testimonials'    => array_values((array) $site['testimonials']),
            'partners'        => ['enabled' => (bool) $site['partners_enabled'], 'title' => $text($site['partners_title']), 'text' => $text($site['partners_text']), 'conditions' => $text($site['partners_conditions'])],
            'faq'             => array_values((array) $site['faq']),
            'meta'            => ['title' => $text($site['seo_title']), 'description' => $text($site['seo_description'])],
        ];

        $rubros = collect(WebSite::businessTypes())
            ->map(fn ($type) => ($content = WebRubros::content($type['slug'])) ? ['rubro' => $type['slug'], 'name' => $type['name']] + $content : null)
            ->filter()->values();

        $posts = WebPosts::ready()
            ? DB::table('web_posts')->orderBy('created_at')->get()->map(fn ($post) => [
                'title'        => $post->title,
                'slug'         => $post->slug,
                'excerpt'      => $post->excerpt,
                'body_html'    => (string) $post->body,
                'cover'        => $post->cover_path ? '/web/posts/' . $post->id . '/cover' : null,
                'rubro'        => $post->business_type,
                'author'       => $post->author,
                'status'       => $post->status,
                'published_at' => $post->published_at,
                'keyword'      => $post->keyword ?? null,
                'views'        => (int) ($post->views ?? 0),
                'meta'         => ['title' => $post->seo_title, 'description' => $post->seo_description],
            ])
            : [];

        return response()->json([
            'landing'       => $landing,
            'landing_image' => !empty($look['image_url']) ? '/platform/files/landing' : null,
            'rubros'        => $rubros,
            'posts'         => $posts,
        ]);
    }
}
