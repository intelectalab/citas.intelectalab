<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SaaSPlan;
use App\Models\SaasModule;
use App\Support\Audit;
use App\Support\PlanModules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PlatformPlanModulesController extends Controller
{
    public function index()
    {
        return response()->json(PlanModules::matrix());
    }

    public function update(Request $request)
    {
        $values = $request->validate([
            'plan_id' => 'required|uuid|exists:saas_plans,id',
            'module'  => ['required', 'string', Rule::exists('saas_modules', 'key')->where(fn ($q) => $q->where('is_core', false))],
            'enabled' => 'required|boolean',
            'confirm' => 'boolean',
        ], ['module.exists' => 'Esa herramienta no se puede quitar ni sumar por plan.']);

        $result = DB::transaction(function () use ($values, $request) {
            $plan = SaaSPlan::whereKey($values['plan_id'])->lockForUpdate()->firstOrFail();
            $module = SaasModule::findOrFail($values['module']);
            $enabled = (bool) $values['enabled'];

            if (in_array($module->key, $plan->moduleKeys(), true) === $enabled) {
                return ['plan' => $plan, 'ids' => []];
            }

            $impact = PlanModules::impact($plan, $enabled ? [] : [$module->key]);

            if ($impact['affected'] && !($values['confirm'] ?? false)) {
                return ['ask' => ['message' => PlanModules::message($plan, [$module->key], $impact), 'code' => PlanModules::CONFIRM, 'affected' => $impact['affected'], 'kept' => $impact['kept'], 'names' => $impact['names']]];
            }

            $plan->update(['modules' => PlanModules::toggle($plan, $module, $enabled)]);
            Audit::log($request, 'platform.plan_modules_changed', [
                'entity_type' => 'plan', 'entity_id' => $plan->id, 'entity_label' => $plan->name,
                'before' => ['text' => $enabled ? "Sin {$module->name}" : "Con {$module->name}"],
                'after'  => ['text' => $enabled ? "Con {$module->name}" : "Sin {$module->name}. Negocios que lo pierden: {$impact['affected']}"],
            ]);

            return ['plan' => $plan, 'ids' => $impact['ids']];
        });

        if (isset($result['ask'])) {
            return response()->json($result['ask'], 409);
        }

        PlanModules::stop($result['ids'], $result['plan']->id);

        return response()->json(PlanModules::matrix());
    }
}
