<?php

use App\Jobs\RunBackup;
use App\Jobs\RunRestore;
use App\Models\Backup;
use App\Models\User;
use App\Support\Backups\PlatformBackups;
use App\Support\Backups\TenantBackups;
use App\Support\Files;
use App\Support\Rls;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once dirname(__DIR__) . '/Rls/helpers.php';

beforeEach(function () {
    Storage::fake('local');
    $this->co = $this->company(['name' => 'Salón Aurora']);
    $this->admin = plAdmin();
});

afterEach(function () {
    superRole();
    Rls::clear();
});

function plAdmin(string $rol = 'admin'): User
{
    $usuario = User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Gerente', 'last_name' => 'Plataforma', 'email' => 'gerente.' . Str::lower(Str::random(5)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);

    if ($rol === 'soporte') {
        DB::table('user_roles')->insert(['tenant_id' => null, 'user_id' => $usuario->id, 'role_id' => DB::table('roles')->where('slug', 'saas_support')->value('id')]);
    }

    return $usuario;
}

function plRespaldoListo(string $tenantId, string $kind = 'manual', ?Carbon\Carbon $fecha = null, string $estado = 'ready'): Backup
{
    $id = (string) Str::uuid();
    $carpeta = "backups/{$tenantId}/{$id}";
    $conArchivos = $estado === 'ready';

    if ($conArchivos) {
        Files::disk()->put("{$carpeta}/data.json.gz.enc", 'x');
        Files::disk()->put("{$carpeta}/datos.xlsx", 'x');
    }

    DB::table('backups')->insert([
        'id' => $id, 'scope' => 'tenant', 'tenant_id' => $tenantId, 'kind' => $kind, 'status' => $estado,
        'path' => $conArchivos ? "{$carpeta}/data.json.gz.enc" : null, 'excel_path' => $conArchivos ? "{$carpeta}/datos.xlsx" : null,
        'size_bytes' => 4404019, 'schema_migrations' => json_encode([]),
        'created_at' => $fecha ?? now(), 'updated_at' => $fecha ?? now(),
    ]);

    return Backup::withoutGlobalScopes()->find($id);
}

function plRespaldar(User $admin, bool $restaurando = true): Backup
{
    $backup = PlatformBackups::request($admin, 'manual', false);
    PlatformBackups::execute($backup->id);
    expect(DB::table('backups')->where('id', $backup->id)->value('status'))->toBe('ready');

    if ($restaurando) {
        DB::table('backups')->where('id', $backup->id)->update(['status' => 'restoring', 'created_at' => now()->subMinutes(5), 'updated_at' => now()]);
    }

    return Backup::withoutGlobalScopes()->find($backup->id);
}

function plLeer(Backup $backup): array
{
    return json_decode((string) gzdecode(Crypt::decryptString((string) Files::disk()->get($backup->path))), true);
}

function plReescribir(Backup $backup, callable $cambio): void
{
    $json = json_encode($cambio(plLeer($backup)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    Files::disk()->put($backup->path, Crypt::encryptString((string) gzencode($json, 6)));
}

function plEstadoPagado(): string
{
    return (string) DB::table('statuses')->whereNull('tenant_id')->where('slug', 'paid')
        ->whereIn('module_id', DB::table('status_modules')->where('name', 'payments')->pluck('id'))->value('id');
}

function plCobro(object $co, float $monto, string $referencia, int $numero = 7): string
{
    $id = (string) Str::uuid();
    DB::table('subscription_invoices')->insert([
        'id' => $id, 'subscription_id' => DB::table('subscriptions')->where('tenant_id', $co->tenant->id)->value('id'),
        'tenant_id' => $co->tenant->id, 'status_id' => plEstadoPagado(), 'amount' => $monto, 'currency' => 'PEN',
        'billing_reason' => 'manual', 'invoice_date' => now(), 'paid_at' => now(), 'external_invoice_id' => $referencia,
        'doc_type' => 'boleta', 'serie' => 'B001', 'number' => $numero, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

function plPlan(string $nombre): string
{
    $id = (string) Str::uuid();
    DB::table('saas_plans')->insert([
        'id' => $id, 'name' => $nombre, 'slug' => Str::slug($nombre) . '-' . Str::lower(Str::random(4)),
        'price_monthly' => 49, 'price_yearly' => 490, 'currency' => 'PEN', 'status' => 'active',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

function plHojas(string $contenido): array
{
    $archivo = tempnam(sys_get_temp_dir(), 'xl');
    file_put_contents($archivo, $contenido);
    $zip = new ZipArchive();
    $zip->open($archivo);
    preg_match_all('/<sheet name="([^"]+)"/', (string) $zip->getFromName('xl/workbook.xml'), $nombres);
    $hojas = [];

    foreach ($nombres[1] as $i => $nombre) {
        $xml = (string) $zip->getFromName('xl/worksheets/sheet' . ($i + 1) . '.xml');
        preg_match_all('/<row [^>]*>(.*?)<\/row>/s', $xml, $filas);
        $hojas[html_entity_decode($nombre, ENT_QUOTES | ENT_XML1)] = array_map(function ($fila) {
            preg_match_all('/<(?:t[^>]*|v)>(.*?)<\/(?:t|v)>/s', $fila, $celdas);

            return array_map(fn ($c) => html_entity_decode($c, ENT_QUOTES | ENT_XML1), $celdas[1]);
        }, $filas[1]);
    }

    $zip->close();
    unlink($archivo);

    return $hojas;
}

it('restaurar la plataforma devuelve un plan borrado y el precio de antes', function () {
    $plan = plPlan('Plan Aurora');
    $otro = plPlan('Plan Cambiado');
    $respaldo = plRespaldar($this->admin);

    DB::table('saas_plans')->where('id', $plan)->delete();
    DB::table('saas_plans')->where('id', $otro)->update(['price_monthly' => 999]);

    $resultado = PlatformBackups::restore($respaldo, $this->admin);

    expect($resultado['restored'])->toBeTrue()
        ->and($resultado['error'])->toBeNull()
        ->and(DB::table('saas_plans')->where('id', $plan)->value('name'))->toBe('Plan Aurora')
        ->and(money(DB::table('saas_plans')->where('id', $otro)->value('price_monthly')))->toBe(49.0)
        ->and(DB::table('backups')->where('id', $respaldo->id)->value('status'))->toBe('ready')
        ->and(DB::table('backups')->where('id', $respaldo->id)->value('restored_at'))->not->toBeNull();
});

it('un plan creado después y sin uso se quita; uno con suscripciones se queda', function () {
    $respaldo = plRespaldar($this->admin);
    $libre = plPlan('Plan Nuevo Libre');
    $enUso = plPlan('Plan Nuevo En Uso');
    DB::table('subscriptions')->where('tenant_id', $this->co->tenant->id)->update(['plan_id' => $enUso]);

    $resultado = PlatformBackups::restore($respaldo, $this->admin);

    expect($resultado['restored'])->toBeTrue()
        ->and(DB::table('saas_plans')->where('id', $libre)->exists())->toBeFalse()
        ->and(DB::table('saas_plans')->where('id', $enUso)->exists())->toBeTrue();
});

it('no borra una empresa creada después: solo devuelve el estado de las que ya existían', function () {
    $respaldo = plRespaldar($this->admin);

    DB::table('tenants')->where('id', $this->co->tenant->id)->update(['status' => 'suspended', 'suspension_reason' => 'Falta de pago']);
    $nueva = $this->company(['name' => 'Spa Después']);
    DB::table('tenants')->where('id', $nueva->tenant->id)->update(['status' => 'suspended']);
    $suscripcionNueva = DB::table('subscriptions')->where('tenant_id', $nueva->tenant->id)->first();
    $clientes = DB::table('customers')->where('tenant_id', $this->co->tenant->id)->count();

    $resultado = PlatformBackups::restore($respaldo, $this->admin);

    expect($resultado['restored'])->toBeTrue()
        ->and(DB::table('tenants')->where('id', $this->co->tenant->id)->value('status'))->toBe('active')
        ->and(DB::table('tenants')->where('id', $this->co->tenant->id)->value('suspension_reason'))->toBeNull()
        ->and(DB::table('tenants')->where('id', $nueva->tenant->id)->value('status'))->toBe('suspended')
        ->and(DB::table('subscriptions')->where('tenant_id', $nueva->tenant->id)->first()->plan_id)->toBe($suscripcionNueva->plan_id)
        ->and(DB::table('customers')->where('tenant_id', $this->co->tenant->id)->count())->toBe($clientes);
});

it('la suscripción vuelve a como estaba pero no la tarjeta guardada', function () {
    DB::table('subscriptions')->where('tenant_id', $this->co->tenant->id)->update(['status' => 'active', 'card_brand' => 'visa', 'card_last4' => '4242']);
    $respaldo = plRespaldar($this->admin);

    DB::table('subscriptions')->where('tenant_id', $this->co->tenant->id)->update(['status' => 'canceled', 'canceled_at' => now(), 'card_brand' => 'mastercard', 'card_last4' => '1111']);

    PlatformBackups::restore($respaldo, $this->admin);

    $suscripcion = DB::table('subscriptions')->where('tenant_id', $this->co->tenant->id)->first();
    expect($suscripcion->status)->toBe('active')
        ->and($suscripcion->card_brand)->toBe('mastercard')
        ->and($suscripcion->card_last4)->toBe('1111');
});

it('un pago de plan que entró después se conserva y aparece en kept_payments', function () {
    plCobro($this->co, 59, 'OP-ANTES', 6);
    $respaldo = plRespaldar($this->admin);
    $despues = plCobro($this->co, 118, 'OP-DESPUES', 7);
    $vence = now()->addDays(30)->startOfSecond();
    DB::table('subscriptions')->where('tenant_id', $this->co->tenant->id)->update(['status' => 'active', 'ends_at' => $vence]);

    $resultado = PlatformBackups::restore($respaldo, $this->admin);

    expect($resultado['restored'])->toBeTrue()
        ->and(DB::table('subscription_invoices')->where('id', $despues)->exists())->toBeTrue()
        ->and($resultado['kept_payments'])->toHaveCount(1)
        ->and($resultado['kept_payments'][0]['company'])->toBe('Salón Aurora')
        ->and($resultado['kept_payments'][0]['amount'])->toBe(118.0)
        ->and($resultado['kept_payments'][0]['currency'])->toBe('PEN')
        ->and($resultado['kept_payments'][0]['reference'])->toContain('B001-00000007')
        ->and($resultado['kept_payments'][0]['date'])->not->toBeNull()
        ->and($resultado['kept_subscriptions'])->toBe(1)
        ->and(DB::table('subscriptions')->where('tenant_id', $this->co->tenant->id)->value('status'))->toBe('active')
        ->and(Carbon\Carbon::parse(DB::table('subscriptions')->where('tenant_id', $this->co->tenant->id)->value('ends_at'))->equalTo($vence))->toBeTrue();
});

it('un cobro de plan por tarjeta o transferencia pagado después también se conserva', function () {
    $respaldo = plRespaldar($this->admin);
    $id = (string) Str::uuid();
    DB::table('plan_payments')->insert([
        'id' => $id, 'tenant_id' => $this->co->tenant->id, 'subscription_id' => DB::table('subscriptions')->where('tenant_id', $this->co->tenant->id)->value('id'),
        'plan_id' => TestCaseConstantes::EMPRESARIAL, 'billing_cycle' => 'monthly', 'kind' => 'transfer', 'status' => 'paid', 'amount' => 149, 'currency' => 'PEN',
        'provider' => 'manual', 'operation_number' => 'YAPE-555', 'paid_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $pendiente = (string) Str::uuid();
    DB::table('plan_payments')->insert([
        'id' => $pendiente, 'tenant_id' => $this->co->tenant->id, 'subscription_id' => DB::table('subscriptions')->where('tenant_id', $this->co->tenant->id)->value('id'),
        'plan_id' => TestCaseConstantes::EMPRESARIAL, 'billing_cycle' => 'monthly', 'kind' => 'link', 'status' => 'pending', 'amount' => 149, 'currency' => 'PEN',
        'provider' => 'culqi', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $resultado = PlatformBackups::restore($respaldo, $this->admin);

    expect(DB::table('plan_payments')->whereIn('id', [$id, $pendiente])->count())->toBe(2)
        ->and(collect($resultado['kept_payments'])->pluck('reference')->all())->toContain('YAPE-555')
        ->and($resultado['kept_payments'])->toHaveCount(1);
});

it('un pago que estaba pendiente y se pagó después no vuelve a pendiente', function () {
    $id = (string) Str::uuid();
    DB::table('plan_payments')->insert([
        'id' => $id, 'tenant_id' => $this->co->tenant->id, 'subscription_id' => DB::table('subscriptions')->where('tenant_id', $this->co->tenant->id)->value('id'),
        'plan_id' => TestCaseConstantes::EMPRESARIAL, 'billing_cycle' => 'monthly', 'kind' => 'link', 'status' => 'pending', 'amount' => 149, 'currency' => 'PEN',
        'provider' => 'culqi', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $respaldo = plRespaldar($this->admin);
    DB::table('plan_payments')->where('id', $id)->update(['status' => 'paid', 'paid_at' => now()]);

    PlatformBackups::restore($respaldo, $this->admin);

    expect(DB::table('plan_payments')->where('id', $id)->value('status'))->toBe('paid');
});

it('un pago que se perdió vuelve desde el respaldo', function () {
    $perdido = plCobro($this->co, 59, 'OP-PERDIDO', 3);
    $respaldo = plRespaldar($this->admin);
    DB::table('subscription_invoices')->where('id', $perdido)->delete();

    $resultado = PlatformBackups::restore($respaldo, $this->admin);

    expect(DB::table('subscription_invoices')->where('id', $perdido)->exists())->toBeTrue()
        ->and($resultado['kept_payments'])->toBe([]);
});

it('los cupones se devuelven pero el contador de usos nunca baja', function () {
    $cupon = (string) Str::uuid();
    DB::table('saas_coupons')->insert(['id' => $cupon, 'code' => 'AURORA10', 'percent_off' => 10, 'months' => 3, 'max_uses' => 10, 'used' => 2, 'active' => true]);
    $respaldo = plRespaldar($this->admin);
    DB::table('saas_coupons')->where('id', $cupon)->update(['used' => 5, 'active' => false, 'percent_off' => 50]);

    PlatformBackups::restore($respaldo, $this->admin);

    $fila = DB::table('saas_coupons')->where('id', $cupon)->first();
    expect((int) $fila->used)->toBe(5)
        ->and((bool) $fila->active)->toBeTrue()
        ->and(money($fila->percent_off))->toBe(10.0);
});

it('la numeración de comprobantes de la plataforma nunca baja', function () {
    DB::table('saas_invoice_series')->updateOrInsert(['doc_type' => 'boleta', 'serie' => 'B001'], ['next_number' => 10]);
    $respaldo = plRespaldar($this->admin);
    DB::table('saas_invoice_series')->where('doc_type', 'boleta')->where('serie', 'B001')->update(['next_number' => 25]);

    PlatformBackups::restore($respaldo, $this->admin);

    expect((int) DB::table('saas_invoice_series')->where('doc_type', 'boleta')->where('serie', 'B001')->value('next_number'))->toBe(25);
});

it('la configuración de la consola vuelve a como estaba', function () {
    DB::table('platform_settings')->updateOrInsert(['key' => 'product_name'], ['value' => json_encode('CitasPro360')]);
    $respaldo = plRespaldar($this->admin);
    DB::table('platform_settings')->where('key', 'product_name')->update(['value' => json_encode('Otro nombre')]);
    DB::table('platform_settings')->insert(['key' => 'ajuste_nuevo', 'value' => json_encode(true)]);

    PlatformBackups::restore($respaldo, $this->admin);

    expect(json_decode((string) DB::table('platform_settings')->where('key', 'product_name')->value('value'), true))->toBe('CitasPro360')
        ->and(DB::table('platform_settings')->where('key', 'ajuste_nuevo')->exists())->toBeFalse();
});

it('las claves de las pasarelas no se guardan ni se restauran: se conservan las de hoy', function () {
    $correo = (string) Str::uuid();
    $culqi = (string) Str::uuid();
    DB::table('platform_integrations')->insert([
        ['id' => $correo, 'kind' => 'email', 'provider' => 'smtp', 'mode' => 'live', 'credentials' => Crypt::encryptString('{"password":"clave-vieja"}'), 'settings' => json_encode(['from' => 'a@a.test']), 'status' => 'active'],
        ['id' => $culqi, 'kind' => 'payments', 'provider' => 'culqi', 'mode' => 'live', 'credentials' => Crypt::encryptString('{"secret":"sk_viejo"}'), 'settings' => json_encode([]), 'status' => 'active'],
    ]);
    $respaldo = plRespaldar($this->admin);

    $guardado = plLeer($respaldo);
    expect(json_encode($guardado))->not->toContain('credentials')->not->toContain('clave-vieja');

    $nuevas = Crypt::encryptString('{"secret":"sk_rotada"}');
    DB::table('platform_integrations')->where('id', $culqi)->update(['credentials' => $nuevas, 'mode' => 'sandbox']);
    DB::table('platform_integrations')->where('id', $correo)->delete();

    PlatformBackups::restore($respaldo, $this->admin);

    $hoy = DB::table('platform_integrations')->where('id', $culqi)->first();
    $vuelto = DB::table('platform_integrations')->where('id', $correo)->first();
    expect($hoy->credentials)->toBe($nuevas)
        ->and($hoy->mode)->toBe('sandbox')
        ->and($vuelto)->not->toBeNull()
        ->and($vuelto->credentials)->toBeNull()
        ->and($vuelto->status)->toBe('inactive');
});

it('una restauración que falla a la mitad deja la plataforma como estaba', function () {
    $plan = plPlan('Plan Estable');
    DB::table('saas_modules')->updateOrInsert(['key' => 'agenda'], ['name' => 'Agenda', 'created_at' => now(), 'updated_at' => now()]);
    $respaldo = plRespaldar($this->admin);

    plReescribir($respaldo, function (array $datos) use ($plan) {
        foreach ($datos['tables']['saas_modules'] as &$modulo) {
            if ($modulo['key'] === 'agenda') {
                $modulo['name'] = 'Nombre inventado';
            }
        }
        foreach ($datos['tables']['saas_plans'] as &$fila) {
            if ($fila['id'] === $plan) {
                $fila['price_monthly'] = '-5';
            }
        }

        return $datos;
    });

    $resultado = PlatformBackups::restore($respaldo, $this->admin);

    expect($resultado['restored'])->toBeFalse()
        ->and($resultado['error'])->toBe(PlatformBackups::FAILED)
        ->and(DB::table('saas_modules')->where('key', 'agenda')->value('name'))->toBe('Agenda')
        ->and(money(DB::table('saas_plans')->where('id', $plan)->value('price_monthly')))->toBe(49.0)
        ->and(DB::table('backups')->where('id', $respaldo->id)->value('status'))->toBe('ready')
        ->and(DB::table('backups')->where('id', $respaldo->id)->value('error'))->toBe(PlatformBackups::FAILED);
});

it('antes de restaurar guarda un respaldo de cómo estaba la plataforma', function () {
    $respaldo = plRespaldar($this->admin);
    $plan = plPlan('Plan Posterior');

    PlatformBackups::restore($respaldo, $this->admin);

    $antes = Backup::withoutGlobalScopes()->where('scope', 'platform')->where('kind', 'pre_restore')->get();
    expect($antes)->toHaveCount(1)
        ->and($antes[0]->status)->toBe('ready')
        ->and($antes[0]->tenant_id)->toBeNull()
        ->and($antes[0]->created_by)->toBe($this->admin->id)
        ->and(collect(plLeer($antes[0])['tables']['saas_plans'])->pluck('id'))->toContain($plan);
});

it('un respaldo de una versión anterior que no calza queda como no se puede restaurar', function () {
    $respaldo = plRespaldar($this->admin);
    plReescribir($respaldo, function (array $datos) {
        $datos['tables']['saas_plans'][0] = array_diff_key($datos['tables']['saas_plans'][0], ['name' => 1]);

        return $datos;
    });

    $resultado = PlatformBackups::restore($respaldo, $this->admin);

    expect($resultado['restored'])->toBeFalse()
        ->and(DB::table('backups')->where('id', $respaldo->id)->value('status'))->toBe('incompatible');
});

it('el Excel trae la hoja «Cobros por empresa» con una fila por pago, y las hojas de suscripciones y planes', function () {
    $otra = $this->company(['name' => 'Spa Luna']);
    plCobro($this->co, 59, 'OP-1', 1);
    plCobro($otra, 118, 'OP-2', 2);
    $total = DB::table('subscription_invoices')->count();
    $respaldo = plRespaldar($this->admin, false);

    $hojas = plHojas((string) Files::disk()->get($respaldo->excel_path));

    expect(array_keys($hojas))->toBe(['Cobros por empresa', 'Suscripciones', 'Planes']);
    $cobros = $hojas['Cobros por empresa'];
    expect($cobros[0])->toBe(['Empresa', 'Fecha', 'Plan', 'Monto', 'Moneda', 'Comprobante', 'Estado'])
        ->and(count($cobros) - 1)->toBe($total);

    $aurora = collect($cobros)->first(fn ($f) => ($f[0] ?? '') === 'Salón Aurora' && str_contains($f[5] ?? '', 'B001-00000001'));
    expect($aurora)->not->toBeNull()
        ->and($aurora)->toContain('59')
        ->and($aurora)->toContain('PEN')
        ->and(collect($cobros)->contains(fn ($f) => ($f[0] ?? '') === 'Spa Luna' && str_contains($f[5] ?? '', 'B001-00000002')))->toBeTrue()
        ->and(count($hojas['Planes']) - 1)->toBe(DB::table('saas_plans')->count())
        ->and(count($hojas['Suscripciones']) - 1)->toBe(DB::table('subscriptions')->count());
});

it('el respaldo de la plataforma se hace por la consola: primero Preparando y luego Listo', function () {
    $creado = $this->as($this->admin)->postJson('/api/admin/backups', ['scope' => 'platform'])->assertCreated()->json();

    expect($creado['status'])->toBe('queued')
        ->and($creado['kind'])->toBe('manual')
        ->and($creado['can_restore'])->toBeFalse();

    $lista = $this->as($this->admin)->getJson('/api/admin/backups?scope=platform')->assertOk()->json();
    $fila = collect($lista)->firstWhere('id', $creado['id']);
    $this->assertContrato($creado, 'respaldos-consola', 'AdminBackupRow');
    foreach ($lista as $item) {
        $this->assertContrato($item, 'respaldos-consola', 'AdminBackupRow');
    }

    expect($fila['status'])->toBe('ready')
        ->and($fila['by'])->toBe('Gerente Plataforma')
        ->and($fila['can_restore'])->toBeTrue()
        ->and($fila['download_url'])->not->toBeNull();

    expect(DB::table('backups')->where('id', $creado['id'])->value('tenant_id'))->toBeNull()
        ->and(DB::table('backups')->where('id', $creado['id'])->value('scope'))->toBe('platform')
        ->and(DB::table('audit_events')->where('action', 'backup.platform_created')->count())->toBe(1)
        ->and(DB::table('platform_audit_logs')->where('action', 'backup.platform_created')->count())->toBe(1);
});

it('los respaldos de la plataforma no aparecen a las empresas y los de las empresas no aparecen en la plataforma', function () {
    $this->as($this->admin)->postJson('/api/admin/backups', ['scope' => 'platform'])->assertCreated();
    $this->as($this->co->owner)->postJson('/api/backups')->assertCreated();

    expect($this->as($this->co->owner)->getJson('/api/backups')->json())->toHaveCount(1);
    $plataforma = $this->as($this->admin)->getJson('/api/admin/backups?scope=platform')->assertOk()->json();
    expect($plataforma)->toHaveCount(1)
        ->and(DB::table('backups')->where('id', $plataforma[0]['id'])->value('scope'))->toBe('platform');
});

it('un administrador de empresa y el equipo de soporte reciben 403 en todo lo de la consola', function () {
    $respaldo = plRespaldar($this->admin, false);
    $soporte = plAdmin('soporte');

    foreach ([$this->co->owner, $soporte] as $quien) {
        $this->as($quien);
        $this->getJson('/api/admin/backups?scope=platform')->assertForbidden();
        $this->getJson('/api/admin/backups?scope=tenant')->assertForbidden();
        $this->postJson('/api/admin/backups', ['scope' => 'platform'])->assertForbidden();
        $this->postJson("/api/admin/backups/{$respaldo->id}/restore", ['confirm' => 'PLATAFORMA', 'password' => 'clave-de-prueba-123'])->assertForbidden();
        $this->deleteJson("/api/admin/backups/{$respaldo->id}")->assertForbidden();
    }

    expect(DB::table('backups')->where('scope', 'platform')->count())->toBe(1);
});

it('escribir mal «PLATAFORMA» o la contraseña responde 422 y no se restaura', function () {
    Queue::fake();
    config(['queue.supervised' => true, 'queue.default' => 'database']);
    $respaldo = plRespaldar($this->admin, false);

    $this->as($this->admin)->postJson("/api/admin/backups/{$respaldo->id}/restore", ['confirm' => 'plataforma', 'password' => 'clave-de-prueba-123'])
        ->assertStatus(422)->assertJsonValidationErrors(['confirm' => 'El texto no coincide']);
    $this->as($this->admin)->postJson("/api/admin/backups/{$respaldo->id}/restore", ['confirm' => 'PLATAFORMA', 'password' => 'mala-clave'])
        ->assertStatus(422)->assertJsonValidationErrors(['password' => 'Contraseña incorrecta']);
    $this->as($this->admin)->postJson("/api/admin/backups/{$respaldo->id}/restore", ['password' => 'clave-de-prueba-123'])
        ->assertStatus(422)->assertJsonValidationErrors(['confirm']);

    Queue::assertNotPushed(RunRestore::class);
    expect(DB::table('backups')->where('id', $respaldo->id)->value('status'))->toBe('ready');
});

it('restaurar la plataforma por la consola encola un solo trabajo y el segundo clic recibe 409', function () {
    Queue::fake();
    config(['queue.supervised' => true, 'queue.default' => 'database']);
    $respaldo = plRespaldar($this->admin, false);
    $datos = ['confirm' => 'PLATAFORMA', 'password' => 'clave-de-prueba-123'];

    $this->as($this->admin)->postJson("/api/admin/backups/{$respaldo->id}/restore", $datos)->assertStatus(202)->assertJsonPath('status', 'restoring');
    $this->as($this->admin)->postJson("/api/admin/backups/{$respaldo->id}/restore", $datos)->assertStatus(409);

    Queue::assertPushed(RunRestore::class, 1);
    expect(DB::table('audit_events')->where('action', 'backup.platform_restore_requested')->count())->toBe(1);
});

it('el trabajo de restaurar la plataforma corre con su superadmin y deja la bitácora', function () {
    Queue::fake();
    config(['queue.supervised' => true, 'queue.default' => 'database']);
    $plan = plPlan('Plan Perdido');
    $respaldo = plRespaldar($this->admin, false);
    DB::table('saas_plans')->where('id', $plan)->delete();

    $this->as($this->admin)->postJson("/api/admin/backups/{$respaldo->id}/restore", ['confirm' => 'PLATAFORMA', 'password' => 'clave-de-prueba-123'])->assertStatus(202);
    Queue::assertPushed(RunRestore::class, fn ($job) => $job->tenantId === null && $job->userId === $this->admin->id);

    (new RunRestore($respaldo->id, null, $this->admin->id))->handle();

    expect(DB::table('saas_plans')->where('id', $plan)->exists())->toBeTrue()
        ->and(DB::table('backups')->where('id', $respaldo->id)->value('status'))->toBe('ready')
        ->and(DB::table('audit_events')->where('action', 'backup.platform_restored')->count())->toBe(1)
        ->and(DB::table('platform_audit_logs')->where('action', 'backup.platform_restored')->count())->toBe(1);
});

it('el superadmin restaura una empresa por la consola y el trabajo corre con RLS estricto', function () {
    Queue::fake();
    config(['queue.supervised' => true, 'queue.default' => 'database']);
    $tenant = TenantBackups::request(App\Models\Tenant::find($this->co->tenant->id), $this->admin, 'manual', false);
    TenantBackups::execute($tenant->id);
    $rosa = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $rosa, 'tenant_id' => $this->co->tenant->id, 'code' => 'CLI-ROSA01', 'first_name' => 'Rosa', 'last_name' => 'Después', 'email' => 'rosa@cliente.test', 'created_at' => now(), 'updated_at' => now()]);

    $this->as($this->admin)->postJson("/api/admin/backups/{$tenant->id}/restore", ['confirm' => 'Salón Aurora', 'password' => 'clave-de-prueba-123'])
        ->assertStatus(202)->assertJsonPath('status', 'restoring');
    Queue::assertPushed(RunRestore::class, fn ($job) => $job->tenantId === $this->co->tenant->id && $job->userId === $this->admin->id);

    appRole();
    Rls::tenant($this->co->tenant->id);
    (new RunRestore($tenant->id, $this->co->tenant->id, $this->admin->id))->handle();
    superRole();

    expect(DB::table('customers')->where('id', $rosa)->exists())->toBeFalse()
        ->and(DB::table('backups')->where('id', $tenant->id)->value('restored_at'))->not->toBeNull()
        ->and(DB::table('tenants')->where('id', $this->co->tenant->id)->value('restoring_since'))->toBeNull()
        ->and(DB::table('audit_events')->where('tenant_id', $this->co->tenant->id)->where('action', 'backup.restored')->count())->toBe(1)
        ->and(DB::table('platform_audit_logs')->where('tenant_id', $this->co->tenant->id)->where('action', 'backup.restored')->count())->toBe(1);
});

it('el superadmin restaura una empresa también cuando el trabajo corre al terminar la respuesta', function () {
    $respaldo = TenantBackups::request(App\Models\Tenant::find($this->co->tenant->id), $this->admin, 'manual', false);
    TenantBackups::execute($respaldo->id);
    $rosa = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $rosa, 'tenant_id' => $this->co->tenant->id, 'code' => 'CLI-ROSA02', 'first_name' => 'Rosa', 'last_name' => 'Después', 'email' => 'rosa2@cliente.test', 'created_at' => now(), 'updated_at' => now()]);

    $this->as($this->admin)->postJson("/api/admin/backups/{$respaldo->id}/restore", ['confirm' => 'Salón Aurora', 'password' => 'clave-de-prueba-123'])->assertStatus(202);

    expect(DB::table('customers')->where('id', $rosa)->exists())->toBeFalse()
        ->and(DB::table('backups')->where('id', $respaldo->id)->value('restored_at'))->not->toBeNull();
});

it('restaurar una empresa por la consola pide el nombre exacto de la empresa', function () {
    Queue::fake();
    config(['queue.supervised' => true, 'queue.default' => 'database']);
    $respaldo = TenantBackups::request(App\Models\Tenant::find($this->co->tenant->id), $this->admin, 'manual', false);
    TenantBackups::execute($respaldo->id);

    $this->as($this->admin)->postJson("/api/admin/backups/{$respaldo->id}/restore", ['confirm' => 'salón aurora', 'password' => 'clave-de-prueba-123'])
        ->assertStatus(422)->assertJsonValidationErrors(['confirm' => 'El nombre no coincide']);
    $this->as($this->admin)->postJson("/api/admin/backups/{$respaldo->id}/restore", ['confirm' => 'PLATAFORMA', 'password' => 'clave-de-prueba-123'])
        ->assertStatus(422);

    Queue::assertNotPushed(RunRestore::class);
});

it('la consola hace un respaldo de una empresa y ve su lista con los mismos datos', function () {
    $creado = $this->as($this->admin)->postJson('/api/admin/backups', ['scope' => 'tenant', 'tenant_id' => $this->co->tenant->id])->assertCreated()->json();

    $lista = $this->as($this->admin)->getJson('/api/admin/backups?scope=tenant&tenant_id=' . $this->co->tenant->id)->assertOk()->json();
    $fila = collect($lista)->firstWhere('id', $creado['id']);

    expect($fila['status'])->toBe('ready')
        ->and($fila['by'])->toBe('Gerente Plataforma')
        ->and($fila['can_restore'])->toBeTrue()
        ->and(DB::table('audit_events')->where('tenant_id', $this->co->tenant->id)->where('action', 'backup.created')->count())->toBe(1)
        ->and(DB::table('platform_audit_logs')->where('tenant_id', $this->co->tenant->id)->where('action', 'backup.created')->count())->toBe(1);

    $propia = $this->as($this->co->owner)->getJson('/api/backups')->assertOk()->json();
    expect($propia[0]['by'])->toBe('Equipo de la plataforma');

    $this->as($this->admin)->postJson('/api/admin/backups', ['scope' => 'tenant', 'tenant_id' => (string) Str::uuid()])->assertNotFound();
    $this->as($this->admin)->postJson('/api/admin/backups', ['scope' => 'tenant'])->assertStatus(422);
    $this->as($this->admin)->getJson('/api/admin/backups')->assertStatus(422);
});

it('la lista de empresas trae su último respaldo, cuántos tienen y cuánto ocupan, con las de nocturno fallido primero', function () {
    $buena = $this->company(['name' => 'Zeta Buena']);
    $mala = $this->company(['name' => 'Zeta Mala']);
    $sin = $this->company(['name' => 'Zeta Sin']);
    $a = plRespaldoListo($buena->tenant->id, 'manual', now()->subDays(2));
    $b = plRespaldoListo($buena->tenant->id, 'auto', now()->subDay());
    plRespaldoListo($mala->tenant->id, 'auto', now()->subDays(3));
    plRespaldoListo($mala->tenant->id, 'auto', now()->subHour(), 'failed');

    $respuesta = $this->as($this->admin)->getJson('/api/admin/backups?scope=tenant')->assertOk()->json();
    $this->assertContrato($respuesta, 'respaldos-consola', 'AdminBackupCompanies');
    $lista = $respuesta['companies'];
    $nombres = collect($lista)->pluck('name')->all();

    foreach ($lista as $item) {
        $this->assertContrato($item, 'respaldos-consola', 'AdminCompanyBackups');
    }

    expect($nombres[0])->toBe('Zeta Mala')
        ->and(collect($lista)->firstWhere('name', 'Zeta Mala')['nightly_failed'])->toBeTrue()
        ->and(collect($lista)->firstWhere('name', 'Zeta Buena')['nightly_failed'])->toBeFalse();

    $filaBuena = collect($lista)->firstWhere('name', 'Zeta Buena');
    expect($filaBuena['count'])->toBe(2)
        ->and($filaBuena['size_bytes'])->toBe(2 * 4404019)
        ->and($filaBuena['size'])->toBe('8,4 MB')
        ->and($filaBuena['last_status'])->toBe('ready')
        ->and(Carbon\Carbon::parse($filaBuena['last_at'])->equalTo(Carbon\Carbon::parse($b->created_at)))->toBeTrue();

    $filaSin = collect($lista)->firstWhere('name', 'Zeta Sin');
    expect($filaSin['count'])->toBe(0)->and($filaSin['last_at'])->toBeNull()->and($filaSin['last_status'])->toBeNull();
    expect(collect($lista)->pluck('tenant_id')->all())->toContain($this->co->tenant->id);
});

it('la consola baja el Excel de la plataforma con su enlace firmado y un administrador de empresa no puede', function () {
    $this->as($this->admin)->postJson('/api/admin/backups', ['scope' => 'platform'])->assertCreated();
    $fila = $this->as($this->admin)->getJson('/api/admin/backups?scope=platform')->json()[0];

    $respuesta = $this->get($fila['download_url'])->assertOk();
    expect($respuesta->headers->get('content-disposition'))->toContain('.xlsx')->not->toContain('.enc')
        ->and(DB::table('audit_events')->where('action', 'backup.platform_downloaded')->count())->toBe(1);

    $link = preg_replace('/u=[^&]+/', 'u=' . $this->co->owner->id, $fila['download_url']);
    $this->get($link)->assertForbidden();
});

it('la consola borra un manual de la plataforma pero no un automático', function () {
    $manual = plRespaldar($this->admin, false);
    $auto = PlatformBackups::request(null, 'auto', false);
    PlatformBackups::execute($auto->id);

    $this->as($this->admin)->deleteJson("/api/admin/backups/{$auto->id}")->assertStatus(422);
    $this->as($this->admin)->deleteJson("/api/admin/backups/{$manual->id}")->assertOk();

    expect(DB::table('backups')->where('id', $manual->id)->exists())->toBeFalse()
        ->and(Files::disk()->exists("backups/platform/{$manual->id}/data.json.gz.enc"))->toBeFalse()
        ->and(DB::table('backups')->where('id', $auto->id)->exists())->toBeTrue();
});

it('la plataforma guarda 7 automáticos y 5 manuales', function () {
    foreach (range(8, 1) as $dias) {
        $b = PlatformBackups::request(null, 'auto', false);
        PlatformBackups::execute($b->id);
        DB::table('backups')->where('id', $b->id)->update(['created_at' => now()->subDays($dias)]);
    }

    foreach (range(6, 1) as $dias) {
        $b = PlatformBackups::request($this->admin, 'manual', false);
        PlatformBackups::execute($b->id);
        DB::table('backups')->where('id', $b->id)->update(['created_at' => now()->subDays($dias)]);
    }

    PlatformBackups::prune();

    expect(DB::table('backups')->where('scope', 'platform')->where('kind', 'auto')->count())->toBe(7)
        ->and(DB::table('backups')->where('scope', 'platform')->where('kind', 'manual')->count())->toBe(5);
});

it('dos pedidos seguidos de respaldo de la plataforma: el segundo recibe 409', function () {
    $this->as($this->admin);
    DB::table('backups')->insert(['scope' => 'platform', 'tenant_id' => null, 'kind' => 'manual', 'status' => 'queued', 'created_by' => $this->admin->id]);

    $this->postJson('/api/admin/backups', ['scope' => 'platform'])->assertStatus(409)->assertJsonPath('message', 'Ya hay un respaldo en curso');
    expect(DB::table('backups')->where('scope', 'platform')->count())->toBe(1);
});

it('un respaldo de la plataforma trabado se marca como fallido', function () {
    $id = (string) Str::uuid();
    DB::table('backups')->insert(['id' => $id, 'scope' => 'platform', 'tenant_id' => null, 'kind' => 'manual', 'status' => 'running', 'started_at' => now()->subHours(3), 'created_at' => now()->subHours(3)]);

    $nuevo = PlatformBackups::request($this->admin, 'manual', false);

    expect(DB::table('backups')->where('id', $id)->value('status'))->toBe('failed')
        ->and($nuevo->status)->toBe('queued');
});

it('tenants:backup también respalda la plataforma, y lo hace aunque una empresa falle', function () {
    $otra = $this->company(['name' => 'Spa Luna']);
    DB::table('backups')->insert(['scope' => 'tenant', 'tenant_id' => $otra->tenant->id, 'kind' => 'manual', 'status' => 'queued', 'created_by' => null]);

    Artisan::call('tenants:backup');

    expect(DB::table('backups')->where('scope', 'platform')->where('kind', 'auto')->where('status', 'ready')->count())->toBe(1)
        ->and(DB::table('backups')->where('tenant_id', $this->co->tenant->id)->where('kind', 'auto')->where('status', 'ready')->count())->toBe(1)
        ->and(Artisan::output())->toContain('plataforma');

    Artisan::call('tenants:backup');
    expect(DB::table('backups')->where('scope', 'platform')->where('kind', 'auto')->count())->toBe(2);
});

it('el trabajo de respaldo de la plataforma corre sin empresa', function () {
    $respaldo = PlatformBackups::request($this->admin, 'manual', false);

    (new RunBackup($respaldo->id, null))->handle();

    expect(DB::table('backups')->where('id', $respaldo->id)->value('status'))->toBe('ready');
});

it('si un respaldo de la plataforma no se puede guardar, queda como fallido sin dejar archivos', function () {
    $respaldo = PlatformBackups::request($this->admin, 'manual', false);
    $real = Storage::disk('local');
    $llamadas = 0;
    $disco = Mockery::mock($real)->makePartial();
    $disco->shouldReceive('put')->andReturnUsing(function (...$args) use ($real, &$llamadas) {
        if (++$llamadas >= 2) {
            throw new RuntimeException('disco lleno');
        }

        return $real->put(...$args);
    });
    Storage::set('local', $disco);

    PlatformBackups::execute($respaldo->id);

    expect(DB::table('backups')->where('id', $respaldo->id)->value('status'))->toBe('failed')
        ->and(DB::table('backups')->where('id', $respaldo->id)->value('error'))->toBe(App\Support\Backups\Snapshot::FAILED_MESSAGE)
        ->and(Files::disk()->allFiles("backups/platform/{$respaldo->id}"))->toBe([]);
});

it('un pago que estaba en revisión y se aprobó después deja la suscripción y la empresa como están hoy', function () {
    $suscripcion = DB::table('subscriptions')->where('tenant_id', $this->co->tenant->id)->value('id');
    $id = (string) Str::uuid();
    DB::table('plan_payments')->insert([
        'id' => $id, 'tenant_id' => $this->co->tenant->id, 'subscription_id' => $suscripcion,
        'plan_id' => TestCaseConstantes::EMPRESARIAL, 'billing_cycle' => 'monthly', 'kind' => 'transfer', 'status' => 'review', 'amount' => 149, 'currency' => 'PEN',
        'provider' => 'manual', 'operation_number' => 'TRF-9', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('subscriptions')->where('id', $suscripcion)->update(['status' => 'past_due']);
    DB::table('tenants')->where('id', $this->co->tenant->id)->update(['status' => 'suspended']);
    $respaldo = plRespaldar($this->admin);

    $vence = now()->addDays(30)->startOfSecond();
    DB::table('plan_payments')->where('id', $id)->update(['status' => 'paid', 'paid_at' => now()]);
    DB::table('subscriptions')->where('id', $suscripcion)->update(['status' => 'active', 'ends_at' => $vence]);
    DB::table('tenants')->where('id', $this->co->tenant->id)->update(['status' => 'active']);

    $resultado = PlatformBackups::restore($respaldo, $this->admin);

    expect($resultado['restored'])->toBeTrue()
        ->and(collect($resultado['kept_payments'])->pluck('reference')->all())->toContain('TRF-9')
        ->and($resultado['kept_subscriptions'])->toBe(1)
        ->and(DB::table('subscriptions')->where('id', $suscripcion)->value('status'))->toBe('active')
        ->and(Carbon\Carbon::parse(DB::table('subscriptions')->where('id', $suscripcion)->value('ends_at'))->equalTo($vence))->toBeTrue()
        ->and(DB::table('tenants')->where('id', $this->co->tenant->id)->value('status'))->toBe('active');
});

it('una factura pendiente que quedó pagada después deja la suscripción y la empresa como están hoy', function () {
    $suscripcion = DB::table('subscriptions')->where('tenant_id', $this->co->tenant->id)->value('id');
    $factura = plCobro($this->co, 80, 'OP-PEND', 4);
    DB::table('subscription_invoices')->where('id', $factura)->update(['paid_at' => null]);
    DB::table('tenants')->where('id', $this->co->tenant->id)->update(['status' => 'suspended']);
    $respaldo = plRespaldar($this->admin);

    $vence = now()->addDays(30)->startOfSecond();
    DB::table('subscription_invoices')->where('id', $factura)->update(['paid_at' => now()]);
    DB::table('subscriptions')->where('id', $suscripcion)->update(['ends_at' => $vence]);
    DB::table('tenants')->where('id', $this->co->tenant->id)->update(['status' => 'active']);

    $resultado = PlatformBackups::restore($respaldo, $this->admin);

    expect(collect($resultado['kept_payments'])->pluck('id')->all())->toContain($factura)
        ->and(Carbon\Carbon::parse(DB::table('subscriptions')->where('id', $suscripcion)->value('ends_at'))->equalTo($vence))->toBeTrue()
        ->and(DB::table('tenants')->where('id', $this->co->tenant->id)->value('status'))->toBe('active');
});

it('el resultado de restaurar la plataforma queda guardado en el respaldo y llega por el trabajo en cola', function () {
    Queue::fake();
    config(['queue.supervised' => true, 'queue.default' => 'database']);
    $respaldo = plRespaldar($this->admin, false);
    plCobro($this->co, 118, 'OP-RES', 8);

    $this->as($this->admin)->postJson("/api/admin/backups/{$respaldo->id}/restore", ['confirm' => 'PLATAFORMA', 'password' => 'clave-de-prueba-123'])->assertStatus(202);
    (new RunRestore($respaldo->id, null, $this->admin->id))->handle();

    $fila = collect($this->as($this->admin)->getJson('/api/admin/backups?scope=platform')->json())->firstWhere('id', $respaldo->id);
    $this->assertContrato($fila, 'respaldos-consola', 'AdminBackupRow');
    expect($fila['result']['kept_payments'])->toHaveCount(1)
        ->and($fila['result']['kept_payments'][0]['company'])->toBe('Salón Aurora')
        ->and(money($fila['result']['kept_payments'][0]['amount']))->toBe(118.0)
        ->and($fila['result']['kept_payments'][0]['reference'])->toContain('OP-RES')
        ->and($fila['result']['kept_subscriptions'])->toBe(1);
});

it('el resultado de restaurar una empresa por la consola queda guardado con la nota de caja', function () {
    Queue::fake();
    config(['queue.supervised' => true, 'queue.default' => 'database']);
    $respaldo = TenantBackups::request(App\Models\Tenant::find($this->co->tenant->id), $this->admin, 'manual', false);
    TenantBackups::execute($respaldo->id);

    $this->as($this->admin)->postJson("/api/admin/backups/{$respaldo->id}/restore", ['confirm' => 'Salón Aurora', 'password' => 'clave-de-prueba-123'])->assertStatus(202);
    Rls::tenant($this->co->tenant->id);
    (new RunRestore($respaldo->id, $this->co->tenant->id, $this->admin->id))->handle();
    Rls::clear();

    $fila = collect($this->as($this->admin)->getJson('/api/admin/backups?scope=tenant&tenant_id=' . $this->co->tenant->id)->json())->firstWhere('id', $respaldo->id);
    expect($fila['result']['kept_sales'])->toBe(0)
        ->and($fila['result']['kept_codes'])->toBe([])
        ->and($fila['result']['cash_note'])->toBe(App\Support\Backups\Restorer::CASH_NOTE);

    $propia = collect($this->as($this->co->owner)->getJson('/api/backups')->json())->firstWhere('id', $respaldo->id);
    expect($propia['result']['cash_note'])->toBe(App\Support\Backups\Restorer::CASH_NOTE);
});

it('el respaldo queda como restaurado aunque fallen los pasos de después', function () {
    $respaldo = TenantBackups::request(App\Models\Tenant::find($this->co->tenant->id), $this->co->owner, 'manual', false);
    TenantBackups::execute($respaldo->id);
    DB::table('backups')->where('id', $respaldo->id)->update(['status' => 'restoring']);
    $real = Storage::disk('local');
    $disco = Mockery::mock($real)->makePartial();
    $disco->shouldReceive('allFiles')->andReturnUsing(function (...$args) use ($real) {
        if (DB::table('backups')->where('kind', 'pre_restore')->where('status', 'ready')->exists()) {
            throw new RuntimeException('disco roto');
        }

        return $real->allFiles(...$args);
    });
    Storage::set('local', $disco);

    $resultado = App\Support\Backups\Restorer::restoreFor($respaldo->id, $this->co->owner->id);

    expect($resultado['restored'])->toBeTrue()
        ->and($resultado['pending'])->toContain('Reponer los archivos')
        ->and(DB::table('backups')->where('id', $respaldo->id)->value('status'))->toBe('ready')
        ->and(DB::table('backups')->where('id', $respaldo->id)->value('restored_at'))->not->toBeNull();
});

it('quien no tiene permiso no puede restaurar aunque llegue al trabajo', function () {
    $respaldo = TenantBackups::request(App\Models\Tenant::find($this->co->tenant->id), $this->co->owner, 'manual', false);
    TenantBackups::execute($respaldo->id);
    DB::table('backups')->where('id', $respaldo->id)->update(['status' => 'restoring']);
    $recepcion = $this->staff($this->co, 'reception');

    expect(fn () => App\Support\Backups\Restorer::restoreFor($respaldo->id, $recepcion->id))->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);

    $plataforma = plRespaldar($this->admin);
    expect(fn () => PlatformBackups::restore($plataforma, $this->co->owner))->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
});

it('la consola no restaura una empresa dada de baja', function () {
    $respaldo = TenantBackups::request(App\Models\Tenant::find($this->co->tenant->id), $this->admin, 'manual', false);
    TenantBackups::execute($respaldo->id);
    DB::table('tenants')->where('id', $this->co->tenant->id)->update(['deleted_at' => now()]);

    $this->as($this->admin)->postJson("/api/admin/backups/{$respaldo->id}/restore", ['confirm' => 'Salón Aurora', 'password' => 'clave-de-prueba-123'])->assertNotFound();
});

class TestCaseConstantes
{
    public const EMPRESARIAL = Tests\TestCase::PLAN_EMPRESARIAL;
}
