<?php

namespace App\Http\Controllers\Api;

use App\Models\Customer;
use App\Models\Tenant;
use App\Support\AppointmentFlow;
use App\Support\Backups\Restorer;
use App\Support\Branding;
use App\Support\DemoBusinesses;
use App\Support\Inactive;
use App\Support\OnlineBooking;
use App\Support\PortalLook;
use App\Support\PublicBooking;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class PublicBookingController extends PortalController
{
    protected function tenant(Request $request): Tenant
    {
        $tenant = PublicBooking::visible((string) $request->route('slug'));
        abort_unless($tenant, 404, 'No encontramos esta página de reservas. Revisa el enlace.');
        abort_unless(PublicBooking::open($tenant), 403, PublicBooking::UNAVAILABLE);

        return $tenant;
    }

    public function show(Request $request, string $slug)
    {
        $tenant = PublicBooking::visible($slug);
        abort_unless($tenant, 404, 'No encontramos esta página de reservas. Revisa el enlace.');

        return response()->json($this->info($tenant));
    }

    public function info(Tenant $tenant): array
    {
        $brand = Branding::present($tenant);
        $open = PublicBooking::open($tenant);
        $dependents = $tenant->dependents();
        $policies = $this->policies($tenant);

        $demo = DemoBusinesses::is($tenant);

        return [
            'demo'       => $demo,
            'captcha_site_key' => $demo ? null : \App\Support\Captcha::siteKey('booking'),
            'name'       => $tenant->name,
            'code'       => $tenant->code,
            'open'       => $open,
            'message'    => $open ? null : PublicBooking::UNAVAILABLE,
            'brand'      => ['primary' => $brand['colors']['primary'], 'accent' => $brand['colors']['accent'], 'colors' => Branding::publicColors($tenant), 'logo' => $brand['logo_url']],
            'page'       => PublicBooking::page($tenant),
            'vocabulary' => $tenant->vocabulary(),
            'currency'   => \App\Support\Currency::present(\App\Support\Currency::of($tenant)),
            'currencies' => \App\Support\Currency::catalog(),
            'contact'    => PortalLook::forPortal($tenant)['contact'],
            'privacy'    => PortalLook::privacyHtml($tenant),
            'marketing_text' => \App\Support\Promotions::text($tenant),
            'portal_signup' => !$demo && $tenant->settings?->allow_customer_signup !== false,
            'document_types' => DB::table('type_documents')->where('status', 1)->orderBy('name')->get(['id', 'name', 'value', 'length', 'minimum']),
            'policies'   => array_merge($policies, ['booking_enabled' => $open]),
            'dependents' => ['enabled' => $dependents['enabled'], 'required' => $dependents['required'], 'items' => []],
            'classes'    => $open && \App\Support\ClassSessions::enabled($tenant),
            'reviews'    => \App\Support\Surveys::publicReviews($tenant),
            'blog'       => \App\Support\BlogPosts::hasPublished($tenant),
            'marketplace_url' => \App\Support\Marketplace::publicUrl($tenant),
            'tracking'   => \App\Support\LinkPage::tracking($tenant),
            'business_type' => $tenant->businessType?->name,
            'initials'   => \App\Support\PublicHours::initials($tenant->name),
            'branches'   => \App\Support\PublicHours::branches($tenant),
            'services_online' => $open ? \App\Models\Service::where('tenant_id', $tenant->id)->where('online_booking', true)->where('kind', \App\Models\Service::KIND_INDIVIDUAL)
                ->with('status')->get()->reject(Inactive::is(...))->count() : 0,
        ];
    }

    public function publicDays(Request $request)
    {
        $request->request->remove('ignore_id');
        $request->query->remove('ignore_id');

        return $this->portalDays($request);
    }

    public function cover(string $slug)
    {
        $tenant = PublicBooking::visible($slug);
        abort_unless($tenant && ($path = PublicBooking::cleanCover($tenant)), 404);

        return \App\Support\Files::serve(\App\Support\PhotoFiles::sized($path, (string) request()->query('size')), ['Cache-Control' => 'public, max-age=86400']);
    }

    public function publicCatalog(Request $request)
    {
        return $this->catalog($request);
    }

    public function publicAvailability(Request $request)
    {
        $request->request->remove('ignore_id');
        $request->query->remove('ignore_id');

        return $this->portalAvailability($request);
    }

    public function publicHold(Request $request)
    {
        $tenant = $this->tenant($request);
        Restorer::assertOpen($tenant->id);

        if (DemoBusinesses::is($tenant)) {
            return DemoBusinesses::rehearse(fn () => $this->placeHold($tenant, null, $this->holdInput($request)));
        }

        return $this->placeHold($tenant, null, $this->holdInput($request));
    }

    public function publicBook(Request $request)
    {
        $tenant = $this->tenant($request);
        Restorer::assertOpen($tenant->id);
        if (!DemoBusinesses::is($tenant)) {
            \App\Support\Captcha::assert($request, 'booking');
        }

        $dependents = $tenant->dependents();

        $validated = $request->validate([
            'service_id'       => 'required|uuid',
            'branch_id'        => 'required|uuid',
            'professional_id'  => 'nullable|uuid',
            'starts_at'        => 'required|date_format:' . self::LOCAL_FORMAT,
            'notes'            => 'nullable|string|max:1000',
            ...PublicBooking::guestRules($tenant),
            'dependent_name'   => ($dependents['enabled'] && $dependents['required'] ? 'required' : 'nullable') . '|string|max:150',
            'dependent_species' => 'nullable|string|max:80',
            'accept_privacy'   => 'accepted',
            'marketing'        => 'nullable|boolean',
            'request_key'      => 'required|uuid',
            'channel'          => 'nullable|string|max:30',
            'website'          => 'nullable|string|max:0',
        ], [
            'accept_privacy.accepted' => 'Para reservar, acepta la política de privacidad.',
            'website.max'             => 'No se pudo completar la reserva.',
            'document_number.regex'   => 'Escribe el documento solo con letras y números.',
            'phone.regex'             => 'Escribe el celular solo con números.',
            ...PublicBooking::GUEST_MESSAGES,
            'dependent_name.required' => 'Indica el nombre de tu ' . mb_strtolower($tenant->vocabulary()['dependent']) . '.',
        ]);

        if (DemoBusinesses::is($tenant)) {
            return DemoBusinesses::rehearse(fn () => $this->reserve($request, $tenant, $validated));
        }

        \App\Support\Channels::remember($validated['channel'] ?? null);
        $cacheKey = \App\Support\TenantKeys::for($tenant->id, 'public-booking', $validated['request_key']);

        if ($previous = Cache::get($cacheKey)) {
            return response()->json($previous['body'], $previous['status']);
        }

        $lock = Cache::lock($cacheKey . ':lock', 20);

        if (!$lock->get()) {
            return response()->json(['message' => 'Estamos registrando tu reserva. Espera unos segundos.', 'code' => 'IN_PROGRESS'], 409);
        }

        try {
            $response = $this->reserve($request, $tenant, $validated);

            if ($response->getStatusCode() < 400) {
                Cache::put($cacheKey, ['status' => $response->getStatusCode(), 'body' => $response->getData(true)], now()->addMinutes(30));
            }

            return $response;
        } finally {
            $lock->release();
        }
    }

    private function reserve(Request $request, Tenant $tenant, array $validated): JsonResponse
    {
        $existing = PublicBooking::findForBooking($tenant, $validated);

        if ($existing) {
            $strikes = OnlineBooking::state($tenant, $existing->id);

            if ($strikes && $strikes['blocked']) {
                return response()->json(['message' => PublicBooking::ASK_BRANCH, 'code' => 'ASK_BRANCH'], 403);
            }
        }

        DB::beginTransaction();

        try {
            $customer = $existing ?? PublicBooking::createCustomer($tenant, $validated);
            $request->setUserResolver(fn () => $customer);

            if ($existing && !$existing->heard_from && ($heard = \App\Support\CustomerSources::clean($tenant, $validated['heard_from'] ?? null))) {
                $existing->forceFill(['heard_from' => $heard])->save();
            }
            $note = $existing ? PublicBooking::differences($existing, $validated) : null;

            if (!$existing || !self::privacyAccepted($customer->id)) {
                self::acceptPrivacy($tenant->id, $customer->id, 'public_booking');
            }

            if (!empty($validated['marketing'])) {
                \App\Support\Promotions::accept($tenant, $customer->id, 'public_booking');
            }

            $response = $this->placeBooking(
                $tenant,
                $customer,
                ['service_id' => $validated['service_id'], 'branch_id' => $validated['branch_id'], 'professional_id' => $validated['professional_id'] ?? null, 'starts_at' => $validated['starts_at'], 'notes' => $validated['notes'] ?? null],
                $note,
                $tenant->dependents()['enabled'] && trim((string) ($validated['dependent_name'] ?? '')) !== ''
                    ? ['name' => $validated['dependent_name'], 'species' => $validated['dependent_species'] ?? null]
                    : null,
            );

            if ($response->getStatusCode() >= 400) {
                DB::rollBack();

                return $response;
            }

            if ($appointmentId = $response->getData(true)['id'] ?? null) {
                DB::table('appointments')->where('tenant_id', $tenant->id)->where('id', $appointmentId)->update(['new_customer' => !$existing]);
            }

            if (!$existing) {
                \App\Support\Audit::log($request, 'customer.created', [
                    'tenant'       => $tenant->id,
                    'entity_type'  => 'customer',
                    'entity_id'    => $customer->id,
                    'entity_label' => trim($customer->code . ' · ' . \App\Support\Person::name($customer)),
                    'after'        => ['code' => $customer->code, 'origen' => 'Página pública de reservas'],
                ]);
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        if (!$existing) {
            PublicBooking::invite($tenant, $customer);
        }

        $data = $response->getData(true);

        if (isset($data['id'])) {
            $data = array_merge($data, ['package' => null], !empty($data['dependent']) ? ['dependent' => [
                'id'      => $data['dependent']['id'],
                'name'    => trim((string) $validated['dependent_name']),
                'species' => trim((string) ($validated['dependent_species'] ?? '')) ?: null,
            ]] : []);
        }

        return response()->json($data + ['portal' => $this->portalHint($tenant, $validated)], $response->getStatusCode());
    }

    private function portalHint(Tenant $tenant, array $validated): array
    {
        $email = trim((string) ($validated['email'] ?? '')) ?: null;

        return [
            'email'        => $email,
            'first_access' => match (true) {
                !$email => null,
                \App\Support\AccountSecurity::portalLink($tenant) => 'link',
                trim((string) ($validated['document_number'] ?? '')) !== '' => 'document',
                default => null,
            },
        ];
    }

    protected function assertCustomerFree(Tenant $tenant, Customer $customer, Carbon $start, Carbon $end, ?string $ignoreId = null): void
    {
        try {
            parent::assertCustomerFree($tenant, $customer, $start, $end, $ignoreId);
        } catch (HttpResponseException) {
            throw new HttpResponseException($this->unavailableForCustomer(['reasons' => []]));
        }
    }

    protected function strikeDepositUnavailable(): string
    {
        return PublicBooking::ASK_BRANCH;
    }
}
