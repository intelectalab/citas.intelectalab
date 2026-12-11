<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CareRecord;
use App\Models\Tenant;
use App\Support\RecordFields;
use Illuminate\Http\Request;

class PortalRecordController extends Controller
{
    private const RELATIONS = ['customer', 'dependent', 'professional', 'author', 'appointment.service', 'addenda.author'];

    private function tenant(Request $request): Tenant
    {
        $tenant = $request->user()->tenant;
        abort_unless($tenant instanceof Tenant, 403);

        return $tenant;
    }

    private function visible(Tenant $tenant, string $customerId)
    {
        if (!$tenant->hasModule('records')) {
            return collect();
        }

        return CareRecord::where('tenant_id', $tenant->id)
            ->where('customer_id', $customerId)
            ->where('status', CareRecord::SIGNED)
            ->with(self::RELATIONS)
            ->orderByDesc('signed_at')
            ->limit(200)
            ->get()
            ->filter(fn (CareRecord $record) => $record->currentStatus() !== CareRecord::DRAFT);
    }

    private static function shared(CareRecord $record): bool
    {
        return CareRecord::sharingReady() && (bool) $record->getAttribute('shared_with_customer');
    }

    public function index(Request $request)
    {
        $tenant = $this->tenant($request);
        $customer = $request->user();

        $items = $this->visible($tenant, $customer->id)
            ->map(function (CareRecord $record) use ($tenant) {
                $shared = self::shared($record);

                if (!$shared && $record->is_private) {
                    return null;
                }

                $data = CareRecordController::forCustomer($tenant, $record, $shared);
                $lines = collect($data['fields'])
                    ->map(fn (array $field) => ['label' => $field['label'], 'value' => RecordFields::display($field, $data['data'][$field['key']] ?? null), 'indication' => !empty($field['for_customer'])])
                    ->filter(fn (array $line) => $line['value'] !== '')
                    ->values();

                if (!$shared && $lines->isEmpty()) {
                    return null;
                }

                return [
                    'id'           => $record->id,
                    'name'         => $record->template_name,
                    'date'         => $data['appointment']['starts_at'] ?? $data['signed_at'],
                    'service'      => $data['appointment']['service'] ?? null,
                    'professional' => $data['professional'],
                    'dependent'    => $data['dependent']['name'] ?? null,
                    'shared'       => $shared,
                    'indications'  => $lines->where('indication', true)->map(fn ($l) => ['label' => $l['label'], 'value' => $l['value']])->values(),
                    'details'      => $shared ? $lines->where('indication', false)->map(fn ($l) => ['label' => $l['label'], 'value' => $l['value']])->values() : [],
                ];
            })
            ->filter()
            ->values();

        return response()->json(['records' => $items]);
    }

    public function pdf(Request $request, string $record)
    {
        $tenant = $this->tenant($request);
        $customer = $request->user();
        $found = $this->visible($tenant, $customer->id)->firstWhere('id', $record);
        abort_unless($found && self::shared($found), 404, 'Esta ficha no está compartida contigo.');

        return CareRecordController::portalPdf($tenant, $found);
    }
}
