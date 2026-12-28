<?php

use App\Support\Dunning;
use App\Support\DueNotices;
use App\Support\PlatformGrowth\PlatformFlows;
use App\Support\PlatformGrowth\Recipes;
use App\Support\PlatformGrowth\Steps;
use App\Support\PlatformInbox\Consents;
use App\Support\PlatformMail;
use App\Support\PlatformRules;
use App\Support\Subscriptions;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/crecer.php';

const CA = '/api/admin/platform-automations';

function cgTrial(object $test, int $days = 14): object
{
    $co = (fn () => $this->company(['trial' => true]))->call($test);
    DB::table('subscriptions')->where('tenant_id', $co->tenant->id)->update(['trial_ends_at' => now()->addDays($days), 'ends_at' => now()->addDays($days), 'starts_at' => now(), 'created_at' => now()]);
    Subscriptions::forget($co->tenant->id);

    return $co;
}

it('todas las plantillas listas para usar son válidas y nacen apagadas', function () {
    $ana = crmUser();
    foreach (Recipes::keys() as $key) {
        $recipe = Recipes::get($key);
        expect(Steps::blocker(Steps::clean($recipe['trigger'], $recipe['steps'])))->toBeNull();
        cbAs($this, $ana)->postJson(CA, ['recipe' => $key])->assertCreated()->assertJsonPath('active', false);
    }
    $out = cbAs($this, $ana)->getJson(CA)->assertOk();
    expect($out->json('items'))->toHaveCount(count(Recipes::keys()))->and($out->json('summary.active'))->toBe(0)->and($out->json('month_cost'))->toBe('0');
});

it('con los envíos apagados no se enciende ninguna', function () {
    $ana = crmUser();
    $id = cgFlow($this, $ana, 'trial', false);
    cbAs($this, $ana)->putJson(CA . "/{$id}", ['active' => true])->assertUnprocessable();
});

it('no se enciende sin mensaje, con el correo vacío, con una plantilla sin aprobar ni si otra ya empieza igual', function () {
    cgOn();
    cbConnect(false);
    cbSimulate([['status' => 'PENDING'] + cbTemplate('revision')]);
    $ana = crmUser();
    $id = cbAs($this, $ana)->postJson(CA, ['name' => 'Prueba', 'trigger_event' => 'trial_started'])->assertCreated()->json('id');
    $try = fn (array $steps) => cbAs($this, $ana)->putJson(CA . "/{$id}", ['steps' => $steps, 'active' => true]);
    $try([])->assertUnprocessable();
    $try([['type' => 'send', 'channel' => 'email', 'purpose' => 'notice', 'subject' => 'Hola', 'body' => '']])->assertUnprocessable();
    $try([['type' => 'send', 'channel' => 'whatsapp', 'purpose' => 'notice', 'template' => ['name' => 'revision', 'language' => 'es', 'params' => ['Nombre']]]])->assertUnprocessable();
    $try(array_fill(0, 13, ['type' => 'wait', 'mode' => 'for', 'minutes' => 5]))->assertUnprocessable();
    cgFlow($this, $ana, 'trial');
    $try([['type' => 'send', 'channel' => 'email', 'purpose' => 'notice', 'subject' => 'Hola', 'body' => 'Qué tal']])->assertUnprocessable();
});

it('acompaña la prueba paso a paso y se detiene cuando paga', function () {
    cgOn();
    $ana = crmUser();
    $before = cgTrial($this);
    $this->travel(5)->minutes();
    $id = cgFlow($this, $ana, 'trial');
    $this->travel(5)->minutes();
    $co = cgTrial($this);
    cgTick();
    expect(cgRuns($id))->toHaveCount(1)->and(cgRuns($id)[0]->subject_id)->toBe($co->tenant->id)->and(cgOutbox())->toHaveCount(1)->and(cgOutbox()[0]['to'] ?? '')->toBe($co->owner->email);
    cgTick();
    expect(cgOutbox())->toBe([]);
    $this->travel(73)->hours();
    cgTick();
    expect(cgOutbox())->toHaveCount(1);
    $sub = Subscriptions::latest($co->tenant->id);
    DB::table('plan_payments')->insert(['tenant_id' => $co->tenant->id, 'subscription_id' => $sub->id, 'plan_id' => $sub->plan_id, 'billing_cycle' => 'monthly', 'kind' => 'link', 'status' => 'paid', 'amount' => 100, 'currency' => 'PEN', 'provider' => 'simulated', 'paid_at' => now()]);
    $this->travel(5)->days();
    cgTick();
    expect(cgOutbox())->toBe([])->and(cgRuns($id)[0]->status)->toBe('stopped')->and(cgRuns($id)[0]->stop_reason)->toBe('paid')
        ->and(DB::table('platform_automation_runs')->where('subject_id', $before->tenant->id)->count())->toBe(0);
});

it('recuerda la demostración el día anterior y una hora antes, y si cambia de hora no se duplica', function () {
    cgOn();
    $ana = crmUser();
    $id = cgFlow($this, $ana, 'demo');
    $this->travel(1)->minutes();
    $lead = cgLead(1, false);
    DB::table('web_leads')->where('id', $lead)->update(['demo_at' => now()->addDays(3), 'updated_at' => now()]);
    cgTick();
    expect(cgOutbox())->toBe([]);
    DB::table('web_leads')->where('id', $lead)->update(['demo_at' => now()->addDays(4), 'updated_at' => now()->addSecond()]);
    $this->travel(1)->minutes();
    cgTick();
    expect(cgRuns($id))->toHaveCount(2);
    $this->travel(3)->days();
    cgTick();
    expect(cgOutbox())->toHaveCount(1)->and(cgRuns($id)->pluck('stop_reason')->filter()->values()->all())->toBe(['demo_changed']);
    $this->travel(23)->hours();
    cgTick();
    expect(cgOutbox())->toHaveCount(1)->and(DB::table('platform_messages')->where('automation_id', $id)->where('status', 'sent')->count())->toBe(2);
});

it('el aviso del interesado sin respuesta es para el equipo, no para el interesado', function () {
    cgOn();
    $ana = crmUser();
    $id = cgFlow($this, $ana, 'lead_unanswered');
    $this->travel(1)->minutes();
    $lead = cgLead(1, false, ['source' => 'contact']);
    cgTick();
    expect(cgRuns($id))->toHaveCount(0);
    $this->travel(121)->minutes();
    cgTick();
    expect(DB::table('web_lead_tasks')->where('lead_id', $lead)->count())->toBe(1)->and(cgOutbox())->toBe([])
        ->and(DB::table('user_notifications')->where('user_id', $ana->id)->where('entity_id', $lead)->count())->toBe(1);
});

it('una promoción automática pide permiso y no pasa de una por semana', function () {
    cgOn();
    $ana = crmUser();
    $yes = $this->company();
    $no = $this->company();
    DB::table('subscriptions')->whereIn('tenant_id', [$yes->tenant->id, $no->tenant->id])->update(['status' => 'active', 'ends_at' => now()->addDays(60)]);
    Consents::set('email', $yes->owner->email, true, 'test');
    $id = cgFlow($this, $ana, 'idle');
    DB::table('users')->whereIn('id', [$yes->owner->id, $no->owner->id])->update(['last_login_at' => now()->subDays(7)->addMinute()]);
    $this->travel(3)->minutes();
    cgTick();
    expect(cgOutbox())->toHaveCount(1)->and(cgRuns($id)->firstWhere('subject_id', $no->tenant->id)->stop_reason)->toBe('no_permission');
    DB::table('users')->where('id', $yes->owner->id)->update(['last_login_at' => now()->subDays(7)->addMinutes(2)]);
    $this->travel(3)->minutes();
    cgTick();
    expect(cgOutbox())->toBe([])->and(cgRuns($id)->where('subject_id', $yes->tenant->id)->where('status', 'waiting'))->toHaveCount(1);
});

it('el cobro fallido no avisa dos veces: con la automatización encendida calla el correo de siempre', function () {
    $ana = crmUser();
    $co = $this->company();
    $sub = fn () => \App\Models\Subscription::with('plan')->where('tenant_id', $co->tenant->id)->latest('created_at')->first();
    $sub()->update(['status' => 'active', 'ends_at' => now()->subDays(1), 'last_charge_failed_at' => now()]);
    Subscriptions::forget($co->tenant->id);
    PlatformMail::$outbox = [];
    Dunning::remind($sub(), 1);
    expect(cgOutbox())->toHaveCount(1);

    cgOn();
    $id = cgFlow($this, $ana, 'payment_failed');
    $this->travel(1)->minutes();
    $sub()->update(['last_charge_failed_at' => now()]);
    PlatformMail::$outbox = [];
    Dunning::remind($sub(), 2);
    expect(cgOutbox())->toBe([])->and(DB::table('user_notifications')->where('tenant_id', $co->tenant->id)->where('type', 'subscription.overdue')->count())->toBeGreaterThan(1);
    $this->travel(61)->minutes();
    cgTick();
    expect(cgOutbox())->toHaveCount(1)->and(cgRuns($id))->toHaveCount(1);
    PlatformMail::$outbox = [];
    Dunning::remind($sub(), 3);
    expect(cgOutbox())->toBe([]);
    PlatformRules::save(['overdue_replaces' => 'first']);
    Dunning::remind($sub(), 1, true);
    expect(cgOutbox())->toBe([]);
    Dunning::remind($sub(), 3);
    expect(cgOutbox())->toHaveCount(1);

    cbAs($this, $ana)->putJson(CA . "/{$id}", ['active' => false])->assertOk();
    PlatformMail::$outbox = [];
    Dunning::remind($sub(), 4);
    expect(cgOutbox())->toHaveCount(1);
});

it('la prueba que termina tampoco avisa dos veces por correo', function () {
    $ana = crmUser();
    $co = cgTrial($this, 3);
    expect(PlatformFlows::coversNotice('subscription.ending', $co->tenant->id))->toBeFalse();
    cgOn();
    cgFlow($this, $ana, 'trial_ending');
    $this->travel(1)->minutes();
    $other = cgTrial($this, 3);
    expect(PlatformFlows::coversNotice('subscription.ending', $other->tenant->id))->toBeTrue()
        ->and(PlatformFlows::coversNotice('subscription.locked', $other->tenant->id))->toBeFalse();
    DueNotices::subscription($other->tenant->fresh());
    expect(DB::table('user_notifications')->where('tenant_id', $other->tenant->id)->where('type', 'subscription.ending')->exists())->toBeTrue();
});

it('apagarla saca a quienes estaban adentro y lo que faltaba no sale', function () {
    cgOn();
    $ana = crmUser();
    $id = cgFlow($this, $ana, 'trial');
    $this->travel(1)->minutes();
    cgTrial($this);
    cgTick();
    cbAs($this, $ana)->putJson(CA . "/{$id}", ['active' => false])->assertOk()->assertJsonPath('inside', 0);
    expect(cgRuns($id)[0]->stop_reason)->toBe('rule_off');
    $this->travel(4)->days();
    cgTick();
    expect(cgOutbox())->toBe([]);
});

it('cada quien sigue con los pasos con los que entró', function () {
    cgOn();
    $ana = crmUser();
    $id = cgFlow($this, $ana, 'trial');
    $this->travel(1)->minutes();
    cgTrial($this);
    cgTick();
    cbAs($this, $ana)->putJson(CA . "/{$id}", ['steps' => [['type' => 'send', 'channel' => 'email', 'purpose' => 'notice', 'subject' => 'Nuevo', 'body' => 'Texto nuevo']], 'active' => true])->assertOk();
    $this->travel(73)->hours();
    cgTick();
    expect(cgOutbox())->toHaveCount(1)->and(cgOutbox()[0]['subject'])->toStartWith('¿Te ayudamos');
});
