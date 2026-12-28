<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\BusinessApp;
use App\Support\Captcha;
use App\Support\Files;
use App\Support\Marketplace;
use App\Support\Microsite;
use App\Support\PhotoFiles;
use App\Support\PublicBooking;
use App\Support\PublicReviews;
use App\Support\ReviewLinks;
use App\Support\Rls;
use App\Support\TenantJobs;
use App\Support\WorkPhotos;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PublicSiteController extends Controller
{
    private const NOT_FOUND = 'No encontramos esta página. Revisa el enlace.';

    private const PHOTO_CACHE = ['Cache-Control' => 'public, max-age=86400'];

    private const SHORT_CACHE = ['Cache-Control' => 'public, max-age=300'];

    private function published(string $slug): Tenant
    {
        $tenant = PublicBooking::visible($slug);
        abort_unless($tenant instanceof Tenant && Microsite::published($tenant), 404, self::NOT_FOUND);

        return $tenant;
    }

    private function live(string $slug): Tenant
    {
        $tenant = $this->published($slug);
        abort_unless(Microsite::active($tenant), 404, self::NOT_FOUND);

        return $tenant;
    }

    private function viewable(Request $request, string $slug): Tenant
    {
        $tenant = PublicBooking::visible($slug);
        abort_unless($tenant instanceof Tenant && (Microsite::live($tenant) || Microsite::previewing($tenant->id, $request->query('preview'))), 404, self::NOT_FOUND);

        return $tenant;
    }

    public function show(string $slug)
    {
        $tenant = $this->published($slug);

        return response()->json(Microsite::active($tenant)
            ? Microsite::cachedPayload($tenant)
            : ['active' => false, 'canonical_url' => \App\Support\TenantSites::canonical($tenant), 'schema_type' => Marketplace::businessType($tenant)?->slug, 'app' => BusinessApp::offered($tenant) ? BusinessApp::identity($tenant) : null]);
    }

    public function reviews(Request $request, string $slug)
    {
        $values = $request->validate(['cursor' => 'nullable|string|max:200', 'stars' => 'nullable|integer|between:1,5']);

        return response()->json(PublicReviews::page($this->live($slug), $values['cursor'] ?? null, isset($values['stars']) ? (int) $values['stars'] : null));
    }

    public function reviewPhoto(Request $request, string $slug, string $review)
    {
        $path = PublicReviews::photoPath($this->viewable($request, $slug), $review);
        abort_unless($path && Files::disk()->exists($path), 404);

        return Files::serve($path, self::SHORT_CACHE);
    }

    public function askReview(Request $request, string $slug)
    {
        $tenant = $this->live($slug);
        $contact = $request->validate(['contact' => 'required|string|max:120'], ['contact.required' => 'Escribe tu celular o tu correo.'])['contact'];

        if (!filter_var(trim($contact), FILTER_VALIDATE_EMAIL) && strlen(PublicBooking::digits($contact)) < 6) {
            throw ValidationException::withMessages(['contact' => 'Escribe un celular o un correo válido.']);
        }

        Captcha::assert($request, 'booking');
        TenantJobs::afterResponse(function () use ($tenant, $contact) {
            try {
                ReviewLinks::send($tenant, $contact);
            } catch (\Throwable $e) {
                report($e);
            }
        }, $tenant->id);

        return response()->json(['message' => ReviewLinks::ANSWER], 202);
    }

    public function photo(Request $request, string $slug, string $photo)
    {
        $tenant = $this->viewable($request, $slug);
        $found = collect(Marketplace::shownPhotos($tenant))->firstWhere('id', $photo);
        abort_unless($found !== null, 404);

        if (!str_ends_with($found['path'], '.webp')) {
            Marketplace::cleanPhotos($tenant);
            $found = collect(Marketplace::shownPhotos($tenant))->firstWhere('id', $photo);
        }

        return Files::serve(PhotoFiles::sized($found['path'], (string) $request->query('size')), self::PHOTO_CACHE);
    }

    public function teamPhoto(Request $request, string $slug, string $professional)
    {
        $path = Microsite::teamPhoto($this->viewable($request, $slug), $professional);
        abort_unless($path !== null, 404);

        return Files::serve($path, self::SHORT_CACHE);
    }

    public function work(Request $request, string $photo, string $side)
    {
        $path = WorkPhotos::publicPath($photo, $side, is_string($request->query('preview')) ? $request->query('preview') : null);
        abort_unless($path && Files::disk()->exists($path), 404);

        return Files::serve(PhotoFiles::sized($path, (string) $request->query('size')), self::SHORT_CACHE);
    }

    public function app(string $slug)
    {
        $tenant = PublicBooking::tenant($slug);
        abort_unless($tenant instanceof Tenant && BusinessApp::offered($tenant), 404, self::NOT_FOUND);

        return response()->json(BusinessApp::identity($tenant));
    }

    public function appIcon(string $slug)
    {
        $tenant = PublicBooking::tenant($slug);
        abort_unless($tenant instanceof Tenant && $tenant->hasModule(BusinessApp::MODULE), 404);
        $path = BusinessApp::iconPath($tenant);
        abort_unless($path !== null, 404);

        return Files::serve($path, self::SHORT_CACHE);
    }

    public function sitemap()
    {
        return response()->json(Rls::bypass(fn () => Microsite::sitemap()));
    }
}
