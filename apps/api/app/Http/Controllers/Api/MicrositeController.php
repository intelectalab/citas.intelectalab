<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Models\Service;
use App\Models\Tenant;
use App\Support\Audit;
use App\Support\BusinessApp;
use App\Support\Inactive;
use App\Support\Marketplace;
use App\Support\Microsite;
use App\Support\PhotoFiles;
use App\Support\PublicBooking;
use App\Support\PublicReviews;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MicrositeController extends Controller
{
    use ResolvesTenant;

    private function tenant(Request $request, string $permission): Tenant
    {
        return $this->permittedTenant($request, $permission, ['settings', 'activeSubscription.plan']);
    }

    private function payload(Tenant $tenant): array
    {
        $checklist = Microsite::checklist($tenant);
        $captions = Microsite::captions($tenant);

        return [
            'active'    => Microsite::active($tenant),
            'published' => Microsite::published($tenant),
            'open'      => PublicBooking::open($tenant),
            'url'       => PublicBooking::url($tenant),
            'slug'      => $tenant->slug,
            'site'      => Microsite::config($tenant),
            'info'      => app(PublicBookingController::class)->info($tenant),
            'preview'   => Microsite::previewPayload($tenant),
            'photos'    => array_map(fn ($photo) => ['id' => $photo['id'], 'caption' => $captions[$photo['id']] ?? null], Marketplace::shownPhotos($tenant)),
            'photos_limit' => Marketplace::limits($tenant)['photos'],
            'reviews_count' => PublicReviews::visible($tenant)->count(),
            'works_count' => DB::table('work_photos')->where('tenant_id', $tenant->id)->where('published', true)->count(),
            'services'  => Service::where('tenant_id', $tenant->id)->where('online_booking', true)->orderBy('name')->get()->reject(Inactive::is(...))
                ->map(fn (Service $s) => ['id' => $s->id, 'name' => $s->name])->values(),
            'checklist' => $checklist,
            'progress'  => Microsite::progress($checklist),
            'app'       => ['available' => BusinessApp::available($tenant), 'on' => $tenant->hasModule(BusinessApp::MODULE), 'identity' => BusinessApp::identity($tenant)],
        ];
    }

    public function show(Request $request)
    {
        return response()->json($this->payload($this->tenant($request, 'settings.view')));
    }

    public function save(Request $request)
    {
        $tenant = $this->tenant($request, 'settings.edit');
        $values = $request->validate([
            'about'            => 'sometimes|nullable|string|max:600',
            'offer'            => 'sometimes|array:on,title,text,until,service_id',
            'offer.on'         => 'required_with:offer|boolean',
            'offer.title'      => 'nullable|required_if_accepted:offer.on|string|max:80',
            'offer.text'       => 'nullable|string|max:160',
            'offer.until'      => 'nullable|date_format:Y-m-d',
            'offer.service_id' => ['nullable', 'uuid', Rule::exists('services', 'id')->where('tenant_id', $tenant->id)],
            'sections'         => 'sometimes|array|max:' . count(Microsite::SECTIONS),
            'sections.*'       => 'array:key,on',
            'sections.*.key'   => ['required', 'distinct', Rule::in(Microsite::SECTIONS)],
            'sections.*.on'    => 'required|boolean',
            'faq'              => 'sometimes|array|max:' . Microsite::MAX_FAQ,
            'faq.*'            => 'array:q,a',
            'faq.*.q'          => 'required|string|max:120',
            'faq.*.a'          => 'required|string|max:500',
        ], [
            'about.max'                    => 'Cuenta quiénes son en 600 letras o menos.',
            'offer.title.required_if_accepted' => 'Escribe el título de la oferta.',
            'offer.title.max'              => 'El título de la oferta admite hasta 80 letras.',
            'offer.text.max'               => 'El texto de la oferta admite hasta 160 letras.',
            'offer.until.date_format'      => 'Elige hasta cuándo dura la oferta.',
            'offer.service_id.exists'      => 'Ese servicio ya no existe.',
            'sections.*.key.in'            => 'Esa sección no existe.',
            'faq.max'                      => 'Puedes tener hasta ' . Microsite::MAX_FAQ . ' preguntas.',
            'faq.*.q.required'             => 'Escribe la pregunta.',
            'faq.*.q.max'                  => 'La pregunta admite hasta 120 letras.',
            'faq.*.a.required'             => 'Escribe la respuesta.',
            'faq.*.a.max'                  => 'La respuesta admite hasta 500 letras.',
        ]);
        $unknown = array_diff(array_keys($request->all()), ['about', 'offer', 'sections', 'faq']);
        abort_if($unknown !== [], 422, 'Hay datos que esta página no reconoce.');

        $before = Microsite::config($tenant);
        $after = Microsite::save($tenant, $values);
        $this->audit($request, $tenant, 'Mi micrositio', $this->flat($before), $this->flat($after));

        return response()->json($this->payload($tenant) + ['message' => 'Tu página quedó guardada.']);
    }

    private function flat(array $config): array
    {
        return [
            'quienes_somos' => $config['about'],
            'oferta'        => $config['offer']['on'] ? $config['offer']['title'] : null,
            'secciones'     => implode(', ', array_column(array_filter($config['sections'], fn ($s) => $s['on']), 'key')),
            'preguntas'     => count($config['faq']),
        ];
    }

    private function audit(Request $request, Tenant $tenant, string $label, array $before, array $after): void
    {
        [$b, $a] = Audit::changed($before, $after);
        Audit::log($request, 'settings.changed', ['tenant' => $tenant->id, 'entity_type' => 'tenant_settings', 'entity_id' => $tenant->id, 'entity_label' => $label, 'before' => $b ?: null, 'after' => $a ?: null]);
    }

    public function caption(Request $request, string $photo)
    {
        $tenant = $this->tenant($request, 'marketplace.edit');
        $caption = $request->validate(['caption' => 'present|nullable|string|max:80'], ['caption.max' => 'La descripción admite hasta 80 letras.'])['caption'];
        abort_unless(Marketplace::photoPath($tenant, $photo) !== null, 404, 'Esa foto ya no existe.');
        $before = Microsite::captions($tenant)[$photo] ?? null;
        $after = Microsite::saveCaption($tenant, $photo, $caption);
        $this->audit($request, $tenant, 'Foto del micrositio', ['descripcion' => $before], ['descripcion' => $after]);

        return response()->json(['id' => $photo, 'caption' => $after, 'message' => 'Descripción guardada.']);
    }

    public function app(Request $request)
    {
        $tenant = $this->tenant($request, 'settings.edit');
        $on = (bool) $request->validate(['on' => 'required|boolean'])['on'];
        BusinessApp::offer($tenant, $on);
        Microsite::forget($tenant->id);
        $this->audit($request, $tenant, 'App de tu negocio', ['encendida' => !$on], ['encendida' => $on]);

        return response()->json($this->payload($tenant) + ['message' => $on ? 'Tus clientes ya pueden llevar tu negocio en su celular.' : 'Ya no se ofrece instalar la app. Tu página de reservas sigue funcionando.']);
    }

    public function uploadIcon(Request $request)
    {
        $tenant = $this->tenant($request, 'settings.edit');
        $file = $request->validate(['icon' => 'required|' . PhotoFiles::RULE], PhotoFiles::messages('icon'))['icon'];
        BusinessApp::storeIcon($tenant, $file);

        return response()->json($this->payload($tenant) + ['message' => 'Ícono guardado.']);
    }

    public function removeIcon(Request $request)
    {
        $tenant = $this->tenant($request, 'settings.edit');
        BusinessApp::removeIcon($tenant);

        return response()->json($this->payload($tenant) + ['message' => 'Volviste al ícono original.']);
    }
}
