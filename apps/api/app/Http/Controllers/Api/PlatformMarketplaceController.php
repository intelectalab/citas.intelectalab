<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PlatformSetting;
use App\Support\Files;
use App\Support\Marketplace;
use App\Support\MarketplaceCatalog;
use App\Support\Notifier;
use App\Support\PlatformLog;
use App\Support\Rls;
use App\Support\Surveys;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PlatformMarketplaceController extends Controller
{
    private function log(Request $request, string $action, ?string $tenantId, string $label, array $after = []): void
    {
        PlatformLog::record([
            'tenant_id' => $tenantId, 'actor_user_id' => $request->user()->id, 'actor_type' => 'platform', 'actor_name' => $request->user()->name ?? null,
            'action' => $action, 'entity_type' => 'marketplace', 'entity_id' => $tenantId, 'entity_label' => $label,
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(), 'after_data' => $after,
        ]);
    }

    public function index()
    {
        $reasons = PublicMarketplaceController::REASONS + MarketplaceController::REPORT_REASONS;
        $reports = DB::table('marketplace_reports')->orderByRaw("status = 'open' DESC")->orderByDesc('created_at')->limit(100)->get();
        $reviews = $this->reported($reports->pluck('review_ref')->filter()->unique()->values()->all());

        return response()->json([
            'search_open' => MarketplaceCatalog::searchOpen(),
            'search_closed' => MarketplaceCatalog::searchClosed(),
            'progress'    => MarketplaceCatalog::progress(),
            'listings'    => DB::table('marketplace_listings as l')
                ->leftJoin('marketplace_locations as m', fn ($j) => $j->on('m.listing_id', '=', 'l.id')->where('m.sort', 0))
                ->orderBy('l.name')->get(['l.tenant_ref', 'l.slug', 'l.name', 'l.business_type', 'l.business_group', 'l.rating_avg', 'l.rating_count', 'l.status', 'l.suspended_reason', 'l.featured', 'l.published_at', 'm.district'])
                ->map(fn ($l) => [
                    'tenant_id' => $l->tenant_ref, 'slug' => $l->slug, 'name' => $l->name, 'business_type' => $l->business_type, 'business_group' => $l->business_group,
                    'district' => $l->district, 'rating' => $l->rating_avg !== null ? round((float) $l->rating_avg, 1) : null, 'reviews' => (int) $l->rating_count,
                    'status' => $l->status, 'suspended_reason' => $l->suspended_reason, 'featured' => (bool) $l->featured,
                    'published_at' => $l->published_at ? Carbon::parse($l->published_at)->toIso8601String() : null,
                ])->values(),
            'reports' => $reports->map(fn ($r) => [
                'id' => $r->id, 'tenant_id' => $r->listing_ref, 'listing' => $r->listing_name, 'origin' => $r->origin,
                'reason' => $reasons[$r->reason] ?? $r->reason, 'detail' => $r->detail, 'status' => $r->status, 'resolution' => $r->resolution,
                'created_at' => Carbon::parse($r->created_at)->toIso8601String(),
                'review' => $r->review_ref ? ($reviews[$r->review_ref] ?? null) : null,
            ])->values(),
        ]);
    }

    private function reported(array $surveys): array
    {
        $listed = DB::table('marketplace_reviews')->whereIn('survey_ref', $surveys)->pluck('id', 'survey_ref');

        return Rls::bypass(fn () => DB::table('surveys as s')->join('customers as c', 'c.id', '=', 's.customer_id')->whereIn('s.id', $surveys)->whereNotNull('s.comment')->whereNotNull('s.score')
            ->get(['s.id', 's.score', 's.comment', 's.reply', 's.photo_path', 's.platform_hidden_at', 's.platform_photo_hidden_at', 'c.first_name', 'c.last_name']))
            ->mapWithKeys(fn ($row) => [$row->id => [
                'id' => $listed[$row->id] ?? $row->id, 'author' => Surveys::shortName($row->first_name, $row->last_name), 'stars' => max(1, min(5, (int) round((int) $row->score / 2))),
                'comment' => $row->comment, 'reply' => $row->reply, 'hidden' => $row->platform_hidden_at !== null,
                'photo' => $row->photo_path ? '/admin/marketplace/reviews/' . ($listed[$row->id] ?? $row->id) . '/photo' : null,
                'photo_hidden' => $row->platform_photo_hidden_at !== null,
            ]])->all();
    }

    private function survey(string $review): object
    {
        $ref = DB::table('marketplace_reviews')->where('id', $review)->value('survey_ref') ?? $review;
        $row = Rls::bypass(fn () => DB::table('surveys as s')->join('tenants as t', 't.id', '=', 's.tenant_id')->where('s.id', $ref)->where('s.status', 'answered')->first(['s.id', 's.tenant_id', 's.photo_path', 't.name']));
        abort_unless($row !== null, 404);

        return $row;
    }

    private function mark(object $row, array $values): void
    {
        Rls::asTenant($row->tenant_id, fn () => DB::table('surveys')->where('id', $row->id)->update($values + ['updated_at' => now()]));
        Marketplace::project($row->tenant_id);
        \App\Support\Microsite::forget($row->tenant_id);
    }

    public function search(Request $request)
    {
        $validated = $request->validate(['open' => 'required|boolean']);
        $current = PlatformSetting::value('marketplace') ?? [];
        PlatformSetting::put(['marketplace' => array_merge($current, ['search_open' => (bool) $validated['open'], 'search_changed_at' => now()->toIso8601String()])]);
        $this->log($request, $validated['open'] ? 'marketplace.search_opened' : 'marketplace.search_closed', null, 'Buscador del marketplace', ['abierto' => (bool) $validated['open']]);

        $open = MarketplaceCatalog::searchOpen();
        $message = !$validated['open'] ? 'El buscador quedó cerrado. Las fichas siguen publicadas.'
            : ($open ? 'El buscador quedó abierto al público.' : 'El buscador se abrirá solo al llegar a ' . \App\Support\Marketplace::openListings() . ' negocios publicados en ' . \App\Support\Marketplace::ZONE_NAME . '.');

        return response()->json(['search_open' => $open, 'search_closed' => MarketplaceCatalog::searchClosed(), 'message' => $message]);
    }

    public function suspend(Request $request, string $tenant)
    {
        $validated = $request->validate([
            'suspended' => 'required|boolean',
            'reason'    => 'exclude_unless:suspended,true|required|string|max:500',
        ], ['reason.required' => 'Escribe el motivo: se le muestra al negocio.']);
        $listing = DB::table('marketplace_listings')->where('tenant_ref', $tenant)->first();
        abort_unless($listing !== null, 404, 'Ese negocio no tiene ficha en el marketplace.');

        DB::table('marketplace_listings')->where('id', $listing->id)->update($validated['suspended']
            ? ['status' => 'suspended', 'suspended_reason' => $validated['reason'], 'suspended_at' => now(), 'updated_at' => now()]
            : ['status' => 'published', 'suspended_reason' => null, 'suspended_at' => null, 'updated_at' => now()]);

        if (!$validated['suspended']) {
            Marketplace::project($tenant);
        }

        Rls::asTenant($tenant, function () use ($tenant, $validated) {
            foreach (Notifier::adminIds($tenant) as $id) {
                Notifier::send($tenant, $id, 'marketplace.suspended', $validated['suspended'] ? 'Tu ficha del marketplace fue suspendida' : 'Tu ficha del marketplace volvió a publicarse',
                    $validated['suspended'] ? 'Motivo: ' . $validated['reason'] : 'Ya aparece de nuevo para el público.', '/marketplace', 'marketplace', $tenant);
            }
        });
        $this->log($request, $validated['suspended'] ? 'marketplace.suspended' : 'marketplace.restored', $tenant, $listing->name, ['motivo' => $validated['reason'] ?? null]);

        return response()->json(['message' => $validated['suspended'] ? "Ficha de {$listing->name} suspendida." : "Ficha de {$listing->name} publicada de nuevo."]);
    }

    public function hideReview(Request $request, string $review)
    {
        $validated = $request->validate([
            'hidden' => 'required|boolean',
            'reason' => 'exclude_unless:hidden,true|required|string|max:300',
        ], ['reason.required' => 'Escribe el motivo.']);
        $row = $this->survey($review);
        $this->mark($row, $validated['hidden']
            ? ['platform_hidden_at' => now(), 'platform_hidden_reason' => $validated['reason']]
            : ['platform_hidden_at' => null, 'platform_hidden_reason' => null]);
        $this->log($request, $validated['hidden'] ? 'marketplace.review_hidden' : 'marketplace.review_shown', $row->tenant_id, 'Reseña de ' . $row->name, ['motivo' => $validated['reason'] ?? null]);

        return response()->json(['message' => $validated['hidden'] ? 'Reseña oculta.' : 'Reseña visible de nuevo.']);
    }

    public function photo(string $review)
    {
        $path = $this->survey($review)->photo_path;
        abort_unless($path && Files::disk()->exists($path), 404, 'Esta reseña no tiene foto.');

        return Files::serve($path, ['Cache-Control' => 'private, no-store']);
    }

    public function hidePhoto(Request $request, string $review)
    {
        $validated = $request->validate([
            'hidden' => 'required|boolean',
            'reason' => 'exclude_unless:hidden,true|required|string|max:300',
        ], ['reason.required' => 'Escribe el motivo.']);
        $row = $this->survey($review);
        $this->mark($row, $validated['hidden']
            ? ['platform_photo_hidden_at' => now(), 'platform_photo_hidden_reason' => $validated['reason']]
            : ['platform_photo_hidden_at' => null, 'platform_photo_hidden_reason' => null]);
        $this->log($request, $validated['hidden'] ? 'marketplace.review_photo_hidden' : 'marketplace.review_photo_shown', $row->tenant_id, 'Foto de una reseña de ' . $row->name, ['motivo' => $validated['reason'] ?? null]);

        return response()->json(['message' => $validated['hidden'] ? 'Foto oculta. El comentario sigue visible.' : 'Foto visible de nuevo.']);
    }

    public function resolve(Request $request, string $report)
    {
        $validated = $request->validate([
            'status'     => 'required|in:resolved,dismissed,open',
            'resolution' => 'nullable|string|max:300',
        ]);
        $row = DB::table('marketplace_reports')->where('id', $report)->first();
        abort_unless($row !== null, 404);
        DB::table('marketplace_reports')->where('id', $row->id)->update([
            'status' => $validated['status'], 'resolution' => $validated['resolution'] ?? null,
            'resolved_at' => $validated['status'] === 'open' ? null : now(), 'resolved_by' => $validated['status'] === 'open' ? null : $request->user()->id, 'updated_at' => now(),
        ]);
        $this->log($request, 'marketplace.report_' . $validated['status'], $row->listing_ref, 'Reporte de ' . $row->listing_name, ['resolucion' => $validated['resolution'] ?? null]);

        return response()->json(['message' => 'Reporte actualizado.']);
    }

    public function refresh(Request $request, string $tenant)
    {
        Marketplace::project($tenant);
        $this->log($request, 'marketplace.refreshed', $tenant, 'Ficha del marketplace');

        return response()->json(['message' => 'Ficha copiada de nuevo con los datos actuales del negocio.']);
    }
}
