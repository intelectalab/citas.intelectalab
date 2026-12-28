<?php

namespace App\Http\Controllers;

use App\Models\Subscription;
use App\Models\SaaSPlan;
use Illuminate\Http\Request;


class AuthController extends Controller
{
    public function user(Request $request)
    {
        $user = $request->user();

        if ($user instanceof \App\Models\Customer) {
            return $this->customer($user);
        }

        $user->load(['roles', 'tenant.businessType', 'tenant.settings']);

        $isSaasAdmin = $user->isSaasAdmin();
        $isSaasSupport = $user->isSaasSupport();

        $tokenName = (string) $user->currentAccessToken()?->name;
        $impersonator = str_starts_with($tokenName, 'impersonation:')
            ? \App\Models\User::find(substr($tokenName, strlen('impersonation:')))
            : null;
        $subscriptionFeatures = [];
        $planSlug = null;

        if ($user->tenant_id) {
            $subscription = \App\Support\Subscriptions::latest($user->tenant_id);

            if ($subscription && $subscription->plan) {
                $planSlug = $subscription->plan->slug;
                $subscriptionFeatures = is_string($subscription->plan->features)
                    ? json_decode($subscription->plan->features, true)
                    : $subscription->plan->features;
            }
        }

        $tenant = $user->tenant;

        return response()->json([
            'id' => $user->id,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => $user->email,
            'is_owner' => $user->is_owner,
            'is_saas_admin' => $isSaasAdmin,
            'is_saas_support' => $isSaasSupport,
            'is_tenant_admin' => $user->isTenantAdmin(),
            'own_professional' => $user instanceof \App\Models\User && \Illuminate\Support\Str::isUuid(\App\Support\Access::ownProfessionalId($user) ?? ''),
            'platform_pending' => $user->tenant_id ? null : ['transfers' => \App\Support\PlanTransfers::pendingCount()],
            'pending_vouchers' => $user instanceof \App\Models\User && $user->tenant_id ? \App\Support\CustomerTransfers::pendingCount($user) : 0,
            'must_change_password' => (bool) ($user->must_change_password ?? false),
            'theme' => in_array($user->theme ?? null, ['light', 'dark'], true) ? $user->theme : null,
            'impersonator' => $impersonator ? [
                'name' => trim($impersonator->first_name . ' ' . $impersonator->last_name),
            ] : null,
            'account_type' => 'staff',
            'demo' => $tenant && \App\Support\DemoBusinesses::is($tenant) ? ['expires_at' => $tenant->getAttribute('demo_expires_at')?->toIso8601String(), 'label' => \App\Support\DemoBusinesses::LABEL] : null,
            'idle_minutes' => $tenant ? \App\Support\Access::idleMinutes($tenant, $user) : \App\Support\AppointmentFlow::RULE_DEFAULTS['session.idle_minutes'],
            'offline_hide' => !$tenant instanceof \App\Models\Tenant || (bool) \App\Support\RuleCatalog::value($tenant, 'security.offline_hide'),
            'wallet_enabled' => $tenant ? \App\Support\MessageWallet::enabled() : false,
            'help_enabled' => $tenant ? (bool) \App\Support\AppointmentFlow::rule($tenant, 'help.enabled') : false,
            'roles' => $user->roles ? $user->roles->pluck('slug') : [],
            'permissions' => \App\Support\Access::of($user),
            'role_name' => $user->tenant_id ? $user->roles->first()?->name : null,
            'plan_slug' => $planSlug,
            'features' => $subscriptionFeatures,
            'tenant' => $tenant ? [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'code' => $tenant->code,
                'business_type' => $tenant->businessType?->slug,
                'business_type_name' => $tenant->businessType?->short_name,
                'color' => $tenant instanceof \App\Models\Tenant ? \App\Support\Branding::colors($tenant)['primary'] : null,
                'vocabulary' => $tenant->vocabulary(),
                'modules' => $tenant->modules(),
                'rules' => (object) $tenant->rules(),
                'dependents' => $tenant->dependents(),
                'appointment_statuses' => \App\Support\AppointmentFlow::forTenant($tenant),
                'currency' => \App\Support\Currency::present(\App\Support\Currency::of($tenant)),
                'timezone' => $tenant instanceof \App\Models\Tenant ? $tenant->zone() : null,
                'branding' => \App\Support\Branding::present($tenant),
                'billing' => \App\Support\Subscriptions::present($tenant, $user),
            ] : null,
            'currencies' => \App\Support\Currency::catalog(),
            'branch_choices' => $tenant && \App\Support\Access::ownBranchLimit($user) === null
                ? \Illuminate\Support\Facades\DB::table('branches')->where('tenant_id', $tenant->id)->where('status', 'active')->orderBy('name')->get(['id', 'name'])
                : ($tenant && count(\App\Support\Access::branchesOf($user)) > 1
                    ? \Illuminate\Support\Facades\DB::table('branches')->where('tenant_id', $user->tenant_id)->where('status', 'active')->whereIn('id', \App\Support\Access::branchesOf($user))->orderByRaw('id <> ?', [$user->branch_id])->orderBy('name')->get(['id', 'name'])
                    : []),
            'branch_required' => $tenant !== null && \App\Support\Access::ownBranchLimit($user) !== null,
            'customer' => null,
        ]);
    }

    private function customer(\App\Models\Customer $customer)
    {
        $customer->load(['tenant.businessType', 'tenant.settings']);
        $tenant = $customer->tenant;

        return response()->json([
            'id' => $customer->id,
            'first_name' => $customer->first_name,
            'last_name' => $customer->last_name,
            'email' => $customer->email,
            'is_owner' => false,
            'is_saas_admin' => false,
            'is_saas_support' => false,
            'is_tenant_admin' => false,
            'impersonator' => null,
            'account_type' => 'customer',
            'idle_minutes' => $tenant ? ((int) \App\Support\AppointmentFlow::rule($tenant, 'session.portal_idle_minutes') ?: null) : null,
            'must_change_password' => (bool) $customer->must_change_password,
            'theme' => in_array($customer->theme ?? null, ['light', 'dark'], true) ? $customer->theme : null,
            'roles' => [],
            'permissions' => [],
            'plan_slug' => null,
            'features' => [],
            'tenant' => $tenant ? [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'code' => null,
                'complaints_code' => $tenant->code,
                'business_type' => $tenant->businessType?->slug,
                'business_type_name' => $tenant->businessType?->short_name,
                'color' => $tenant instanceof \App\Models\Tenant ? \App\Support\Branding::colors($tenant)['primary'] : null,
                'vocabulary' => $tenant->vocabulary(),
                'modules' => $tenant->modules(),
                'rules' => (object) $tenant->rules(),
                'dependents' => $tenant->dependents(),
                'appointment_statuses' => \App\Support\AppointmentFlow::forTenant($tenant),
                'currency' => \App\Support\Currency::present(\App\Support\Currency::of($tenant)),
                'timezone' => $tenant instanceof \App\Models\Tenant ? $tenant->zone() : null,
                'branding' => \App\Support\Branding::present($tenant),
            ] : null,
            'currencies' => \App\Support\Currency::catalog(),
            'customer' => [
                'id' => $customer->id,
                'code' => $customer->code,
            ],
        ]);
    }
}
