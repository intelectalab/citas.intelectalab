<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Audit;
use App\Support\PlatformGrowth\PlatformAutomations;
use App\Support\PlatformGrowth\Recipes;
use App\Support\PlatformGrowth\Steps;
use App\Support\PlatformGrowth\Triggers;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PlatformAutomationController extends Controller
{
    private function log(Request $request, string $action, object $row, array $before = [], array $after = []): void
    {
        Audit::log($request, $action, ['entity_type' => 'platform_automation', 'entity_id' => $row->id, 'entity_label' => $row->name, 'before' => $before, 'after' => $after]);
    }

    public function index()
    {
        return response()->json(PlatformAutomations::index());
    }

    public function options()
    {
        return response()->json(PlatformAutomations::options());
    }

    public function show(string $platformAutomation)
    {
        return response()->json(PlatformAutomations::present(PlatformAutomations::find($platformAutomation), true));
    }

    public function estimate(Request $request)
    {
        $data = $request->validate(['trigger_event' => ['required', Rule::in(array_keys(Triggers::ALL))], 'steps' => 'present|array']);

        return response()->json(PlatformAutomations::estimate($data['trigger_event'], Steps::clean($data['trigger_event'], $data['steps'])));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'recipe'        => ['nullable', Rule::in(Recipes::keys())],
            'name'          => 'required_without:recipe|nullable|string|max:150',
            'trigger_event' => ['required_without:recipe', 'nullable', Rule::in(array_keys(Triggers::ALL))],
        ], ['name.required_without' => 'Ponle un nombre.', 'trigger_event.required_without' => 'Elige cuándo empieza.']);
        $row = PlatformAutomations::save(null, array_filter($data), $request->user());
        $this->log($request, 'platform.automation_saved', $row);

        return response()->json(PlatformAutomations::present($row, true), 201);
    }

    public function update(Request $request, string $platformAutomation)
    {
        $data = $request->validate([
            'name'          => 'sometimes|required|string|max:150',
            'trigger_event' => ['sometimes', 'required', Rule::in(array_keys(Triggers::ALL))],
            'steps'         => 'sometimes|array',
            'active'        => 'sometimes|boolean',
        ], ['name.required' => 'Ponle un nombre.']);
        $before = PlatformAutomations::find($platformAutomation);
        $row = PlatformAutomations::save($before, $data, $request->user());
        $switched = (bool) $before->is_active !== (bool) $row->is_active;
        $this->log($request, $switched ? 'platform.automation_switched' : 'platform.automation_saved', $row, ['active' => (bool) $before->is_active], ['active' => (bool) $row->is_active]);

        return response()->json(PlatformAutomations::present($row, true));
    }

    public function test(Request $request, string $platformAutomation)
    {
        $data = $request->validate(['step' => 'required|array']);
        $row = PlatformAutomations::find($platformAutomation);
        $step = Steps::clean($row->trigger_event, [$data['step']])[0];
        abort_unless($step['type'] === 'send', 422, 'Solo se prueban los mensajes.');

        return response()->json(['message' => PlatformAutomations::test($row->trigger_event, $step, $request->user())]);
    }

    public function destroy(Request $request, string $platformAutomation)
    {
        $row = PlatformAutomations::find($platformAutomation);
        PlatformAutomations::delete($row);
        $this->log($request, 'platform.automation_deleted', $row);

        return response()->noContent();
    }
}
