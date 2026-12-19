<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Audit;
use App\Support\Files;
use App\Support\Uploads;
use App\Support\WebPosts;
use App\Support\WebRubros;
use App\Support\WebSite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PlatformRubroPageController extends Controller
{
    private function type(string $slug): array
    {
        $type = collect(WebSite::businessTypes())->firstWhere('slug', $slug);
        abort_unless($type, 404, 'No encontramos ese rubro en el sitio.');

        return $type;
    }

    private function original(array $type): array
    {
        $short = mb_strtolower((string) ($type['short_name'] ?: $type['name']));
        $clients = mb_strtolower((string) ($type['vocabulary']['clients'] ?? '') ?: 'clientes');

        return WebRubros::original($type['slug']) ?? [
            'h1'    => "El sistema para tu {$short} que tus {$clients} van a notar",
            'sub'   => trim((string) $type['description'] . ' Agenda, recordatorios, fichas y caja pensados para cómo trabajas.'),
            'pains' => [], 'feats' => [], 'plan' => null, 'faq' => [],
        ];
    }

    private function row(array $type): array
    {
        $stored = WebRubros::stored($type['slug']);

        return [
            'slug'       => $type['slug'],
            'name'       => $type['name'],
            'group'      => $type['group'],
            'edited'     => WebRubros::edited($type['slug']),
            'has_seo'    => isset($stored['seo_title']) || isset($stored['seo_description']),
            'noindex'    => (bool) ($stored['noindex'] ?? false),
            'has_image'  => isset($stored['image_path']),
            'updated_at' => $stored['updated_at'] ?? null,
        ];
    }

    public function index()
    {
        return response()->json(['items' => collect(WebSite::businessTypes())->map(fn ($type) => $this->row($type))->values()]);
    }

    public function show(string $slug)
    {
        $type = $this->type($slug);
        $stored = WebRubros::stored($slug);

        return response()->json([
            'rubro'        => $this->row($type),
            'values'       => (WebRubros::content($slug) ?? $this->original($type)) + [
                'seo_title'       => $stored['seo_title'] ?? null,
                'seo_description' => $stored['seo_description'] ?? null,
                'canonical'       => $stored['canonical'] ?? null,
                'noindex'         => (bool) ($stored['noindex'] ?? false),
            ],
            'seo_defaults' => WebRubros::seoDefaults($type['short_name'] ?: $type['name'], $type['description'], $type['vocabulary']),
            'image_url'    => WebRubros::imageUrl($slug),
            'plans'        => collect(WebSite::plans())->map(fn ($plan) => ['value' => $plan['slug'], 'label' => $plan['name']])->values(),
        ]);
    }

    public function update(Request $request, string $slug)
    {
        $type = $this->type($slug);
        $values = $request->validate([
            'h1'              => 'required|string|max:120',
            'sub'             => 'required|string|max:400',
            'pains'           => 'present|array|max:6',
            'pains.*.before'  => 'required|string|max:160',
            'pains.*.after'   => 'required|string|max:160',
            'feats'           => 'present|array|max:9',
            'feats.*.title'   => 'required|string|max:80',
            'feats.*.text'    => 'required|string|max:240',
            'plan'            => ['nullable', 'string', Rule::exists('saas_plans', 'slug')],
            'faq'             => 'present|array|max:10',
            'faq.*.q'         => 'required|string|max:200',
            'faq.*.a'         => 'required|string|max:1000',
            'seo_title'       => 'nullable|string|max:70',
            'seo_description' => 'nullable|string|max:' . WebPosts::SEO_DESCRIPTION_MAX,
            'canonical'       => ['nullable', 'url', 'max:190', 'regex:#^https://#i'],
            'noindex'         => 'boolean',
        ], [
            'h1.required'             => 'Escribe el título de la página.',
            'sub.required'            => 'Escribe la descripción que va debajo del título.',
            'pains.*.before.required' => 'Cada comparación necesita su «Antes».',
            'pains.*.after.required'  => 'Cada comparación necesita su «Ahora».',
            'feats.*.title.required'  => 'Cada beneficio necesita su título.',
            'feats.*.text.required'   => 'Cada beneficio necesita su texto.',
            'faq.*.q.required'        => 'Cada pregunta frecuente necesita su pregunta.',
            'faq.*.a.required'        => 'Cada pregunta frecuente necesita su respuesta.',
            'canonical.url'           => 'Escribe la dirección completa, por ejemplo https://www.tusitio.com/pagina.',
            'canonical.regex'         => 'La dirección oficial debe empezar con https://',
            'seo_title.max'           => 'El título para buscadores no debe pasar de 70 caracteres.',
            'seo_description.max'     => 'La descripción para buscadores no debe pasar de ' . WebPosts::SEO_DESCRIPTION_MAX . ' caracteres.',
        ]);

        $clean = fn ($text) => trim(strip_tags((string) $text));
        $list = fn (array $rows, array $keys) => array_values(array_map(fn ($row) => collect($keys)->mapWithKeys(fn ($key) => [$key => $clean($row[$key])])->all(), $rows));
        $texts = [
            'h1'    => $clean($values['h1']),
            'sub'   => $clean($values['sub']),
            'pains' => $list($values['pains'], ['before', 'after']),
            'feats' => $list($values['feats'], ['title', 'text']),
            'plan'  => $values['plan'] ?? null,
            'faq'   => $list($values['faq'], ['q', 'a']),
        ];
        $before = WebRubros::stored($slug);
        $next = ['image_path' => $before['image_path'] ?? null];

        if ($texts != $this->original($type)) {
            $next += $texts;
        }

        foreach (['seo_title', 'seo_description', 'canonical'] as $key) {
            $next[$key] = $clean($values[$key] ?? '') ?: null;
        }

        $next['noindex'] = (bool) ($values['noindex'] ?? false);
        WebRubros::store($slug, $next);
        $this->log($request, 'web.rubro_updated', $type);

        return $this->show($slug);
    }

    public function restore(Request $request, string $slug)
    {
        $type = $this->type($slug);
        WebRubros::store($slug, array_diff_key(WebRubros::stored($slug), array_flip(WebRubros::TEXT_KEYS), ['updated_at' => true]));
        $this->log($request, 'web.rubro_restored', $type);

        return $this->show($slug);
    }

    public function uploadImage(Request $request, string $slug)
    {
        $type = $this->type($slug);
        $file = $request->validate(['file' => 'required|file|mimes:png,jpg,jpeg,webp|max:3072'], [
            'file.required' => 'Elige la imagen.',
            'file.mimes'    => 'La imagen debe ser PNG, JPG o WEBP.',
            'file.max'      => 'La imagen pesa más de 3 MB. Usa una más liviana.',
        ])['file'];
        $size = @getimagesize($file->getRealPath());
        abort_unless($size, 422, 'Ese archivo no es una imagen válida.');
        abort_if($size[0] < 600 || $size[1] < 300, 422, "La imagen es muy pequeña ({$size[0]}×{$size[1]} px): usa una de al menos 1200×630 px para que se vea nítida al compartirla.");

        $path = $file->storeAs('web-rubros', $slug . '-' . Str::random(6) . '.' . Uploads::extension($file, 'jpg'), Files::name());
        $this->replaceImage($slug, $path);
        $this->log($request, 'web.rubro_updated', $type, ['imagen' => 'nueva']);

        return $this->show($slug);
    }

    public function removeImage(Request $request, string $slug)
    {
        $type = $this->type($slug);
        $this->replaceImage($slug, null);
        $this->log($request, 'web.rubro_updated', $type, ['imagen' => 'quitada']);

        return $this->show($slug);
    }

    private function replaceImage(string $slug, ?string $path): void
    {
        $stored = WebRubros::stored($slug);
        $old = $stored['image_path'] ?? null;
        WebRubros::store($slug, array_merge(array_diff_key($stored, ['updated_at' => true]), ['image_path' => $path]));

        if ($old) {
            Files::disk()->delete($old);
        }
    }

    private function log(Request $request, string $action, array $type, array $after = []): void
    {
        $id = DB::table('business_types')->where('slug', $type['slug'])->value('id');
        Audit::log($request, $action, ['entity_type' => 'business_type', 'entity_id' => $id, 'entity_label' => $type['name']] + ($after ? ['after' => $after] : []));
    }
}
