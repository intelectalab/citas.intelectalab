<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Tenant;
use App\Support\Audit;
use App\Support\Files;
use App\Support\Marketplace;
use App\Support\MarketplaceCatalog;
use App\Support\PublicBooking;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MarketplaceController extends Controller
{
    use ResolvesTenant;

    public const REPORT_REASONS = [
        'offensive' => 'Insulta o falta el respeto',
        'personal'  => 'Muestra datos personales',
        'unrelated' => 'No habla del servicio',
        'false'     => 'No es cierto o no fue cliente',
        'photo'     => 'La foto no corresponde o no es apropiada',
        'other'     => 'Otro motivo',
    ];

    private function tenant(Request $request, string $permission): Tenant
    {
        return $this->permittedTenant($request, $permission, ['settings', 'activeSubscription.plan']);
    }

    private function payload(Tenant $tenant): array
    {
        $settings = Marketplace::settings($tenant);
        $limits = Marketplace::limits($tenant);
        $listing = DB::table('marketplace_listings')->where('tenant_ref', $tenant->id)->first(['status', 'suspended_reason', 'suspended_at', 'published_at', 'refreshed_at']);
        $page = PublicBooking::page($tenant);

        return [
            'published'    => $settings['published'],
            'accepted_at'  => $settings['accepted_at'],
            'visible'      => $listing !== null && $listing->status === 'published',
            'suspended'    => $listing?->status === 'suspended' ? ['reason' => $listing->suspended_reason, 'at' => Carbon::parse($listing->suspended_at)->toIso8601String()] : null,
            'refreshed_at' => $listing?->refreshed_at ? Carbon::parse($listing->refreshed_at)->toIso8601String() : null,
            'url'          => Marketplace::url($tenant),
            'booking_url'  => PublicBooking::url($tenant),
            'slug'         => $tenant->slug,
            'description'  => $settings['description'],
            'page_description' => $page['description'],
            'title'        => $page['title'],
            'cover_url'    => $page['cover_url'],
            'show_phone'   => $settings['show_phone'],
            'photos'       => array_map(fn ($p, $i) => ['id' => $p['id'], 'url' => '/marketplace/photos/' . $p['id'], 'shown' => $i < $limits['photos']], $settings['photos'], array_keys($settings['photos'])),
            'limits'       => $limits,
            'business_type' => Marketplace::businessType($tenant)?->name,
            'business_group' => Marketplace::businessType($tenant)?->group,
            'branches'     => Branch::where('tenant_id', $tenant->id)->where('status', 'active')->orderByDesc('is_main')->orderBy('name')
                ->get(['id', 'name', 'address', 'district', 'department', 'latitude', 'longitude'])
                ->map(fn (Branch $b) => ['id' => $b->id, 'name' => $b->name, 'address' => $b->address, 'district' => $b->district, 'department' => $b->department, 'latitude' => $b->latitude !== null ? (float) $b->latitude : null, 'longitude' => $b->longitude !== null ? (float) $b->longitude : null])->values(),
            'checklist'    => Marketplace::checklist($tenant),
            'ready'        => Marketplace::ready($tenant),
            'stats'        => Marketplace::stats($tenant),
            'previous'     => Marketplace::stats($tenant, now($tenant->zone())->subMonthNoOverflow()),
            'search_open'  => MarketplaceCatalog::searchOpen(),
            'terms_version' => Marketplace::TERMS_VERSION,
        ];
    }

    public function show(Request $request)
    {
        return response()->json($this->payload($this->tenant($request, 'marketplace.view')));
    }

    public function save(Request $request)
    {
        $tenant = $this->tenant($request, 'marketplace.edit');
        $validated = $request->validate([
            'description' => 'nullable|string|max:600',
            'show_phone'  => 'required|boolean',
        ]);
        $before = Marketplace::settings($tenant);
        Marketplace::save($tenant, $validated);
        Audit::log($request, 'marketplace.saved', ['tenant' => $tenant->id, 'entity_type' => 'tenant_settings', 'entity_id' => $tenant->id, 'entity_label' => 'Ficha del marketplace',
            'before' => ['descripcion' => $before['description'], 'telefono_visible' => $before['show_phone']],
            'after'  => ['descripcion' => $validated['description'] ?? null, 'telefono_visible' => (bool) $validated['show_phone']]]);

        return response()->json($this->payload($tenant) + ['message' => 'Ficha guardada. Se actualiza en el marketplace en unos minutos.']);
    }

    public function publish(Request $request)
    {
        $tenant = $this->tenant($request, 'marketplace.edit');
        $validated = $request->validate([
            'published'    => 'required|boolean',
            'accept_terms' => 'exclude_unless:published,true|accepted',
        ], ['accept_terms.accepted' => 'Para aparecer en el marketplace, acepta las condiciones de publicación.']);

        if ($validated['published'] && !Marketplace::ready($tenant)) {
            $missing = collect(Marketplace::checklist($tenant))->where('required', true)->where('done', false)->pluck('text')->implode('; ');

            throw ValidationException::withMessages(['published' => "Antes de aparecer en el marketplace falta: {$missing}."]);
        }

        Marketplace::publish($tenant, (bool) $validated['published'], $request->user()->id);
        Audit::log($request, $validated['published'] ? 'marketplace.published' : 'marketplace.unpublished', ['tenant' => $tenant->id, 'entity_type' => 'tenant_settings', 'entity_id' => $tenant->id, 'entity_label' => 'Ficha del marketplace', 'after' => ['publicada' => (bool) $validated['published']]]);

        return response()->json($this->payload($tenant->fresh(['settings', 'activeSubscription.plan'])) + [
            'message' => $validated['published'] ? 'Tu negocio ya aparece en el marketplace de CitasPro360.' : 'Tu negocio dejó de aparecer en el marketplace. Las reseñas se guardan por si vuelves.',
        ]);
    }

    public function uploadPhoto(Request $request)
    {
        $tenant = $this->tenant($request, 'marketplace.edit');
        $validated = $request->validate(['photo' => 'required|' . \App\Support\PhotoFiles::RULE], \App\Support\PhotoFiles::messages('photo'));
        $limit = Marketplace::limits($tenant)['photos'];

        if (count(Marketplace::settings($tenant)['photos']) >= $limit) {
            throw ValidationException::withMessages(['photo' => "Tu plan permite {$limit} fotos en la ficha. Quita una para subir otra o mejora tu plan."]);
        }

        Marketplace::addPhoto($tenant, $validated['photo']);
        Audit::log($request, 'marketplace.photo_added', ['tenant' => $tenant->id, 'entity_type' => 'tenant_settings', 'entity_id' => $tenant->id, 'entity_label' => 'Fotos del marketplace']);

        return response()->json($this->payload($tenant) + ['message' => 'Foto agregada.'], 201);
    }

    public function photo(Request $request, string $photo)
    {
        $tenant = $this->tenant($request, 'marketplace.view');
        $path = Marketplace::photoPath($tenant, $photo);
        abort_unless($path !== null, 404);

        return Files::serve($path, ['Cache-Control' => 'private, max-age=300']);
    }

    public function removePhoto(Request $request, string $photo)
    {
        $tenant = $this->tenant($request, 'marketplace.edit');
        abort_unless(Marketplace::removePhoto($tenant, $photo), 404);
        Audit::log($request, 'marketplace.photo_removed', ['tenant' => $tenant->id, 'entity_type' => 'tenant_settings', 'entity_id' => $tenant->id, 'entity_label' => 'Fotos del marketplace']);

        return response()->json($this->payload($tenant) + ['message' => 'Foto quitada.']);
    }

    public function orderPhotos(Request $request)
    {
        $tenant = $this->tenant($request, 'marketplace.edit');
        $validated = $request->validate(['ids' => 'required|array|max:50', 'ids.*' => 'uuid']);
        Marketplace::orderPhotos($tenant, $validated['ids']);

        return response()->json($this->payload($tenant) + ['message' => 'Orden guardado.']);
    }

    public function location(Request $request, string $branch)
    {
        $tenant = $this->tenant($request, 'marketplace.edit');
        $row = Branch::where('tenant_id', $tenant->id)->findOrFail($branch);
        $validated = $request->validate([
            'latitude'  => 'nullable|required_with:longitude|numeric|between:-90,90',
            'longitude' => 'nullable|required_with:latitude|numeric|between:-180,180',
        ]);
        $before = ['latitud' => $row->latitude, 'longitud' => $row->longitude];
        $row->forceFill(['latitude' => $validated['latitude'] ?? null, 'longitude' => $validated['longitude'] ?? null])->save();
        Audit::log($request, 'marketplace.location', ['tenant' => $tenant->id, 'entity_type' => 'branch', 'entity_id' => $row->id, 'entity_label' => $row->name, 'before' => $before, 'after' => ['latitud' => $row->latitude, 'longitud' => $row->longitude]]);

        return response()->json($this->payload($tenant) + ['message' => $row->latitude !== null ? "Ubicación de {$row->name} guardada." : "Ubicación de {$row->name} quitada."]);
    }

    private function ownProfessional(Request $request): ?string
    {
        $user = $request->user();

        if (!$user instanceof \App\Models\User || $user->isTenantAdmin() || !$user->roles()->where('slug', 'professional')->exists()) {
            return null;
        }

        return \App\Models\Professional::where('tenant_id', $user->tenant_id)->where('user_id', $user->id)->value('id') ?? '00000000-0000-0000-0000-000000000000';
    }

    public function reviews(Request $request)
    {
        $tenant = $this->tenant($request, 'marketplace.view');
        $listing = DB::table('marketplace_listings')->where('tenant_ref', $tenant->id)->first(['id', 'rating_avg', 'rating_count']);
        $live = \App\Support\Microsite::live($tenant);
        $summary = $live ? \App\Support\PublicReviews::summary($tenant) : null;
        $public = $live || $listing ? \App\Support\PublicReviews::visible($tenant)->pluck('s.id')->flip() : collect();
        $reported = DB::table('marketplace_reports')->where('listing_ref', $tenant->id)->where('origin', 'business')->where('status', 'open')->whereNotNull('review_ref')->pluck('review_ref')->flip();

        $rows = DB::table('surveys as s')->join('customers as c', 'c.id', '=', 's.customer_id')->leftJoin('services as v', 'v.id', '=', 's.service_id')
            ->where('s.tenant_id', $tenant->id)->where('s.status', 'answered')->where('s.publish_consent', true)->whereNotNull('s.comment')
            ->when($this->ownProfessional($request), fn ($q, $own) => $q->where('s.professional_id', $own))
            ->orderByDesc('s.answered_at')->limit(100)
            ->get(['s.id', 's.score', 's.comment', 's.reply', 's.replied_at', 's.answered_at', 's.photo_path', 's.platform_hidden_at', 's.platform_hidden_reason', 's.platform_photo_hidden_at', 'c.first_name', 'c.last_name', 'v.name as service']);

        return response()->json([
            'rating'  => $summary ? $summary['average'] : ($listing?->rating_avg !== null ? round((float) $listing->rating_avg, 1) : null),
            'count'   => $summary ? $summary['comments'] : (int) ($listing->rating_count ?? 0),
            'reasons' => collect(self::REPORT_REASONS)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
            'items'   => $rows->map(fn ($r) => [
                'id'          => $r->id,
                'author'      => \App\Support\Surveys::shortName($r->first_name, $r->last_name),
                'stars'       => max(1, min(5, (int) round((int) $r->score / 2))),
                'comment'     => $r->comment,
                'service'     => $r->service,
                'reviewed_at' => Carbon::parse($r->answered_at)->toIso8601String(),
                'reply'       => $r->reply,
                'replied_at'  => $r->replied_at ? Carbon::parse($r->replied_at)->toIso8601String() : null,
                'shown'       => isset($public[$r->id]),
                'hidden'      => $r->platform_hidden_at !== null ? ['reason' => $r->platform_hidden_reason] : null,
                'reported'    => isset($reported[$r->id]),
                'photo'       => $r->photo_path ? "/marketplace/reviews/{$r->id}/photo" : null,
                'photo_hidden' => $r->photo_path && $r->platform_photo_hidden_at !== null,
            ])->values(),
        ]);
    }

    public function reviewPhoto(Request $request, string $survey)
    {
        $tenant = $this->tenant($request, 'marketplace.view');
        $row = $this->survey($tenant, $survey);
        $own = $this->ownProfessional($request);
        abort_if($own !== null && $row->professional_id !== $own, 404, 'No encontramos esa reseña.');
        abort_unless((bool) $row->photo_path && (bool) $row->publish_consent && \App\Support\Files::disk()->exists($row->photo_path), 404, 'Esta reseña no tiene foto.');

        return \App\Support\Files::serve($row->photo_path, ['Cache-Control' => 'private, max-age=3600']);
    }

    private function survey(Tenant $tenant, string $survey): object
    {
        $row = DB::table('surveys')->where('tenant_id', $tenant->id)->where('id', $survey)->first();
        abort_unless($row && $row->status === 'answered', 404, 'No encontramos esa reseña.');

        return $row;
    }

    public function reply(Request $request, string $survey)
    {
        $tenant = $this->tenant($request, 'marketplace.reply');
        $row = $this->survey($tenant, $survey);
        $validated = $request->validate(['reply' => 'nullable|string|max:600']);
        $reply = trim((string) ($validated['reply'] ?? '')) ?: null;
        DB::table('surveys')->where('id', $row->id)->update(['reply' => $reply, 'replied_at' => $reply ? now() : null, 'replied_by' => $reply ? $request->user()->id : null, 'updated_at' => now()]);
        Audit::log($request, 'review.replied', ['tenant' => $tenant->id, 'entity_type' => 'survey', 'entity_id' => $row->id, 'entity_label' => 'Reseña del marketplace', 'before' => ['respuesta' => $row->reply], 'after' => ['respuesta' => $reply]]);
        Marketplace::queue($tenant->id);

        return response()->json(['message' => $reply ? 'Respuesta guardada. Se verá en tu ficha en unos minutos.' : 'Respuesta quitada.']);
    }

    public function report(Request $request, string $survey)
    {
        $tenant = $this->tenant($request, 'marketplace.reply');
        $row = $this->survey($tenant, $survey);
        $validated = $request->validate([
            'reason' => 'required|in:' . implode(',', array_keys(self::REPORT_REASONS)),
            'detail' => 'nullable|string|max:1000',
        ], ['reason.required' => 'Elige el motivo.']);

        $exists = DB::table('marketplace_reports')->where('listing_ref', $tenant->id)->where('review_ref', $row->id)->where('origin', 'business')->where('status', 'open')->exists();

        if (!$exists) {
            DB::table('marketplace_reports')->insert([
                'id' => (string) \Illuminate\Support\Str::uuid(), 'listing_ref' => $tenant->id, 'listing_name' => mb_substr($tenant->name, 0, 160), 'review_ref' => $row->id,
                'origin' => 'business', 'reason' => $validated['reason'], 'detail' => $validated['detail'] ?? null, 'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        Audit::log($request, 'review.reported', ['tenant' => $tenant->id, 'entity_type' => 'survey', 'entity_id' => $row->id, 'entity_label' => 'Reseña del marketplace', 'after' => ['motivo' => self::REPORT_REASONS[$validated['reason']]]]);

        return response()->json(['message' => 'Reporte enviado. El equipo de CitasPro360 lo revisará y te avisará.'], 201);
    }
}
