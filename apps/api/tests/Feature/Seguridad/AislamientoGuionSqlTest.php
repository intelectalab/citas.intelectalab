<?php

use App\Support\Rls;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../Rls/helpers.php';

afterEach(function () {
    superRole();
    Rls::clear();
});

function scriptBlocks(string $sql): array
{
    preg_match_all('/^-- debe (pasar|fallar|contar (\d+))\s*\n(.*?)(?=^-- debe |\z)/ms', $sql, $matches, PREG_SET_ORDER);

    return array_map(fn ($m) => [
        'expect' => str_starts_with($m[1], 'contar') ? 'count' : $m[1],
        'count'  => isset($m[2]) && $m[2] !== '' ? (int) $m[2] : null,
        'sql'    => trim($m[3]),
    ], $matches);
}

it('el guion de aislamiento del kit pasa sobre la base migrada con un usuario sin permisos especiales', function () {
    $a = $this->company();
    $b = $this->company();
    $service = $this->servicePriced($a->tenant, 40, 'Corte');
    $pro = $this->professional($a, 'Ana');
    $customer = $this->customer($a->tenant, 'Luis');
    $this->customer($b->tenant, 'Beto');

    $values = [
        '{A}' => $a->tenant->id, '{B}' => $b->tenant->id, '{branch}' => $a->branch->id, '{service}' => $service->id,
        '{professional}' => $pro->id, '{customer}' => $customer->id, '{day}' => now()->addDays(20)->toDateString(),
    ];
    $blocks = scriptBlocks(strtr((string) file_get_contents(__DIR__ . '/pruebas_aislamiento.sql'), $values));
    expect(count($blocks))->toBeGreaterThanOrEqual(20);

    Rls::clear();
    appRole();
    $wrong = [];

    foreach ($blocks as $i => $block) {
        try {
            $result = DB::transaction(fn () => str_starts_with(ltrim($block['sql']), 'SELECT') || str_starts_with(ltrim($block['sql']), 'WITH')
                ? DB::select($block['sql'])
                : DB::unprepared($block['sql']));
            $failed = null;

            if (preg_match("/^SET app\.tenant_id = '([0-9a-f-]{36})'/", $block['sql'], $set)) {
                Rls::tenant($set[1]);
            } elseif (str_starts_with($block['sql'], 'RESET app.tenant_id')) {
                Rls::clear();
            }
        } catch (QueryException $e) {
            $result = null;
            $failed = $e->getMessage();
        }

        $label = '#' . ($i + 1) . ' ' . strtok($block['sql'], "\n");

        if ($block['expect'] === 'pasar' && $failed !== null) {
            $wrong[] = "{$label} debía pasar y falló: " . mb_substr($failed, 0, 160);
        } elseif ($block['expect'] === 'fallar' && $failed === null) {
            $wrong[] = "{$label} debía fallar y pasó";
        } elseif ($block['expect'] === 'count' && ($failed !== null || (int) (((array) ($result[0] ?? []))['count'] ?? -1) !== $block['count'])) {
            $wrong[] = "{$label} debía contar {$block['count']}: " . ($failed ? mb_substr($failed, 0, 160) : json_encode($result));
        }
    }

    expect(DB::selectOne('select rolsuper, rolbypassrls from pg_roles where rolname = current_user'))
        ->rolsuper->toBeFalse()->rolbypassrls->toBeFalse()
        ->and($wrong)->toBe([]);
});

it('ninguna tabla con empresa queda sin la protección de la base', function () {
    $unprotected = DB::select(<<<'SQL'
SELECT c.relname AS name
FROM pg_class c
JOIN pg_namespace n ON n.oid = c.relnamespace
JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'tenant_id' AND NOT a.attisdropped
WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p')
  AND (NOT c.relrowsecurity OR NOT c.relforcerowsecurity
       OR NOT EXISTS (SELECT 1 FROM pg_policies p WHERE p.schemaname = n.nspname AND p.tablename = c.relname AND p.policyname = 'tenant_isolation'))
ORDER BY 1
SQL);

    expect(array_column($unprotected, 'name'))->toBe([]);
});
