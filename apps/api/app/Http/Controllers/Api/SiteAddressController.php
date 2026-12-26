<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\Audit;
use App\Support\PublicBooking;
use App\Support\Rls;
use App\Support\TenantSites;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SiteAddressController extends Controller
{
    use ResolvesTenant;

    private function tenant(Request $request, string $permission = 'settings.view'): Tenant
    {
        return $this->permittedTenant($request, $permission, ['settings', 'activeSubscription.plan']);
    }

    private function payload(Tenant $tenant): array
    {
        $enabled = TenantSites::domainsEnabled($tenant);
        $addon = DB::table('saas_addons')->where(fn ($q) => $q->where('module_key', TenantSites::MODULE)->orWhereJsonContains('module_keys', TenantSites::MODULE))->orderBy('status')->first(['status']);

        return [
            'root_domain'        => TenantSites::root(),
            'route_url'          => PublicBooking::url($tenant),
            'canonical_url'      => TenantSites::canonical($tenant),
            'subdomain'          => $tenant->subdomain,
            'subdomain_url'      => TenantSites::subdomainUrl($tenant),
            'subdomain_editable' => $tenant->subdomain_changed_at === null,
            'subdomain_changed_at' => $tenant->subdomain_changed_at?->toIso8601String(),
            'domains_enabled'    => $enabled,
            'domains_offered'    => $enabled || ($addon && $addon->status === 'active'),
            'cname_target'       => TenantSites::cnameTarget(),
            'max_domains'        => TenantSites::MAX_DOMAINS,
            'domains'            => TenantSites::domains($tenant)->map(fn ($row) => $this->domainRow($row, $enabled))->values()->all(),
        ];
    }

    private function domainRow(object $row, bool $enabled): array
    {
        $result = is_string($row->check_result) ? json_decode($row->check_result, true) : (array) ($row->check_result ?? []);

        return [
            'id'          => $row->id,
            'host'        => $row->host,
            'url'         => TenantSites::urlOf($row->host),
            'is_primary'  => (bool) $row->is_primary,
            'verified'    => $row->verified_at !== null,
            'verified_at' => $row->verified_at ? \Illuminate\Support\Carbon::parse($row->verified_at)->toIso8601String() : null,
            'points'      => (bool) ($result['points'] ?? false),
            'active'      => $enabled && $row->verified_at !== null && (bool) ($result['points'] ?? false),
            'checked_at'  => $row->checked_at ? \Illuminate\Support\Carbon::parse($row->checked_at)->toIso8601String() : null,
            'steps'       => array_values((array) ($result['steps'] ?? [])),
            'txt_name'    => TenantSites::txtName($row->host),
            'txt_value'   => TenantSites::txtValue($row->token),
            'cname_name'  => $row->host,
            'cname_value' => TenantSites::cnameTarget(),
        ];
    }

    public function show(Request $request): JsonResponse
    {
        return response()->json($this->payload($this->tenant($request)));
    }

    public function subdomain(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request, 'settings.edit');

        if ($tenant->subdomain_changed_at !== null) {
            throw ValidationException::withMessages(['subdomain' => 'Ya cambiaste tu subdominio una vez. Si necesitas otro, escríbenos por soporte.']);
        }

        $label = Str::lower(trim((string) $request->input('subdomain')));

        if (!TenantSites::validLabel($label)) {
            throw ValidationException::withMessages(['subdomain' => 'Usa de 3 a 40 letras minúsculas sin tildes, números y guiones sueltos (sin espacios ni dos guiones seguidos), por ejemplo barberia-lopez.']);
        }

        if (TenantSites::isReserved($label)) {
            throw ValidationException::withMessages(['subdomain' => 'Esa palabra la usa el sistema. Prueba con el nombre de tu empresa.']);
        }

        if ($label === $tenant->subdomain) {
            throw ValidationException::withMessages(['subdomain' => 'Ese ya es tu subdominio.']);
        }

        if (Rls::bypass(fn () => DB::table('tenants')->where('subdomain', $label)->where('id', '!=', $tenant->id)->exists())) {
            throw ValidationException::withMessages(['subdomain' => 'Ese subdominio ya lo usa otra empresa. Prueba con otro.']);
        }

        $before = $tenant->subdomain;
        TenantSites::forgetTenant($tenant);
        $tenant->forceFill(['subdomain' => $label, 'subdomain_changed_at' => now()])->save();
        TenantSites::forgetTenant($tenant);

        Audit::log($request, 'site.subdomain_changed', ['tenant' => $tenant->id, 'entity_type' => 'tenant', 'entity_id' => $tenant->id, 'entity_label' => 'Subdominio', 'before' => ['subdomain' => $before], 'after' => ['subdomain' => $label]]);

        return response()->json($this->payload($tenant) + ['message' => 'Subdominio guardado. La dirección anterior ya no abre tu página: comparte la nueva.']);
    }

    private function ownDomain(Tenant $tenant, string $id): object
    {
        $row = Str::isUuid($id) ? Rls::bypass(fn () => DB::table('tenant_domains')->where('tenant_id', $tenant->id)->where('id', $id)->first()) : null;
        abort_unless($row, 404, 'Ese dominio no existe.');

        return $row;
    }

    private function ensureEnabled(Tenant $tenant): void
    {
        abort_unless(TenantSites::domainsEnabled($tenant), 403, 'Tu plan no incluye dominio propio. Puedes sumarlo como complemento desde «Mi plan».');
    }

    public function addDomain(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request, 'settings.edit');
        $this->ensureEnabled($tenant);

        $host = TenantSites::normalizeHost((string) $request->input('host'));

        if (!TenantSites::validDomain($host)) {
            throw ValidationException::withMessages(['host' => 'Escribe solo la dirección, por ejemplo reservas.tuempresa.pe (sin https:// ni barras).']);
        }

        $root = TenantSites::root();

        if ($root !== '' && ($host === $root || str_ends_with($host, '.' . $root))) {
            throw ValidationException::withMessages(['host' => 'Esa dirección es de la plataforma. Escribe un dominio que sea tuyo.']);
        }

        if (TenantSites::domains($tenant)->count() >= TenantSites::MAX_DOMAINS) {
            throw ValidationException::withMessages(['host' => 'Puedes tener hasta ' . TenantSites::MAX_DOMAINS . ' dominios propios. Quita uno para agregar otro.']);
        }

        if (Rls::bypass(fn () => DB::table('tenant_domains')->where('host', $host)->exists())) {
            throw ValidationException::withMessages(['host' => 'Ese dominio ya está registrado. Si es tuyo y no lo agregaste tú, escríbenos por soporte.']);
        }

        $first = TenantSites::domains($tenant)->isEmpty();
        Rls::asTenant($tenant->id, fn () => DB::table('tenant_domains')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'host' => $host, 'token' => Str::lower(Str::random(32)),
            'is_primary' => $first, 'created_by' => $request->user()?->id, 'created_at' => now(), 'updated_at' => now(),
        ]));

        Audit::log($request, 'site.domain_added', ['tenant' => $tenant->id, 'entity_type' => 'tenant_domain', 'entity_label' => $host, 'after' => ['host' => $host]]);

        return response()->json($this->payload($tenant) + ['message' => 'Dominio agregado. Crea los dos registros que te mostramos y luego pulsa «Comprobar».'], 201);
    }

    public function checkDomain(Request $request, string $domain): JsonResponse
    {
        $tenant = $this->tenant($request, 'settings.edit');
        $this->ensureEnabled($tenant);
        $row = $this->ownDomain($tenant, $domain);

        $result = TenantSites::check($row);
        $justVerified = $result['verified'] && $row->verified_at === null;

        Rls::asTenant($tenant->id, fn () => DB::table('tenant_domains')->where('id', $row->id)->update([
            'verified_at' => $result['verified'] ? ($row->verified_at ?? now()) : null,
            'checked_at' => now(),
            'check_result' => json_encode($result),
            'updated_at' => now(),
        ]));
        TenantSites::forget($row->host);

        if ($justVerified) {
            Audit::log($request, 'site.domain_verified', ['tenant' => $tenant->id, 'entity_type' => 'tenant_domain', 'entity_id' => $row->id, 'entity_label' => $row->host]);
        }

        $message = match (true) {
            $result['verified'] && $result['points'] => 'Todo listo: ' . $row->host . ' ya abre tu página de reservas. El certificado de seguridad se crea solo en la primera visita.',
            $result['verified']                      => 'El dominio quedó verificado. Falta que apunte a nosotros: revisa el registro CNAME.',
            default                                  => 'Aún no podemos verificar el dominio. En el recuadro del dominio te decimos qué falta.',
        };

        return response()->json($this->payload($tenant) + ['message' => $message]);
    }

    public function primaryDomain(Request $request, string $domain): JsonResponse
    {
        $tenant = $this->tenant($request, 'settings.edit');
        $this->ensureEnabled($tenant);
        $row = $this->ownDomain($tenant, $domain);

        Rls::asTenant($tenant->id, function () use ($tenant, $row) {
            DB::table('tenant_domains')->where('tenant_id', $tenant->id)->update(['is_primary' => false, 'updated_at' => now()]);
            DB::table('tenant_domains')->where('id', $row->id)->update(['is_primary' => true, 'updated_at' => now()]);
        });

        Audit::log($request, 'site.domain_primary', ['tenant' => $tenant->id, 'entity_type' => 'tenant_domain', 'entity_id' => $row->id, 'entity_label' => $row->host]);

        return response()->json($this->payload($tenant) + ['message' => $row->host . ' es ahora tu dirección principal.']);
    }

    public function removeDomain(Request $request, string $domain): JsonResponse
    {
        $tenant = $this->tenant($request, 'settings.edit');
        $row = $this->ownDomain($tenant, $domain);

        Rls::asTenant($tenant->id, function () use ($tenant, $row) {
            DB::table('tenant_domains')->where('id', $row->id)->delete();

            if ($row->is_primary) {
                $next = DB::table('tenant_domains')->where('tenant_id', $tenant->id)->orderByRaw('verified_at is null')->orderBy('created_at')->value('id');

                if ($next) {
                    DB::table('tenant_domains')->where('id', $next)->update(['is_primary' => true, 'updated_at' => now()]);
                }
            }
        });
        TenantSites::forget($row->host);

        Audit::log($request, 'site.domain_removed', ['tenant' => $tenant->id, 'entity_type' => 'tenant_domain', 'entity_id' => $row->id, 'entity_label' => $row->host, 'before' => ['host' => $row->host]]);

        return response()->json($this->payload($tenant) + ['message' => 'Dominio quitado. Ya no abre tu página de reservas.']);
    }

    public function publicSite(Request $request): JsonResponse
    {
        $host = (string) $request->query('host', '');
        $slug = Str::lower((string) $request->query('slug', ''));

        if ($host !== '') {
            $found = TenantSites::forHost($host);
            $tenant = $found ? Rls::bypass(fn () => Tenant::with(['settings', 'activeSubscription.plan'])->find($found['tenant'])) : null;
            abort_unless($tenant, 404, 'No hay ninguna empresa en esa dirección.');

            return response()->json(TenantSites::publicPayload($tenant, $found['kind']));
        }

        $tenant = $slug !== '' ? Rls::bypass(fn () => PublicBooking::tenant($slug)) : null;
        abort_unless($tenant, 404, 'No hay ninguna empresa en esa dirección.');

        return response()->json(TenantSites::publicPayload($tenant, 'route'));
    }

    public function tlsAsk(Request $request)
    {
        $host = TenantSites::normalizeHost((string) $request->query('domain', ''));
        $root = TenantSites::root();

        $allowed = $host !== '' && (
            $host === $root || $host === 'www.' . $root || TenantSites::forHost($host) !== null
        );

        return response($allowed ? 'ok' : 'no', $allowed ? 200 : 404)->header('Content-Type', 'text/plain');
    }
}
