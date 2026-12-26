<?php

namespace App\Http\Controllers\Api;

use App\Enums\SubscriptionStatus;
use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use App\Models\Status;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class TenantSubscriptionController extends Controller
{
    private function subscription(string $tenantId): array
    {
        $tenant = Tenant::findOrFail($tenantId);
        $subscription = Subscription::with('plan')->where('tenant_id', $tenant->id)->latest('starts_at')->first();

        abort_unless($subscription, 422, 'La empresa no tiene una suscripción. Asígnale un plan primero.');

        return [$tenant, $subscription];
    }

    public function registerPayment(Request $request, string $tenant)
    {
        [$tenant, $subscription] = $this->subscription($tenant);

        $validated = $request->validate([
            'billing_cycle' => 'required|in:monthly,yearly',
            'amount'        => 'nullable|numeric|min:0',
            'paid_at'       => 'nullable|date|before_or_equal:now',
            'reference'     => 'nullable|string|max:255',
            'notes'         => 'nullable|string|max:255',
        ]);

        $before = $subscription->only(['status', 'billing_cycle', 'ends_at']);

        $invoice = \App\Support\Subscriptions::recordPayment($subscription, [
            'billing_cycle' => $validated['billing_cycle'],
            'amount'        => $validated['amount'] ?? null,
            'paid_at'       => isset($validated['paid_at']) ? Carbon::parse($validated['paid_at']) : now(),
            'reason'        => $subscription->status === SubscriptionStatus::Trialing ? 'subscription_create' : 'manual',
            'reference'     => $validated['reference'] ?? null,
            'notes'         => $validated['notes'] ?? null,
        ]);
        $periodEnd = $invoice->period_end;

        AuditEvent::record($request, 'subscription.payment_registered', $tenant, $before, [
            'invoice_id' => $invoice->id,
            'amount'     => $invoice->amount,
            'ends_at'    => $periodEnd,
        ]);

        return response()->json(app(TenantController::class)->detail($tenant));
    }

    public function extend(Request $request, string $tenant)
    {
        [$tenant, $subscription] = $this->subscription($tenant);

        $validated = $request->validate([
            'ends_at' => 'required|date|after:now',
        ]);

        $before = $subscription->only(['status', 'ends_at', 'trial_ends_at']);
        $endsAt = Carbon::parse($validated['ends_at'])->endOfDay();
        $isTrial = $subscription->status === SubscriptionStatus::Trialing;

        $subscription->update([
            'status'        => $isTrial ? 'trialing' : 'active',
            'ends_at'       => $endsAt,
            'trial_ends_at' => $isTrial ? $endsAt : null,
            'canceled_at'   => null,
        ]);

        AuditEvent::record($request, 'subscription.extended', $tenant, $before, ['ends_at' => $endsAt]);
        \App\Support\Subscriptions::forget($tenant->id);
        \App\Support\SaasEvents::record($tenant->id);

        return response()->json(app(TenantController::class)->detail($tenant));
    }

    public function markPastDue(Request $request, string $tenant)
    {
        [$tenant, $subscription] = $this->subscription($tenant);
        $reason = trim((string) $request->validate(['reason' => 'required|string|min:10|max:500'], ['reason.required' => 'Escribe por qué marcas el pago como vencido.', 'reason.min' => 'Cuenta el motivo con un poco más de detalle (al menos 10 letras).'])['reason']);
        $state = \App\Support\Subscriptions::state($tenant)['state'];

        abort_unless($subscription->status === SubscriptionStatus::Active && $state === 'active', 422, 'Solo se marca como vencido un plan pagado y vigente. Si está en prueba, en gracia o en solo lectura, ya se maneja solo.');

        $before = $subscription->only(['status', 'ends_at']);
        $subscription->update(['ends_at' => now()->subMinute()]);
        \App\Support\Subscriptions::forget($tenant->id);

        AuditEvent::record($request, 'tenant.marked_past_due', $tenant, $before, ['ends_at' => $subscription->ends_at, 'reason' => $reason]);
        \App\Support\SaasEvents::record($tenant->id);
        \App\Support\PlanBilling::notify($tenant->id, 'subscription.past_due', 'Tu plan quedó vencido', 'No se confirmó el pago de tu plan. Págalo en Mi empresa → Plan para que tu empresa no quede en solo lectura.', 'past-due:' . $subscription->id . ':' . now()->format('YmdHi'));

        return response()->json(app(TenantController::class)->detail($tenant->fresh()));
    }

    public function voidPayment(Request $request, string $tenant, string $invoice)
    {
        [$tenant, $subscription] = $this->subscription($tenant);
        $reason = trim((string) $request->validate(['reason' => 'required|string|min:10|max:200'], ['reason.required' => 'Escribe por qué anulas el pago.', 'reason.min' => 'Cuenta el motivo con un poco más de detalle (al menos 10 letras).'])['reason']);

        $invoice = SubscriptionInvoice::with('status')->where('subscription_id', $subscription->id)->findOrFail($invoice);
        $latest = SubscriptionInvoice::where('subscription_id', $subscription->id)
            ->whereHas('status', fn ($q) => $q->where('slug', 'paid'))
            ->whereRaw("coalesce(billing_reason, '') <> ?", [\App\Support\WalletTopups::INTENT])
            ->latest('invoice_date')->latest('created_at')->first();

        abort_unless($invoice->status instanceof Status && $invoice->status->slug === 'paid', 422, 'Este pago ya está anulado.');
        abort_unless($latest?->id === $invoice->id, 422, 'Solo se anula el último pago registrado. Si hay otro más nuevo, anula ese primero.');
        abort_if(DB::table('plan_payments')->where('invoice_id', $invoice->id)->exists(), 422, 'Este pago entró por la pasarela. Devuélvelo desde la pasarela de pagos; aquí solo se anulan los pagos registrados a mano.');
        abort_if($invoice->doc_type && !$invoice->simulated && $invoice->sunat_status === 'accepted', 422, 'Este pago ya tiene comprobante electrónico aceptado. Para anularlo hace falta una nota de crédito.');

        $voidId = Status::whereHas('module', fn ($q) => $q->where('name', 'payments'))->whereNull('tenant_id')->where('slug', 'void')->value('id');
        abort_unless($voidId, 500, 'Falta el estado "Anulado" del módulo de pagos.');

        $before = $subscription->only(['status', 'ends_at']);

        DB::transaction(function () use ($invoice, $subscription, $voidId, $reason) {
            $invoice->update(['status_id' => $voidId, 'notes' => mb_substr('Anulado: ' . $reason, 0, 255)]);

            if ($invoice->period_start && $invoice->period_end && $subscription->ends_at && $subscription->ends_at->equalTo($invoice->period_end)) {
                $subscription->update(['ends_at' => $invoice->period_start]);
            }
        });

        \App\Support\Subscriptions::forget($tenant->id);
        AuditEvent::record($request, 'subscription.payment_voided', $tenant, $before + ['invoice_id' => $invoice->id, 'amount' => $invoice->amount], ['ends_at' => $subscription->fresh()->ends_at, 'reason' => $reason]);
        \App\Support\SaasEvents::record($tenant->id);

        return response()->json(app(TenantController::class)->detail($tenant->fresh()));
    }

    public function cancel(Request $request, string $tenant)
    {
        [$tenant, $subscription] = $this->subscription($tenant);
        $reason = trim((string) $request->validate(['reason' => 'required|string|min:10|max:500'], ['reason.required' => 'Escribe el motivo de la cancelación.', 'reason.min' => 'Cuenta el motivo con un poco más de detalle (al menos 10 letras).'])['reason']);

        $before = $subscription->only(['status', 'ends_at']);
        \App\Support\PlanBilling::cancelCard($subscription);
        $subscription->update(['status' => SubscriptionStatus::Canceled, 'canceled_at' => now()]);

        AuditEvent::record($request, 'subscription.canceled', $tenant, $before, ['status' => 'canceled', 'reason' => $reason]);
        \App\Support\Subscriptions::forget($tenant->id);
        \App\Support\SaasEvents::record($tenant->id, null, ['meta' => ['reason' => 'platform']]);

        return response()->json(app(TenantController::class)->detail($tenant));
    }
}
