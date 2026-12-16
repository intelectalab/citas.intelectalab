<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Files;
use App\Support\Marketplace;
use App\Support\MarketplaceCatalog;
use App\Support\MarketplaceReader;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PublicMarketplaceController extends Controller
{
    public const REASONS = [
        'wrong'     => 'Los datos del negocio no son correctos',
        'closed'    => 'El negocio ya no atiende',
        'offensive' => 'Hay algo ofensivo o inapropiado',
        'personal'  => 'Se muestran datos personales',
        'fake'      => 'Una reseña parece falsa',
        'other'     => 'Otro motivo',
    ];

    public function status()
    {
        return response()->json([
            'search_open' => MarketplaceCatalog::searchOpen(),
            'zone'        => Marketplace::ZONE_NAME,
            'reasons'     => collect(self::REASONS)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
        ]);
    }

    public function listing(string $slug)
    {
        $data = MarketplaceCatalog::listing($slug);
        abort_unless($data !== null, 404, 'Este negocio no está en el marketplace.');

        return response()->json($data + ['search_open' => MarketplaceCatalog::searchOpen()], 200, ['Cache-Control' => 'public, max-age=120']);
    }

    public function search(Request $request)
    {
        abort_unless(MarketplaceCatalog::searchOpen(), 404, 'El buscador abre muy pronto.');
        $validated = $request->validate([
            'q'        => 'nullable|string|max:80',
            'group'    => 'nullable|string|max:50|regex:/^[a-z0-9-]+$/',
            'type'     => 'nullable|string|max:50|regex:/^[a-z0-9-]+$/',
            'district' => 'nullable|string|max:100|regex:/^[a-z0-9-]+$/',
            'day'      => 'nullable|integer|between:0,6',
            'lat'      => 'nullable|required_with:lng|numeric|between:-90,90',
            'lng'      => 'nullable|required_with:lat|numeric|between:-180,180',
            'page'     => 'nullable|integer|min:1|max:100',
        ]);

        return response()->json(MarketplaceCatalog::search($validated));
    }

    public function filters()
    {
        abort_unless(MarketplaceCatalog::searchOpen(), 404, 'El buscador abre muy pronto.');

        return response()->json(MarketplaceCatalog::filters(), 200, ['Cache-Control' => 'public, max-age=300']);
    }

    public function sitemap()
    {
        return response()->json(MarketplaceCatalog::sitemap(), 200, ['Cache-Control' => 'public, max-age=600']);
    }

    public function image(string $image)
    {
        $path = MarketplaceCatalog::image($image);
        abort_unless($path !== null, 404);

        return Files::serve($path, ['Cache-Control' => 'public, max-age=86400']);
    }

    public function report(Request $request, string $slug)
    {
        $validated = $request->validate([
            'reason'    => 'required|in:' . implode(',', array_keys(self::REASONS)),
            'detail'    => 'nullable|string|max:1000',
            'review_id' => 'nullable|uuid',
            'website'   => 'nullable|string|max:0',
        ], ['reason.required' => 'Elige el motivo.', 'website.max' => 'No se pudo enviar el reporte.']);

        $found = MarketplaceReader::run(function () use ($slug, $validated) {
            $listing = DB::table('marketplace_listings')->where('slug', $slug)->where('status', 'published')->first(['id', 'tenant_ref', 'name']);

            if (!$listing) {
                return null;
            }

            $review = !empty($validated['review_id'])
                ? DB::table('marketplace_reviews')->where('listing_id', $listing->id)->where('id', $validated['review_id'])->value('survey_ref')
                : null;

            return [$listing, $review];
        });
        abort_unless($found !== null, 404, 'Este negocio no está en el marketplace.');
        [$listing, $review] = $found;

        $fingerprint = hash('sha256', $request->ip() . '|' . $listing->tenant_ref . '|' . ($review ?? '') . '|' . config('app.key'));

        if (!DB::table('marketplace_reports')->where('fingerprint', $fingerprint)->where('status', 'open')->exists()) {
            DB::table('marketplace_reports')->insert([
                'id' => (string) Str::uuid(), 'listing_ref' => $listing->tenant_ref, 'listing_name' => $listing->name, 'review_ref' => $review,
                'origin' => 'public', 'reason' => $validated['reason'], 'detail' => $validated['detail'] ?? null, 'fingerprint' => $fingerprint,
                'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return response()->json(['message' => 'Gracias. El equipo de CitasPro360 lo revisará.'], 201);
    }
}
