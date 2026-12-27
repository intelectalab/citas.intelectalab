<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\Audit;
use App\Support\Coupons;
use App\Support\Flows\FlowEngine;
use App\Support\Flows\FlowRules;
use App\Support\WhatsApp;
use App\Support\WhatsApp\Recipes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AutomationRecipeController extends Controller
{
    use ResolvesTenant;

    private function tenant(Request $request): Tenant
    {
        abort_unless(FlowEngine::enabled(), 404, AutomationFlowController::OFF);

        return $this->currentTenant($request, 'settings');
    }

    public function index(Request $request)
    {
        $tenant = $this->tenant($request);

        return response()->json([
            'items'    => Recipes::list($tenant),
            'whatsapp' => WhatsApp::connected($tenant->id),
            'coupons'  => DB::table('coupons')->where('tenant_id', $tenant->id)->orderBy('code')->get()
                ->filter(fn ($c) => in_array(Coupons::state($c), ['valid', 'scheduled'], true))->map(fn ($c) => ['id' => $c->id, 'code' => $c->code])->values(),
        ]);
    }

    public function store(Request $request, string $key)
    {
        $tenant = $this->tenant($request);
        $coupon = $request->validate(['coupon_id' => 'nullable|uuid'], ['coupon_id.uuid' => 'Elige el cupón que vas a regalar.'])['coupon_id'] ?? null;
        $rule = Recipes::create($tenant, $request->user(), $key, $coupon);

        Audit::log($request, 'automation.created', [
            'tenant' => $tenant->id, 'entity_type' => 'automation', 'entity_id' => $rule->id, 'entity_label' => $rule->name,
            'after'  => ['name' => $rule->name, 'when' => FlowRules::when($rule)],
        ]);

        return response()->json(FlowRules::present($tenant, $rule), 201);
    }
}
