<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Audit;
use App\Support\PlatformGrowth\Audience;
use App\Support\PlatformGrowth\PlatformCampaigns;
use App\Support\PlatformInbox\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PlatformCampaignController extends Controller
{
    private const PAGE = 20;

    private function log(Request $request, string $action, object $row, array $after = []): void
    {
        Audit::log($request, $action, ['entity_type' => 'platform_campaign', 'entity_id' => $row->id, 'entity_label' => $row->name, 'after' => $after]);
    }

    private function audienceRules(): array
    {
        return [
            'group'        => ['required', Rule::in(array_keys(Audience::GROUPS))],
            'conditions'   => 'nullable|array|max:' . Audience::MAX_CONDITIONS,
            'channel'      => ['required', Rule::in(array_keys(PlatformCampaigns::CHANNELS))],
            'recent_days'  => ['nullable', 'integer', Rule::in(Audience::RECENT_DAYS)],
        ];
    }

    public function index(Request $request)
    {
        $filters = $request->validate(['status' => ['nullable', Rule::in(['sent', 'scheduled', 'draft'])], 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:500']);
        $size = (int) ($filters['per_page'] ?? self::PAGE);
        $query = DB::table('platform_campaigns')->when($filters['status'] ?? null, fn ($q, $status) => $q->whereIn('status', $status === 'sent' ? ['sending', 'sent'] : [$status]));
        $total = (clone $query)->count();
        $page = (int) ($filters['page'] ?? 1);

        return response()->json([
            'data'    => $query->orderByDesc('created_at')->orderByDesc('id')->forPage($page, $size)->get()->map(fn ($row) => PlatformCampaigns::present($row))->all(),
            'total'   => $total,
            'page'    => $page,
            'pages'   => max(1, (int) ceil($total / $size)),
            'month'   => PlatformCampaigns::month(),
            'ideas'   => collect(PlatformCampaigns::GOALS)->except('custom')->map(fn ($goal, $key) => ['key' => $key, 'label' => $goal['label'], 'hint' => $goal['hint'], 'count' => Audience::people($goal['group'], $goal['conditions'])->count()])->values()->all(),
            'sending' => Settings::sending(),
        ]);
    }

    public function options()
    {
        return response()->json(PlatformCampaigns::options());
    }

    public function audience(Request $request)
    {
        $data = $request->validate($this->audienceRules());
        $about = Audience::GROUPS[$data['group']]['about'];

        return response()->json(PlatformCampaigns::audience($data['group'], Audience::conditions($data['conditions'] ?? [], $about), $data['channel'], (int) ($data['recent_days'] ?? Audience::RECENT_DAYS[0])));
    }

    private function save(Request $request, ?object $current): object
    {
        $data = $request->validate($this->audienceRules() + [
            'name'               => 'required|string|max:150',
            'goal'               => ['nullable', Rule::in(array_keys(PlatformCampaigns::GOALS))],
            'subject'            => 'nullable|string|max:200',
            'body'               => 'nullable|string|max:60000',
            'whatsapp'           => 'nullable|array',
            'variant_b'          => 'nullable|array',
            'variant_b.subject'  => 'nullable|string|max:200',
            'variant_b.body'     => 'nullable|string|max:60000',
            'variant_b.whatsapp' => 'nullable|array',
        ], ['name.required' => 'Ponle un nombre a la campaña.']);
        $row = PlatformCampaigns::save($current, $data, $request->user());
        $this->log($request, 'platform.campaign_saved', $row);

        return $row;
    }

    public function store(Request $request)
    {
        return response()->json(PlatformCampaigns::present($this->save($request, null), true), 201);
    }

    public function show(string $platformCampaign)
    {
        return response()->json(PlatformCampaigns::present(PlatformCampaigns::find($platformCampaign), true));
    }

    public function update(Request $request, string $platformCampaign)
    {
        return response()->json(PlatformCampaigns::present($this->save($request, PlatformCampaigns::find($platformCampaign)), true));
    }

    public function send(Request $request, string $platformCampaign)
    {
        $data = $request->validate(['scheduled_at' => 'nullable|date', 'expected_total' => 'required|numeric|min:0'], ['expected_total.required' => 'Revisa el costo antes de enviar.']);
        $row = PlatformCampaigns::find($platformCampaign);
        abort_unless($row->status === 'draft', 422, 'Esta campaña ya salió o está programada.');
        $row = PlatformCampaigns::launch($row, !empty($data['scheduled_at']) ? Carbon::parse($data['scheduled_at']) : null, (string) $data['expected_total']);
        $this->log($request, 'platform.campaign_sent', $row, ['scheduled_at' => $row->scheduled_at]);

        return response()->json(PlatformCampaigns::present($row, true));
    }

    public function test(Request $request, string $platformCampaign)
    {
        $data = $request->validate(['variant' => ['nullable', Rule::in(['a', 'b'])]]);

        return response()->json(['message' => PlatformCampaigns::test(PlatformCampaigns::find($platformCampaign), $data['variant'] ?? 'a', $request->user())]);
    }

    public function cancel(Request $request, string $platformCampaign)
    {
        $row = PlatformCampaigns::cancel(PlatformCampaigns::find($platformCampaign));
        $this->log($request, 'platform.campaign_cancelled', $row);

        return response()->json(PlatformCampaigns::present($row, true));
    }

    public function duplicate(Request $request, string $platformCampaign)
    {
        $row = PlatformCampaigns::duplicate(PlatformCampaigns::find($platformCampaign), $request->user());
        $this->log($request, 'platform.campaign_saved', $row);

        return response()->json(PlatformCampaigns::present($row, true), 201);
    }

    public function resend(Request $request, string $platformCampaign)
    {
        $row = PlatformCampaigns::resend(PlatformCampaigns::find($platformCampaign), $request->user());
        $this->log($request, 'platform.campaign_sent', $row);

        return response()->json(PlatformCampaigns::present($row, true), 201);
    }

    public function recipients(Request $request, string $platformCampaign)
    {
        $data = $request->validate(['status' => ['nullable', Rule::in(['sent', 'read', 'unread', 'failed', 'not_sent', 'queued'])], 'cursor' => 'nullable|uuid']);

        return response()->json(PlatformCampaigns::recipients(PlatformCampaigns::find($platformCampaign), $data['status'] ?? null, $data['cursor'] ?? null));
    }

    public function destroy(Request $request, string $platformCampaign)
    {
        $row = PlatformCampaigns::find($platformCampaign);
        abort_unless($row->status === 'draft', 422, 'Solo se borran los borradores.');
        DB::table('platform_campaigns')->where('id', $row->id)->where('status', 'draft')->delete();
        $this->log($request, 'platform.campaign_deleted', $row);

        return response()->noContent();
    }
}
