<?php

use App\Models\Subscription;
use App\Support\PlatformMail;
use App\Support\Subscriptions;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    $this->admin = crmUser('Ana');
    $this->lead = crmLead(['email' => 'rosa@correo.test']);
    $this->propose = fn (array $values = []) => $this->as($this->admin)->postJson("/api/admin/web/leads/{$this->lead}/proposals", $values + ['plan_id' => self::PLAN_PROFESIONAL, 'cycle' => 'monthly', 'channel' => 'link']);
    $this->token = fn (array $proposal) => explode('propuesta=', $proposal['url'])[1];
    $this->sub = fn () => Subscription::with('plan')->where('tenant_id', crmRow($this->lead)->tenant_id)->firstOrFail();
});

it('calcula en el servidor y ver el importe no guarda nada', function () {
    crmCoupon();
    $quote = ($this->propose)(['preview' => true, 'coupon_code' => 'feria20', 'amount' => 1])->assertOk()->json();
    expect($quote['price'])->toBe('299.00')->and($quote['discount'])->toBe('59.80')->and($quote['amount'])->toBe('239.20')
        ->and(DB::table('web_lead_proposals')->count())->toBe(0);
    ($this->propose)(['preview' => true, 'cycle' => 'yearly'])->assertOk()->assertJsonPath('amount', '2990.00');
    ($this->propose)(['preview' => true, 'coupon_code' => 'NOEXISTE'])->assertUnprocessable()->assertJsonValidationErrors('coupon_code');
});

it('la propuesta cobra lo que mostró, con y sin cupón, mensual y anual', function (string $cycle, ?string $code, string $amount) {
    crmCoupon();
    $proposal = ($this->propose)(['cycle' => $cycle, 'coupon_code' => $code])->assertCreated()->json();
    expect($proposal['amount'])->toBe($amount)->and(DB::table('web_lead_proposals')->value('token_hash'))->not->toBe(($this->token)($proposal));

    app('auth')->forgetGuards();
    $this->getJson('/api/web/proposals/' . ($this->token)($proposal))->assertOk()->assertJsonPath('state', 'valid')->assertJsonPath('amount', $amount)->assertJsonMissingPath('lead_id');
    crmSignup($this, ['proposal' => ($this->token)($proposal), 'email' => 'otra@correo.test'])->assertCreated();

    $sub = ($this->sub)();
    expect(DB::table('web_leads')->count())->toBe(1)->and($sub->billing_cycle)->toBe($cycle)
        ->and(number_format(Subscriptions::charge($sub), 2, '.', ''))->toBe($amount)
        ->and((float) Subscriptions::recordPayment($sub, [])->amount)->toBe((float) $amount);
})->with([['monthly', null, '299.00'], ['monthly', 'FERIA20', '239.20'], ['yearly', null, '2990.00'], ['yearly', 'FERIA20', '2840.50']]);

it('si el cupón vence después de enviar la propuesta, igual se respeta lo prometido', function () {
    $coupon = crmCoupon(['max_uses' => 1]);
    $proposal = ($this->propose)(['coupon_code' => 'FERIA20'])->assertCreated()->json();
    DB::table('saas_coupons')->where('id', $coupon)->update(['valid_until' => now()->subDays(2)->toDateString(), 'used' => 1]);

    app('auth')->forgetGuards();
    $this->getJson('/api/web/proposals/' . ($this->token)($proposal))->assertJsonPath('state', 'valid')->assertJsonPath('amount', '239.20');
    crmSignup($this, ['proposal' => ($this->token)($proposal)])->assertCreated();
    expect(round(Subscriptions::charge(($this->sub)()), 2))->toBe(239.2);
});

it('si la propuesta venció o el plan cambió de precio, el enlace lo dice y no promete el monto anterior', function () {
    $proposal = ($this->propose)()->assertCreated()->json();
    app('auth')->forgetGuards();
    DB::table('saas_plans')->where('id', self::PLAN_PROFESIONAL)->update(['price_monthly' => 350]);
    $this->getJson('/api/web/proposals/' . ($this->token)($proposal))->assertOk()->assertJsonPath('state', 'changed')->assertJsonPath('amount', null);
    DB::table('saas_plans')->where('id', self::PLAN_PROFESIONAL)->update(['price_monthly' => 299]);
    DB::table('web_lead_proposals')->update(['expires_at' => now()->subMinute()]);
    $this->getJson('/api/web/proposals/' . ($this->token)($proposal))->assertOk()->assertJsonPath('state', 'expired');
    $this->getJson('/api/web/proposals/' . str_repeat('a', 40))->assertNotFound();
});

it('el enlace sirve para una sola cuenta', function () {
    crmCoupon();
    $proposal = ($this->propose)(['coupon_code' => 'FERIA20'])->json();
    crmSignup($this, ['proposal' => ($this->token)($proposal)])->assertCreated();
    crmSignup($this, ['proposal' => ($this->token)($proposal)])->assertCreated();
    expect(DB::table('saas_coupon_redemptions')->count())->toBe(1);
    $this->getJson('/api/web/proposals/' . ($this->token)($proposal))->assertJsonPath('state', 'used');
});

it('otro plan elegido en el registro no recibe el precio de la propuesta', function () {
    crmCoupon();
    $proposal = ($this->propose)(['coupon_code' => 'FERIA20'])->json();
    crmSignup($this, ['proposal' => ($this->token)($proposal), 'plan_id' => self::PLAN_ESENCIAL])->assertCreated();
    expect(DB::table('saas_coupon_redemptions')->count())->toBe(0)->and(DB::table('web_leads')->count())->toBe(1);
});

it('enviarla deja una tarea a dos días, el valor del plan y la actividad; por correo sale una vez', function () {
    ($this->propose)(['channel' => 'email', 'cycle' => 'yearly'])->assertCreated()->assertJsonPath('sent', true);
    expect(PlatformMail::$outbox)->toHaveCount(1)->and((float) crmRow($this->lead)->monthly_value)->toBe(249.17)->and(crmRow($this->lead)->stage)->toBe('contacted')
        ->and(DB::table('web_lead_tasks')->where('lead_id', $this->lead)->value('title'))->toBe('Preguntar por la propuesta')
        ->and(DB::table('web_lead_events')->where('lead_id', $this->lead)->where('kind', 'proposal')->count())->toBe(1);
    ($this->propose)(['channel' => 'whatsapp'])->assertCreated()->assertJsonPath('sent', false);
});
