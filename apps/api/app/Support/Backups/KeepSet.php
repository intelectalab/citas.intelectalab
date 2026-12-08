<?php

namespace App\Support\Backups;

use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class KeepSet
{
    public const ANY_LINK = ['sales', 'payments', 'invoices'];

    public const APPOINTMENT_FROM = ['sales', 'sale_items', 'payments', 'payment_links'];

    public const SESSION_FROM = ['payments', 'cash_movements'];

    public const APPOINTMENT_CHILDREN = ['package_usages', 'care_records'];

    public const FAMILY = [
        'sales'         => 'id',
        'sale_items'    => 'sale_id',
        'payments'      => 'sale_id',
        'invoices'      => 'sale_id',
        'sale_refunds'  => 'sale_id',
        'payment_links' => 'sale_id',
    ];

    public static function since(Tenant $tenant, Carbon $at): array
    {
        $edges = self::edges();
        $tenantId = $tenant->id;
        $frozen = [];

        $sales = array_column(DB::select(<<<'SQL'
            select s.id::text as id from sales s
            where s.tenant_id = ? and (
                exists (select 1 from invoices i where i.sale_id = s.id and i.doc_type <> 'ticket' and i.sunat_status <> 'not_applicable')
                or exists (select 1 from payments p where p.sale_id = s.id and p.status in ('confirmed', 'refunded') and p.method <> 'points')
                or exists (select 1 from payment_links l where l.sale_id = s.id and (l.status in ('paid', 'confirming', 'review') or (l.status = 'pending' and l.expires_at > now())))
                or exists (select 1 from sale_refunds r where r.sale_id = s.id)
            )
        SQL, [$tenantId]), 'id');

        $payments = array_column(DB::select(<<<'SQL'
            select p.id::text as id from payments p
            where p.tenant_id = ? and p.sale_id is null and p.status in ('confirmed', 'refunded') and p.method <> 'points'
        SQL, [$tenantId]), 'id');

        $links = array_column(DB::select(<<<'SQL'
            select l.id::text as id from payment_links l
            where l.tenant_id = ? and (l.status in ('paid', 'confirming', 'review') or (l.status = 'pending' and l.expires_at > now()))
        SQL, [$tenantId]), 'id');

        self::add($frozen, 'sales', $sales);
        self::add($frozen, 'payments', $payments);
        self::add($frozen, 'payment_links', $links);
        self::add($frozen, 'cash_sessions', array_column(DB::select('select id::text as id from cash_sessions where tenant_id = ?', [$tenantId]), 'id'));

        do {
            $before = self::size($frozen);

            foreach ($edges as $edge) {
                $parent = $edge['parent'];

                if (empty($frozen[$parent]) || ($edge['child'] === $parent)) {
                    continue;
                }

                if (!self::freezes($edge)) {
                    continue;
                }

                self::add($frozen, $edge['child'], self::keysWhere($edge['child'], $edge['column'], array_keys($frozen[$parent])));
            }

            foreach (self::APPOINTMENT_FROM as $table) {
                if (!empty($frozen[$table])) {
                    self::add($frozen, 'appointments', self::valuesOf($table, 'appointment_id', array_keys($frozen[$table])));
                }
            }

            foreach (self::SESSION_FROM as $table) {
                if (!empty($frozen[$table])) {
                    self::add($frozen, 'cash_sessions', self::valuesOf($table, 'cash_session_id', array_keys($frozen[$table])));
                }
            }

            if (!empty($frozen['payment_links'])) {
                self::add($frozen, 'payments', self::valuesOf('payment_links', 'payment_id', array_keys($frozen['payment_links'])));
            }

            if (!empty($frozen['gift_card_transactions'])) {
                self::add($frozen, 'gift_cards', self::valuesOf('gift_card_transactions', 'gift_card_id', array_keys($frozen['gift_card_transactions'])));
            }

            if (!empty($frozen['payments'])) {
                $list = Restorer::pgArray(array_keys($frozen['payments']));

                self::add($frozen, 'payment_links', array_column(DB::select(
                    "select id::text as id from payment_links where status = 'paid' and payment_id::text = any(?::text[])",
                    [$list]
                ), 'id'));

                self::add($frozen, 'cash_movements', array_column(DB::select(
                    "select id::text as id from cash_movements where reference_type = 'payment' and reference_id::text = any(?::text[])",
                    [$list]
                ), 'id'));
            }
        } while (self::size($frozen) > $before);

        return array_map(fn (array $keys) => array_keys($keys), $frozen);
    }

    public static function owned(string $table, array $row, array $frozen, array $edges): bool
    {
        foreach ($edges as $edge) {
            if ($edge['child'] !== $table || $edge['child'] === $edge['parent'] || empty($frozen[$edge['parent']])) {
                continue;
            }

            if (!self::freezes($edge)) {
                continue;
            }

            $value = $row[$edge['column']] ?? null;

            if ($value !== null && isset($frozen[$edge['parent']][(string) $value])) {
                return true;
            }
        }

        if ($table === 'cash_movements' && ($row['reference_type'] ?? null) === 'payment' && isset($row['reference_id'], $frozen['payments'][(string) $row['reference_id']])) {
            return true;
        }

        return false;
    }

    public static function needed(array $frozen, array $index, array $edges, array $keys): array
    {
        $needed = [];
        $pending = [];

        foreach ($frozen as $table => $rows) {
            self::collect($pending, $table, array_keys($rows), $edges, $keys);
        }

        while ($pending) {
            $next = [];

            foreach ($pending as $table => $ids) {
                $fresh = [];

                foreach (array_keys($ids) as $id) {
                    if (isset($frozen[$table][$id]) || isset($needed[$table][$id])) {
                        continue;
                    }

                    $needed[$table][$id] = true;

                    if (!isset($index[$table][$id])) {
                        $fresh[] = $id;
                    }
                }

                if ($fresh) {
                    self::collect($next, $table, $fresh, $edges, $keys);
                }
            }

            $pending = $next;
        }

        return $needed;
    }

    public static function changed(array $frozen, array $tables, array $index, array $keys): array
    {
        $sales = array_keys($frozen['sales'] ?? []);

        if (!$sales) {
            return [];
        }

        $changed = [];
        $saleSet = array_flip($sales);

        foreach (self::FAMILY as $table => $column) {
            if (!isset($keys[$table])) {
                continue;
            }

            foreach (array_chunk($sales, 1000) as $chunk) {
                $rows = DB::select('select * from ' . Restorer::quote($table) . ' where ' . Restorer::quote($column) . '::text = any(?::text[])', [Restorer::pgArray($chunk)]);

                foreach ($rows as $row) {
                    $row = (array) $row;
                    $key = Restorer::keyOf($row, $keys[$table]);
                    $sale = (string) $row[$column];
                    $saved = isset($index[$table][$key]) ? $tables[$table][$index[$table][$key]] : null;

                    if ($saved === null || !self::same($row, $saved)) {
                        $changed[$sale] = true;
                    }
                }
            }

            foreach ($tables[$table] ?? [] as $saved) {
                $sale = isset($saved[$column]) ? (string) $saved[$column] : null;

                if ($sale === null || !isset($saleSet[$sale]) || isset($changed[$sale])) {
                    continue;
                }

                $key = Restorer::keyOf($saved, $keys[$table]);

                if (!isset($frozen[$table][$key])) {
                    $changed[$sale] = true;
                }
            }
        }

        if (!$changed) {
            return [];
        }

        $codes = [];

        foreach (array_chunk(array_keys($changed), 1000) as $chunk) {
            foreach (DB::select('select code from sales where id::text = any(?::text[])', [Restorer::pgArray($chunk)]) as $row) {
                $codes[] = (string) $row->code;
            }
        }

        sort($codes, SORT_NATURAL);

        return $codes;
    }

    public static function edges(): array
    {
        $tables = array_flip(TenantTables::ordered()['tables']);
        $edges = [];

        foreach (DB::select(<<<'SQL'
            select c.conrelid::regclass::text as child, c.confrelid::regclass::text as parent, a.attname as col, a.attnotnull as required
            from pg_constraint c
            join pg_attribute a on a.attrelid = c.conrelid and a.attnum = any(c.conkey)
            where c.contype = 'f' and c.connamespace = 'public'::regnamespace and cardinality(c.conkey) = 1
            order by 1, 2, 3
        SQL) as $row) {
            if (isset($tables[$row->child], $tables[$row->parent])) {
                $edges[] = ['child' => $row->child, 'parent' => $row->parent, 'column' => $row->col, 'required' => (bool) $row->required];
            }
        }

        return $edges;
    }

    public static function freezes(array $edge): bool
    {
        return $edge['required']
            || in_array($edge['parent'], self::ANY_LINK, true)
            || ($edge['parent'] === 'appointments' && in_array($edge['child'], self::APPOINTMENT_CHILDREN, true));
    }

    private static function same(array $current, array $saved): bool
    {
        foreach ($current as $column => $value) {
            if (!array_key_exists($column, $saved)) {
                continue;
            }

            $old = $saved[$column];

            if ($value === $old) {
                continue;
            }

            if ($value === null || $old === null || is_array($value) || is_array($old)) {
                return false;
            }

            if ((string) (is_bool($value) ? (int) $value : $value) !== (string) (is_bool($old) ? (int) $old : $old)) {
                return false;
            }
        }

        return true;
    }

    private static function collect(array &$pending, string $table, array $ids, array $edges, array $keys): void
    {
        foreach ($edges as $edge) {
            if ($edge['child'] !== $table || !isset($keys[$table])) {
                continue;
            }

            foreach (array_chunk($ids, 1000) as $chunk) {
                foreach (DB::select(
                    'select distinct ' . Restorer::quote($edge['column']) . '::text as ref from ' . Restorer::quote($table)
                    . ' where ' . Restorer::keySql($table, $keys[$table]) . ' = any(?::text[]) and ' . Restorer::quote($edge['column']) . ' is not null',
                    [Restorer::pgArray($chunk)]
                ) as $row) {
                    $pending[$edge['parent']][(string) $row->ref] = true;
                }
            }
        }
    }

    private static function keysWhere(string $table, string $column, array $values): array
    {
        $found = [];
        $keys = Restorer::primaryKeys()[$table] ?? ['id'];

        foreach (array_chunk($values, 1000) as $chunk) {
            foreach (DB::select(
                'select ' . Restorer::keySql($table, $keys) . ' as k from ' . Restorer::quote($table) . ' where ' . Restorer::quote($column) . '::text = any(?::text[])',
                [Restorer::pgArray($chunk)]
            ) as $row) {
                $found[] = (string) $row->k;
            }
        }

        return $found;
    }

    private static function valuesOf(string $table, string $column, array $keys): array
    {
        $found = [];
        $pk = Restorer::primaryKeys()[$table] ?? ['id'];

        foreach (array_chunk($keys, 1000) as $chunk) {
            foreach (DB::select(
                'select distinct ' . Restorer::quote($column) . '::text as v from ' . Restorer::quote($table)
                . ' where ' . Restorer::keySql($table, $pk) . ' = any(?::text[]) and ' . Restorer::quote($column) . ' is not null',
                [Restorer::pgArray($chunk)]
            ) as $row) {
                $found[] = (string) $row->v;
            }
        }

        return $found;
    }

    private static function add(array &$frozen, string $table, array $keys): void
    {
        foreach ($keys as $key) {
            $frozen[$table][(string) $key] = true;
        }
    }

    private static function size(array $frozen): int
    {
        return array_sum(array_map('count', $frozen));
    }
}
