<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Support\Audit;
use App\Support\Flows\TeamTasks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TeamTaskController extends Controller
{
    use ResolvesTenant;

    public function index(Request $request)
    {
        $this->currentTenant($request);
        $data = $request->validate(['mine' => 'nullable|boolean', 'open' => 'nullable|boolean', 'customer_id' => 'nullable|uuid', 'limit' => 'nullable|integer|min:1|max:200']);

        return response()->json(['items' => TeamTasks::list($request->user(), $data)]);
    }

    public function update(Request $request, string $task)
    {
        $tenant = $this->currentTenant($request);
        $user = $request->user();
        $row = Str::isUuid($task) ? TeamTasks::visible($user)->where('t.id', $task)->first('t.*') : null;
        abort_unless($row !== null, 404, 'No encontramos esa tarea.');
        abort_unless($row->assigned_to === $user->id || $user->allows('automations.edit'), 403, 'Esta tarea es de otra persona del equipo.');

        $data = $request->validate([
            'done'        => 'sometimes|boolean',
            'assigned_to' => ['sometimes', 'nullable', 'uuid', Rule::exists('users', 'id')->where('tenant_id', $tenant->id)->where('status', 'active')],
        ], ['assigned_to.exists' => 'Elige a alguien activo de tu equipo.']);
        $changes = [];

        if (array_key_exists('done', $data) && $data['done'] !== ($row->done_at !== null)) {
            $changes += ['done_at' => $data['done'] ? now() : null, 'done_by' => $data['done'] ? $user->id : null];
        }

        if (array_key_exists('assigned_to', $data) && $data['assigned_to'] !== $row->assigned_to) {
            $changes['assigned_to'] = $data['assigned_to'];
        }

        if ($changes) {
            DB::table('team_tasks')->where('id', $row->id)->update($changes);
            Audit::log($request, array_key_exists('done_at', $changes) ? ($changes['done_at'] ? 'task.done' : 'task.reopened') : 'task.assigned', [
                'tenant' => $tenant->id, 'entity_type' => 'task', 'entity_id' => $row->id, 'entity_label' => $row->title,
            ]);

            if (!empty($changes['assigned_to']) && $changes['assigned_to'] !== $user->id) {
                TeamTasks::tell($tenant->id, $row->id, $changes['assigned_to'], $row->title, $row->customer_id);
            }
        }

        $fresh = DB::table('team_tasks')->where('id', $row->id)->first();

        return response()->json(['id' => $row->id, 'done_at' => $fresh->done_at ? \Illuminate\Support\Carbon::parse($fresh->done_at)->toIso8601String() : null, 'assigned_to' => $fresh->assigned_to]);
    }
}
