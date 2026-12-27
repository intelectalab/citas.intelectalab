<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Tenant;
use App\Support\Access;
use App\Support\Audit;
use App\Support\HomeGoal;
use App\Support\HomeGrowth;
use App\Support\HomeMenu;
use App\Support\HomeToday;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class HomeController extends Controller
{
    use ResolvesTenant;

    private function tenant(Request $request): Tenant
    {
        return $this->currentTenant($request, ['settings', 'businessType', 'activeSubscription.plan'], 403, self::NO_COMPANY);
    }

    private function branch(Request $request, Tenant $tenant): ?string
    {
        $limit = Access::branchLimit($request->user());
        $wanted = $request->input('branch_id');

        if ($limit || !is_string($wanted) || !Str::isUuid($wanted)) {
            return $limit;
        }

        return Branch::where('tenant_id', $tenant->id)->whereKey($wanted)->exists() ? $wanted : null;
    }

    public function menu(Request $request)
    {
        $tenant = $this->tenant($request);

        return response()->json(HomeMenu::present($tenant, $request->user(), $this->branch($request, $tenant)));
    }

    public function show(Request $request)
    {
        $tenant = $this->tenant($request);

        return response()->json((new HomeToday($tenant, $request->user(), $this->branch($request, $tenant), HomeMenu::own($request->user()), now($tenant->zone())))->present());
    }

    public function growth(Request $request)
    {
        $tenant = $this->tenant($request);
        abort_unless(HomeGrowth::for($request->user()), 403, 'Esta vista es para quien administra el negocio.');

        return response()->json(HomeGrowth::present($tenant, $request->user(), $this->branch($request, $tenant)));
    }

    public function goal(Request $request)
    {
        $tenant = $this->permittedTenant($request, 'settings.edit', ['settings']);
        abort_unless($request->user()->allows('reports.money'), 403, 'Tu cuenta no puede ver los montos del negocio.');
        $validated = $request->validate([
            'month'     => ['required', 'date_format:Y-m', 'in:' . HomeGoal::month($tenant)],
            'amount'    => ['required', 'numeric', 'gt:0', 'max:99999999', 'decimal:0,2'],
            'branch_id' => ['nullable', 'uuid', \Illuminate\Validation\Rule::exists('branches', 'id')->where('tenant_id', $tenant->id)],
        ], [
            'month.in'        => 'Solo puedes poner la meta del mes en curso.',
            'amount.required' => 'Escribe tu meta del mes.',
            'amount.numeric'  => 'Escribe la meta solo con números.',
            'amount.gt'       => 'La meta debe ser mayor que cero.',
            'amount.max'      => 'Esa meta es demasiado alta.',
            'amount.decimal'  => 'La meta puede tener hasta 2 decimales.',
        ]);

        $branchId = $validated['branch_id'] ?? Access::branchLimit($request->user());
        Access::assertBranch($request->user(), $branchId, true);
        $before = HomeGoal::of($tenant, $branchId);
        $goal = HomeGoal::save($tenant, $branchId, $validated['month'], (string) $validated['amount']);

        Audit::log($request, 'settings.changed', [
            'tenant'       => $tenant->id,
            'entity_type'  => 'tenant_settings',
            'entity_id'    => $tenant->id,
            'entity_label' => 'Meta del mes',
            'before'       => ['meta' => $before['amount']],
            'after'        => ['meta' => $goal['amount'], 'mes' => $goal['month']],
        ]);

        return response()->json($goal);
    }
}
