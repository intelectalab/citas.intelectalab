<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\Audit;
use App\Support\BlogPosts;
use App\Support\Files;
use App\Support\RichText;
use App\Support\Uploads;
use App\Support\WebPosts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class BlogController extends Controller
{
    private function tenant(Request $request): Tenant
    {
        $tenant = $request->user()->tenant;
        abort_unless($tenant instanceof Tenant, 403);

        return $tenant;
    }

    private function row(object $post, Tenant $tenant): array
    {
        return BlogPosts::present($post, $tenant, true) + [
            'seo_warnings' => WebPosts::seoWarnings($post, false),
            'public_url'   => BlogPosts::publicUrl($tenant, $post->slug),
        ];
    }

    private function find(Request $request, string $post): object
    {
        $row = DB::table('blog_posts')->where('tenant_id', $this->tenant($request)->id)->where('id', $post)->first();
        abort_if($row === null, 404, 'No encontramos ese artículo.');

        return $row;
    }

    public function index(Request $request)
    {
        $tenant = $this->tenant($request);

        if (!BlogPosts::ready()) {
            return response()->json(['ready' => false, 'message' => BlogPosts::NOT_READY, 'items' => [], 'blog_url' => BlogPosts::publicUrl($tenant)]);
        }

        return response()->json([
            'ready'    => true,
            'items'    => DB::table('blog_posts')->where('tenant_id', $tenant->id)->orderByDesc('updated_at')->get()->map(fn ($post) => $this->row($post, $tenant))->values(),
            'blog_url' => BlogPosts::publicUrl($tenant),
        ]);
    }

    private function values(Request $request, ?string $id = null): array
    {
        $tenant = $this->tenant($request);
        $request->merge(['slug' => WebPosts::slug((string) ($request->filled('slug') ? $request->input('slug') : $request->input('title')))]);

        $values = $request->validate([
            'title'           => 'required|string|min:5|max:160',
            'slug'            => ['required', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/', 'max:80', Rule::unique('blog_posts', 'slug')->where('tenant_id', $tenant->id)->ignore($id)],
            'excerpt'         => 'nullable|string|max:300',
            'body'            => 'required|string|max:200000',
            'seo_title'       => 'nullable|string|max:120',
            'seo_description' => 'nullable|string|max:300',
            'author'          => 'nullable|string|max:150',
            'keyword'         => 'nullable|string|max:80',
            'status'          => 'required|in:draft,published',
        ], [
            'title.required' => 'Escribe el título del artículo.',
            'title.min'      => 'El título debe tener al menos 5 letras.',
            'body.required'  => 'Escribe el contenido del artículo.',
            'slug.unique'    => 'Ya tienes un artículo con esa dirección. Cámbiala un poco.',
            'slug.regex'     => 'La dirección lleva solo letras sin tildes, números y guiones.',
        ]);

        $values['body'] = RichText::cleanForSite($values['body']);
        $values['keyword'] = trim((string) ($values['keyword'] ?? '')) !== '' ? mb_strtolower(trim($values['keyword'])) : null;

        return $values;
    }

    public function store(Request $request)
    {
        abort_unless(BlogPosts::ready(), 503, BlogPosts::NOT_READY);
        $tenant = $this->tenant($request);
        $values = $this->values($request);
        $id = (string) Str::uuid();
        DB::table('blog_posts')->insert($values + [
            'id' => $id, 'tenant_id' => $tenant->id, 'published_at' => $values['status'] === 'published' ? now() : null,
            'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        Audit::log($request, $values['status'] === 'published' ? 'blog.post_published' : 'blog.post_created', ['entity_type' => 'blog_post', 'entity_id' => $id, 'entity_label' => $values['title']]);

        return response()->json(['item' => $this->row($this->find($request, $id), $tenant)], 201);
    }

    public function update(Request $request, string $post)
    {
        abort_unless(BlogPosts::ready(), 503, BlogPosts::NOT_READY);
        $tenant = $this->tenant($request);
        $before = $this->find($request, $post);
        $values = $this->values($request, $post);
        $values['published_at'] = $values['status'] === 'published' ? ($before->published_at ?? now()) : $before->published_at;
        DB::table('blog_posts')->where('id', $post)->update($values + ['updated_at' => now()]);

        $action = $before->status !== $values['status'] ? ($values['status'] === 'published' ? 'blog.post_published' : 'blog.post_unpublished') : 'blog.post_updated';
        Audit::log($request, $action, ['entity_type' => 'blog_post', 'entity_id' => $post, 'entity_label' => $values['title']]);

        return response()->json(['item' => $this->row($this->find($request, $post), $tenant)]);
    }

    public function destroy(Request $request, string $post)
    {
        abort_unless(BlogPosts::ready(), 503, BlogPosts::NOT_READY);
        $row = $this->find($request, $post);

        if ($row->cover_path) {
            Files::disk()->delete($row->cover_path);
        }

        DB::table('blog_posts')->where('id', $post)->delete();
        Audit::log($request, 'blog.post_deleted', ['entity_type' => 'blog_post', 'entity_id' => $post, 'entity_label' => $row->title]);

        return response()->noContent();
    }

    public function uploadCover(Request $request, string $post)
    {
        abort_unless(BlogPosts::ready(), 503, BlogPosts::NOT_READY);
        $tenant = $this->tenant($request);
        $row = $this->find($request, $post);
        $file = $request->validate(['file' => 'required|file|mimes:png,jpg,jpeg,webp|max:3072'], [
            'file.required' => 'Elige la imagen.',
            'file.mimes'    => 'La portada debe ser PNG, JPG o WEBP.',
            'file.max'      => 'La portada pesa más de 3 MB. Usa una más liviana.',
        ])['file'];
        $size = @getimagesize($file->getRealPath());
        abort_unless($size, 422, 'Ese archivo no es una imagen válida.');
        abort_if($size[0] < 600 || $size[1] < 300, 422, "La portada es muy pequeña ({$size[0]}×{$size[1]} px): usa una de al menos 1200×630 px para que se vea nítida al compartirla.");

        if ($row->cover_path) {
            Files::disk()->delete($row->cover_path);
        }

        $path = $file->storeAs('blog-posts/' . $tenant->id, $post . '-' . Str::random(6) . '.' . Uploads::extension($file, 'jpg'), Files::name());
        DB::table('blog_posts')->where('id', $post)->update(['cover_path' => $path, 'updated_at' => now()]);
        Audit::log($request, 'blog.post_updated', ['entity_type' => 'blog_post', 'entity_id' => $post, 'entity_label' => $row->title, 'after' => ['portada' => 'nueva']]);

        return response()->json(['item' => $this->row($this->find($request, $post), $tenant)]);
    }

    public function removeCover(Request $request, string $post)
    {
        abort_unless(BlogPosts::ready(), 503, BlogPosts::NOT_READY);
        $row = $this->find($request, $post);

        if ($row->cover_path) {
            Files::disk()->delete($row->cover_path);
        }

        DB::table('blog_posts')->where('id', $post)->update(['cover_path' => null, 'updated_at' => now()]);

        return response()->json(['item' => $this->row($this->find($request, $post), $this->tenant($request))]);
    }

    public function uploadImage(Request $request)
    {
        [$rules, $messages] = BlogPosts::imageRules();

        return response()->json(['url' => BlogPosts::storeImage($request->validate($rules, $messages)['file'])], 201);
    }

    public function image(string $file)
    {
        abort_unless(preg_match('/^[a-f0-9-]{36}\.(jpg|png|webp)$/', $file), 404);
        $path = 'blog-images/' . $file;
        abort_unless(Files::disk()->exists($path), 404);

        return Files::serve($path, ['Cache-Control' => 'public, max-age=31536000, immutable']);
    }

    public function publicIndex(string $slug)
    {
        $tenant = \App\Support\PublicBooking::tenant($slug);
        abort_unless($tenant && BlogPosts::enabled($tenant), 404, 'No encontramos este blog. Revisa el enlace.');
        $brand = \App\Support\Branding::present($tenant);

        return response()->json([
            'company' => $this->company($tenant, $brand),
            'items'   => BlogPosts::published($tenant),
        ]);
    }

    public function publicShow(string $slug, string $post)
    {
        $tenant = \App\Support\PublicBooking::tenant($slug);
        abort_unless($tenant && BlogPosts::enabled($tenant), 404, 'No encontramos este blog. Revisa el enlace.');
        $row = \App\Support\Rls::asTenant($tenant->id, fn () => DB::table('blog_posts')->where('tenant_id', $tenant->id)->where('slug', $post)->where('status', 'published')->where('published_at', '<=', now())->first());
        abort_unless($row, 404, 'No encontramos ese artículo.');
        $brand = \App\Support\Branding::present($tenant);

        return response()->json([
            'company' => $this->company($tenant, $brand),
            'post'    => BlogPosts::present($row, $tenant, true),
            'related' => collect(BlogPosts::published($tenant, 4))->where('slug', '!=', $post)->take(3)->values(),
        ]);
    }

    public function publicView(string $slug, string $post)
    {
        $tenant = \App\Support\PublicBooking::tenant($slug);

        if ($tenant && BlogPosts::enabled($tenant)) {
            \App\Support\Rls::asTenant($tenant->id, fn () => DB::table('blog_posts')->where('tenant_id', $tenant->id)->where('slug', $post)->where('status', 'published')->increment('views'));
        }

        return response()->noContent();
    }

    public function publicCover(string $slug, string $post)
    {
        $tenant = \App\Support\PublicBooking::tenant($slug);
        abort_unless($tenant && BlogPosts::enabled($tenant) && Str::isUuid($post), 404);
        $path = \App\Support\Rls::asTenant($tenant->id, fn () => DB::table('blog_posts')->where('tenant_id', $tenant->id)->where('id', $post)->value('cover_path'));
        abort_unless($path && Files::disk()->exists($path), 404);

        return Files::serve($path, ['Cache-Control' => 'public, max-age=86400']);
    }

    private function company(Tenant $tenant, array $brand): array
    {
        return [
            'name'        => $tenant->name,
            'slug'        => $tenant->slug,
            'brand'       => ['primary' => $brand['primary'], 'accent' => $brand['accent'], 'logo' => $brand['logo_url']],
            'initials'    => \App\Support\PublicHours::initials($tenant->name),
            'booking_open' => \App\Support\PublicBooking::open($tenant),
        ];
    }
}
