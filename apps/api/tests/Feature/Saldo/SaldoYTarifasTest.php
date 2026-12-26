<?php

use App\Exceptions\WalletException;
use App\Support\MessageRates;
use App\Support\MessageWallet;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    $this->co = $this->company();
    $this->tenantId = $this->co->tenant->id;
    saldoPlanEmails(self::PLAN_EMPRESARIAL, 0);
    saldoOn();
    $this->tenant = saldoFresh($this->tenantId);
});

it('deja las tarifas, los topes y el complemento iniciales, con el interruptor apagado de fábrica', function () {
    expect(\App\Models\PlatformSetting::DEFAULTS['growth.wallet'])->toBeFalse()
        ->and(DB::table('platform_message_rates')->count())->toBe(5)
        ->and((string) MessageRates::current('email', 'marketing')->price)->toBe('0.0200')
        ->and((string) MessageRates::current('whatsapp', 'marketing')->price)->toBe('0.0000')
        ->and(DB::table('saas_plans')->where('slug', 'esencial')->value('limits'))->toContain('"campaign_emails_platform_month": 500')
        ->and(DB::table('saas_addons')->where('code', 'crece')->value('status'))->toBe('inactive')
        ->and(json_decode(DB::table('saas_addons')->where('code', 'crece')->value('module_keys'), true))->toBe(['marketing', 'automations'])
        ->and(DB::table('saas_addons')->where('code', 'whatsapp-500')->value('status'))->toBe('inactive');
});

it('apagado no deja apartar nada', function () {
    saldoCredit($this->tenantId, '10');
    saldoOn(false);

    expect(fn () => MessageWallet::reserve($this->tenant, 'email', 'marketing', 1))->toThrow(WalletException::class, MessageWallet::OFF_TEXT);
    saldoCuadra($this->tenantId);
});

it('aparta, cobra una sola vez y suelta sin descuadrar', function () {
    saldoCredit($this->tenantId, '1');
    $made = MessageWallet::reserve($this->tenant, 'email', 'marketing', 3);
    expect(MessageWallet::available($this->tenantId))->toBe('0.9400')->and((string) saldoWallet($this->tenantId)->balance)->toBe('1.0000');
    saldoCuadra($this->tenantId);

    [$a, $b, $c] = $made['charges'];
    expect(MessageWallet::settle($a, 'prov-1'))->toBeTrue()
        ->and(MessageWallet::settle($a, 'prov-1'))->toBeFalse()
        ->and(MessageWallet::release($a))->toBeFalse()
        ->and(MessageWallet::release($b, 'El proveedor falló'))->toBeTrue()
        ->and(MessageWallet::settle($b))->toBeFalse()
        ->and(MessageWallet::free($c))->toBeTrue()
        ->and((string) saldoWallet($this->tenantId)->balance)->toBe('0.9800')
        ->and((string) saldoWallet($this->tenantId)->reserved)->toBe('0.0000')
        ->and(DB::table('message_wallet_moves')->where('tenant_id', $this->tenantId)->where('kind', 'charge')->count())->toBe(1);
    saldoCuadra($this->tenantId);
});

it('cobrar o soltar funciona igual cuando la tarea corre con el contexto de otra empresa', function () {
    saldoCredit($this->tenantId, '1');
    $id = MessageWallet::reserve($this->tenant, 'email', 'marketing', 1)['charges'][0];
    expect(MessageWallet::settle($id))->toBeTrue();
    saldoCuadra($this->tenantId);
});

it('usa primero los correos incluidos y el resto sale del saldo', function () {
    saldoPlanEmails(self::PLAN_EMPRESARIAL, 2);
    $tenant = saldoFresh($this->tenantId);
    saldoCredit($this->tenantId, '1');
    $made = MessageWallet::reserve($tenant, 'email', 'marketing', 5);

    expect($made['quote'])->toMatchArray(['billing' => 'wallet', 'included' => 2, 'to_pay' => 3, 'total' => '0.0600'])
        ->and(MessageWallet::quote($tenant, 'email', 'marketing', 1)['included'])->toBe(0)
        ->and(DB::table('message_charges')->where('status', 'included')->count())->toBe(2);
    saldoCuadra($this->tenantId);

    $included = DB::table('message_charges')->where('status', 'included')->value('id');
    MessageWallet::release($included, 'No salió');
    expect(MessageWallet::quote($tenant, 'email', 'marketing', 1)['included'])->toBe(1);
});

it('sin saldo suficiente dice cuánto falta y no aparta nada', function () {
    saldoCredit($this->tenantId, '0.05');

    try {
        MessageWallet::reserve($this->tenant, 'email', 'marketing', 10);
        $this->fail('Debió avisar que falta saldo.');
    } catch (WalletException $e) {
        expect($e->reason)->toBe(WalletException::SHORT)->and($e->quote['missing'])->toBe('0.1500')
            ->and($e->render()->getStatusCode())->toBe(422);
    }

    expect(DB::table('message_charges')->count())->toBe(0);
    saldoCuadra($this->tenantId);
});

it('un cambio de tarifa conserva el precio de lo apartado y pide confirmar el nuevo total', function () {
    saldoCredit($this->tenantId, '1');
    $seen = MessageWallet::quote($this->tenant, 'email', 'marketing', 2);
    $id = MessageWallet::reserve($this->tenant, 'email', 'marketing', 1)['charges'][0];
    expect(fn () => MessageRates::save(['channel' => 'email', 'category' => 'marketing', 'cost' => '0.004', 'price' => '0.03']))->toThrow(ValidationException::class, '7 días antes');
    MessageRates::save(['channel' => 'email', 'category' => 'marketing', 'cost' => '0.004', 'price' => '0.03', 'valid_from' => now()->addDays(7)->toIso8601String()]);
    expect(DB::table('user_notifications')->where('type', 'wallet.price')->count())->toBe(1)
        ->and((string) MessageRates::current('email', 'marketing')->price)->toBe('0.0200');
    $this->travel(8)->days();

    try {
        MessageWallet::reserve($this->tenant, 'email', 'marketing', 2, ['expected_total' => $seen['total']]);
        $this->fail('Debió pedir confirmar.');
    } catch (WalletException $e) {
        expect($e->render()->getStatusCode())->toBe(409)->and($e->quote['total'])->toBe('0.0600');
    }

    MessageWallet::settle($id);
    expect((string) saldoWallet($this->tenantId)->balance)->toBe('0.9800');
    saldoCuadra($this->tenantId);
});

it('ningún WhatsApp descuenta saldo, y lo que Meta no cobra queda sin costo', function () {
    saldoCredit($this->tenantId, '1');

    foreach (['marketing', 'utility', 'service', 'authentication'] as $category) {
        $made = MessageWallet::reserve($this->tenant, 'whatsapp', $category, 2);
        expect($made['quote']['billing'])->toBe('meta')->and($made['quote']['approximate'])->toBeTrue()->and($made['quote']['to_pay'])->toBe(0);
        MessageWallet::settle($made['charges'][0], 'wamid-' . $category);
        MessageWallet::free($made['charges'][1]);
        expect(DB::table('message_charges')->where('id', $made['charges'][1])->value('status'))->toBe('free');
    }

    expect((string) saldoWallet($this->tenantId)->balance)->toBe('1.0000')
        ->and(DB::table('message_wallet_moves')->where('kind', 'charge')->count())->toBe(0)
        ->and(DB::table('message_charges')->where('channel', 'whatsapp')->where('status', 'external')->count())->toBe(4);
    saldoCuadra($this->tenantId);
});

it('suelta lo apartado hace más de 72 horas y nada antes', function () {
    saldoCredit($this->tenantId, '1');
    MessageWallet::reserve($this->tenant, 'email', 'marketing', 2);
    $this->travel(71)->hours();
    $this->artisan('wallet:release')->assertSuccessful();
    expect(MessageWallet::available($this->tenantId))->toBe('0.9600');
    $this->travel(2)->hours();
    $this->artisan('wallet:release')->assertSuccessful();
    expect(MessageWallet::available($this->tenantId))->toBe('1.0000');
    saldoCuadra($this->tenantId);
});

it('no deja modificar movimientos ni dejar el saldo por debajo de lo apartado', function () {
    saldoCredit($this->tenantId, '1');
    expect(fn () => DB::transaction(fn () => DB::table('message_wallet_moves')->update(['amount' => 5])))->toThrow(QueryException::class, 'no se modifican')
        ->and(fn () => MessageWallet::adjust($this->tenantId, 'adjust', '-2', 'Corrección de prueba', $this->co->owner->id))->toThrow(ValidationException::class)
        ->and(fn () => MessageWallet::adjust($this->tenantId, 'adjust', '-1', 'no', $this->co->owner->id))->toThrow(ValidationException::class);
    MessageWallet::adjust($this->tenantId, 'adjust', '-0.5', 'Corrección de prueba', $this->co->owner->id);
    expect((string) saldoWallet($this->tenantId)->balance)->toBe('0.5000');
    saldoCuadra($this->tenantId);
});

it('avisa una vez al cruzar el límite y otra al llegar a cero, y de nuevo tras recargar', function () {
    DB::table('message_wallets')->where('tenant_id', $this->tenantId)->update(['low_alert_at' => '0.50']);
    saldoCredit($this->tenantId, '0.60');
    DB::table('message_wallets')->where('tenant_id', $this->tenantId)->update(['low_alert_at' => '0.50']);
    $avisos = fn (string $type) => DB::table('user_notifications')->where('tenant_id', $this->tenantId)->where('type', $type)->count();
    MessageWallet::reserve($this->tenant, 'email', 'marketing', 6);
    MessageWallet::reserve($this->tenant, 'email', 'marketing', 6);
    expect($avisos('wallet.low'))->toBe(1)->and($avisos('wallet.empty'))->toBe(0);
    MessageWallet::reserve($this->tenant, 'email', 'marketing', 18);
    expect($avisos('wallet.empty'))->toBe(1);
    saldoCredit($this->tenantId, '0.60');
    MessageWallet::reserve($this->tenant, 'email', 'marketing', 10);
    expect($avisos('wallet.low'))->toBe(2);
    saldoCuadra($this->tenantId);
});

it('una empresa suspendida no envía y conserva su saldo', function () {
    saldoCredit($this->tenantId, '1');
    $this->tenant->update(['status' => 'suspended']);
    expect(fn () => MessageWallet::reserve(saldoFresh($this->tenantId), 'email', 'marketing', 1))->toThrow(WalletException::class, 'se conserva')
        ->and(MessageWallet::available($this->tenantId))->toBe('1.0000');
});

it('no guarda un precio que pierde dinero sin confirmarlo, ni cobra WhatsApp', function () {
    $this->travel(1)->minutes();
    expect(fn () => MessageRates::save(['channel' => 'email', 'category' => 'marketing', 'cost' => '0.02', 'price' => '0.02']))->toThrow(ValidationException::class);
    MessageRates::save(['channel' => 'email', 'category' => 'marketing', 'cost' => '0.02', 'price' => '0.02', 'accept_loss' => true]);
    $wa = MessageRates::save(['channel' => 'whatsapp', 'category' => 'marketing', 'cost' => '0.25', 'price' => '9']);
    expect((string) $wa->price)->toBe('0.0000')->and(DB::table('platform_message_rates')->count())->toBe(7);
});

it('comprueba el cuadre y avisa sin corregir', function () {
    saldoCredit($this->tenantId, '1');
    $this->artisan('wallet:check')->assertSuccessful();
    DB::table('message_wallets')->where('tenant_id', $this->tenantId)->update(['balance' => 3]);
    $this->artisan('wallet:check')->assertFailed();
    expect((string) saldoWallet($this->tenantId)->balance)->toBe('3.0000');
});
