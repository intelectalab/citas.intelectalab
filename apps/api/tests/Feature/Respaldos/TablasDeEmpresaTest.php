<?php

use App\Support\Backups\TenantTables;
use Illuminate\Support\Facades\DB;

function llavesEntre(array $tablas): array
{
    $filas = DB::select(<<<'SQL'
        select c.conrelid::regclass::text as hija, c.confrelid::regclass::text as padre, a.attname as columna, a.attnotnull as obligatoria
        from pg_constraint c
        join pg_attribute a on a.attrelid = c.conrelid and a.attnum = any(c.conkey)
        where c.contype = 'f' and c.connamespace = 'public'::regnamespace
    SQL);

    return array_values(array_filter($filas, fn ($f) => in_array($f->hija, $tablas, true) && in_array($f->padre, $tablas, true)));
}

it('toma todas las tablas con tenant_id menos las que nunca se restauran', function () {
    expect(TenantTables::all())->toContain('appointments', 'sales', 'customers', 'care_records')
        ->not->toContain('users', 'audit_events', 'subscriptions', 'backups', 'data_erasures', 'roles', 'messages', 'plan_payments', 'customer_consents', 'customer_consent_events', 'tenant_integrations', 'webhook_endpoints', 'calendar_feeds');
});

it('no deja entrar ninguna tabla de la plataforma ni las que se conservan', function () {
    $todas = TenantTables::all();
    foreach (TenantTables::KEEP as $tabla) {
        expect($todas)->not->toContain($tabla);
    }
    foreach ($todas as $tabla) {
        expect(str_starts_with($tabla, 'platform_'))->toBeFalse();
    }
});

it('el padre va antes que el hijo', function () {
    $t = TenantTables::ordered()['tables'];
    expect(array_search('customers', $t))->toBeLessThan(array_search('appointments', $t))
        ->and(array_search('sales', $t))->toBeLessThan(array_search('sale_items', $t));
});

it('ordena igual cada vez y sin repetir tablas', function () {
    $a = TenantTables::ordered();
    $b = TenantTables::ordered();
    expect($a)->toBe($b)
        ->and($a['tables'])->toHaveCount(count(TenantTables::all()) + count(TenantTables::children()))
        ->and(array_unique($a['tables']))->toHaveCount(count($a['tables']))
        ->and(array_diff(array_merge(TenantTables::all(), array_keys(TenantTables::children())), $a['tables']))->toBe([]);
});

it('solo difiere columnas que admiten nulo y respeta el orden en todas las demás llaves', function () {
    $orden = TenantTables::ordered();
    $pos = array_flip($orden['tables']);
    $diferidas = [];
    foreach ($orden['deferred'] as $d) {
        $diferidas[$d['table'] . '.' . $d['column']] = true;
    }

    foreach (llavesEntre($orden['tables']) as $llave) {
        $clave = $llave->hija . '.' . $llave->columna;
        if (isset($diferidas[$clave])) {
            expect((bool) $llave->obligatoria)->toBeFalse();
            continue;
        }
        if ($llave->hija === $llave->padre) {
            continue;
        }
        expect($pos[$llave->padre])->toBeLessThan($pos[$llave->hija], $llave->padre . ' debe ir antes que ' . $llave->hija);
    }

    foreach ($orden['deferred'] as $d) {
        $columna = DB::selectOne('select is_nullable from information_schema.columns where table_schema = ? and table_name = ? and column_name = ?', ['public', $d['table'], $d['column']]);
        expect($columna->is_nullable)->toBe('YES');
    }
});

it('las llaves de una tabla consigo misma se difieren', function () {
    $propias = array_filter(llavesEntre(TenantTables::ordered()['tables']), fn ($l) => $l->hija === $l->padre);
    $diferidas = array_map(fn ($d) => $d['table'] . '.' . $d['column'], TenantTables::ordered()['deferred']);
    foreach ($propias as $l) {
        expect($diferidas)->toContain($l->hija . '.' . $l->columna);
    }
});

it('la configuración de la empresa no incluye estado, plan ni borrado', function () {
    expect(TenantTables::TENANT_CONFIG)->not->toBeEmpty()
        ->and(TenantTables::TENANT_CONFIG)->not->toContain('status', 'plan', 'restoring_since', 'deleted_at', 'id', 'slug');
    $columnas = array_column(DB::select("select column_name from information_schema.columns where table_schema = 'public' and table_name = 'tenants'"), 'column_name');
    foreach (TenantTables::TENANT_CONFIG as $c) {
        expect($columnas)->toContain($c);
    }
});

it('detecta las tablas hijas sin tenant_id junto con su padre', function () {
    $hijas = TenantTables::children();
    expect($hijas)->toHaveKeys(['pipeline_stages', 'web_lead_events'])
        ->and($hijas['pipeline_stages'])->toBe(['column' => 'pipeline_id', 'parent' => 'pipelines'])
        ->and($hijas['web_lead_events'])->toBe(['column' => 'lead_id', 'parent' => 'web_leads'])
        ->and($hijas)->not->toHaveKeys(['role_permissions', 'saas_referrals', 'web_visits', 'business_type_versions']);

    $orden = array_flip(TenantTables::ordered()['tables']);
    foreach ($hijas as $tabla => $datos) {
        expect($orden)->toHaveKey($tabla)
            ->and($orden[$datos['parent']])->toBeLessThan($orden[$tabla]);
    }
    expect(TenantTables::all())->not->toContain('pipeline_stages', 'web_lead_events');
});
