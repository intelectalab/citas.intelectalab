<?php

namespace App\Support;

use App\Models\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class BlogPosts
{
    public const NOT_READY = 'Falta actualizar la base de datos para usar el blog. Pide que se ejecute la actualización (php artisan migrate).';

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('blog_posts');
    }

    public static function enabled(Tenant $tenant): bool
    {
        return self::ready() && $tenant->hasModule('blog');
    }

    public static function coverUrl(object $post, Tenant $tenant): ?string
    {
        return $post->cover_path ? url("/api/public/booking/{$tenant->slug}/blog-covers/{$post->id}") . '?v=' . substr(md5((string) $post->updated_at), 0, 8) : null;
    }

    public static function publicUrl(Tenant $tenant, ?string $slug = null): string
    {
        return rtrim((string) config('app.frontend_url'), '/') . '/reservar/' . $tenant->slug . '/blog' . ($slug ? '/' . $slug : '');
    }

    public static function present(object $post, Tenant $tenant, bool $withBody = false): array
    {
        return [
            'id'              => $post->id,
            'slug'            => $post->slug,
            'title'           => $post->title,
            'excerpt'         => $post->excerpt,
            'seo_title'       => $post->seo_title,
            'seo_description' => $post->seo_description,
            'cover_url'       => self::coverUrl($post, $tenant),
            'status'          => $post->status,
            'published_at'    => $post->published_at,
            'updated_at'      => $post->updated_at,
            'author'          => $post->author,
            'keyword'         => $post->keyword,
            'views'           => (int) $post->views,
            'reading_minutes' => max(1, (int) ceil(str_word_count(Str::ascii(RichText::toText($post->body))) / 200)),
            'body'            => $withBody ? RichText::cleanForSite((string) $post->body) : null,
        ];
    }

    public static function published(Tenant $tenant, int $limit = 60): array
    {
        if (!self::enabled($tenant)) {
            return [];
        }

        return Rls::asTenant($tenant->id, fn () => DB::table('blog_posts')->where('tenant_id', $tenant->id)->where('status', 'published')->where('published_at', '<=', now())
            ->orderByDesc('published_at')->limit($limit)->get()
            ->map(fn ($post) => self::present($post, $tenant))->values()->all());
    }

    public static function hasPublished(Tenant $tenant): bool
    {
        return self::enabled($tenant) && Rls::asTenant($tenant->id, fn () => DB::table('blog_posts')->where('tenant_id', $tenant->id)->where('status', 'published')->where('published_at', '<=', now())->exists());
    }

    public static function storeImage(UploadedFile $file): string
    {
        $size = @getimagesize($file->getRealPath());
        abort_unless($size, 422, 'Ese archivo no es una imagen válida.');
        $extension = match ($size[2]) {
            IMAGETYPE_PNG  => 'png',
            IMAGETYPE_WEBP => 'webp',
            default        => 'jpg',
        };
        $name = Str::uuid() . '.' . $extension;
        $file->storeAs('blog-images', $name, Files::name());

        return url('/api/blog-images/' . $name);
    }

    public static function imageRules(): array
    {
        return [
            ['file' => 'required|file|mimes:png,jpg,jpeg,webp|max:3072'],
            [
                'file.required' => 'Elige la imagen.',
                'file.mimes'    => 'La imagen debe ser PNG, JPG o WEBP.',
                'file.max'      => 'La imagen pesa más de 3 MB. Usa una más liviana.',
            ],
        ];
    }
}
