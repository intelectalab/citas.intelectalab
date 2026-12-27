<?php

namespace App\Support\Backups;

use Illuminate\Support\Facades\DB;
use RuntimeException;

class TenantTables
{
    public const KEEP = [
        'users', 'user_roles', 'user_permissions', 'roles',
        'personal_access_tokens', 'sessions', 'account_tokens', 'api_keys', 'user_notifications',
        'audit_events', 'messages', 'customer_messages', 'automation_logs', 'automation_runs', 'marketing_campaign_recipients',
        'whatsapp_conversations', 'whatsapp_messages', 'whatsapp_signups', 'conversation_categories', 'conversation_notes', 'conversation_rules', 'quick_replies', 'assistant_logs', 'email_suppressions',
        'customer_consents', 'customer_consent_events', 'tenant_integrations', 'webhook_endpoints',
        'webhook_deliveries', 'payment_webhooks', 'idempotency_keys', 'integration_logs',
        'subscriptions', 'subscription_invoices', 'payment_events', 'plan_payments', 'tenant_addons',
        'saas_cancellations', 'saas_coupon_redemptions', 'saas_dunning_attempts', 'saas_events',
        'saas_payment_methods', 'saas_support_messages', 'saas_support_sessions', 'saas_support_tickets',
        'message_wallets', 'message_charges', 'message_wallet_moves',
        'calendar_feeds', 'backups', 'data_exports', 'data_erasures', 'error_logs',
        'saved_reports', 'report_schedules',
        'push_subscriptions',
        'web_leads',
    ];

    public const TENANT_CONFIG = [
        'timezone', 'business_type_id', 'modules_off', 'business_profile', 'business_profile_synced_at',
    ];

    public static function all(): array
    {
        $rows = DB::select(<<<'SQL'
            select c.table_name
            from information_schema.columns c
            join information_schema.tables t on t.table_schema = c.table_schema and t.table_name = c.table_name
            where c.table_schema = 'public' and c.column_name = 'tenant_id' and t.table_type = 'BASE TABLE'
            order by c.table_name
        SQL);

        $tables = [];
        foreach ($rows as $row) {
            $name = $row->table_name;
            if (in_array($name, self::KEEP, true) || str_starts_with($name, 'platform_')) {
                continue;
            }
            $tables[] = $name;
        }
        sort($tables, SORT_STRING);

        return $tables;
    }

    public static function children(): array
    {
        $parents = array_flip(self::all());

        $without = array_column(DB::select(<<<'SQL'
            select t.table_name
            from information_schema.tables t
            where t.table_schema = 'public' and t.table_type = 'BASE TABLE'
              and not exists (
                  select 1 from information_schema.columns c
                  where c.table_schema = t.table_schema and c.table_name = t.table_name and c.column_name = 'tenant_id'
              )
            order by t.table_name
        SQL), 'table_name');

        $candidates = [];
        foreach ($without as $name) {
            if (in_array($name, self::KEEP, true) || str_starts_with($name, 'platform_')) {
                continue;
            }
            $candidates[$name] = true;
        }

        $rows = DB::select(<<<'SQL'
            select c.conrelid::regclass::text as child, c.confrelid::regclass::text as parent, a.attname as col
            from pg_constraint c
            join pg_attribute a on a.attrelid = c.conrelid and a.attnum = any(c.conkey)
            where c.contype = 'f' and c.connamespace = 'public'::regnamespace and a.attnotnull and cardinality(c.conkey) = 1
            order by 1, 2, 3
        SQL);

        $found = [];
        do {
            $added = false;
            foreach ($rows as $r) {
                if (! isset($candidates[$r->child]) || isset($found[$r->child])) {
                    continue;
                }
                if (isset($parents[$r->parent]) || isset($found[$r->parent])) {
                    $found[$r->child] = ['column' => $r->col, 'parent' => $r->parent];
                    $added = true;
                }
            }
        } while ($added);

        ksort($found, SORT_STRING);

        return $found;
    }

    public static function ordered(): array
    {
        $tables = array_merge(self::all(), array_keys(self::children()));
        sort($tables, SORT_STRING);
        $known = array_flip($tables);

        $rows = DB::select(<<<'SQL'
            select c.conrelid::regclass::text as child, c.confrelid::regclass::text as parent, a.attname as col, a.attnotnull as required
            from pg_constraint c
            join pg_attribute a on a.attrelid = c.conrelid and a.attnum = any(c.conkey)
            where c.contype = 'f' and c.connamespace = 'public'::regnamespace
        SQL);

        $edges = [];
        foreach ($rows as $r) {
            if (! isset($known[$r->child], $known[$r->parent])) {
                continue;
            }
            $key = $r->parent . '>' . $r->child;
            $edges[$key]['parent'] = $r->parent;
            $edges[$key]['child'] = $r->child;
            $edges[$key]['cols'][$r->col] = (bool) $r->required;
        }
        ksort($edges, SORT_STRING);

        $deferred = [];
        $live = [];
        foreach ($edges as $key => $edge) {
            if ($edge['parent'] === $edge['child']) {
                self::defer($edge, $deferred);
                continue;
            }
            $live[$key] = $edge;
        }

        $order = [];
        $remaining = array_flip($tables);

        while ($remaining) {
            $ready = [];
            foreach ($remaining as $table => $_) {
                $blocked = false;
                foreach ($live as $edge) {
                    if ($edge['child'] === $table && isset($remaining[$edge['parent']])) {
                        $blocked = true;
                        break;
                    }
                }
                if (! $blocked) {
                    $ready[] = $table;
                }
            }

            if ($ready) {
                foreach ($ready as $table) {
                    $order[] = $table;
                    unset($remaining[$table]);
                }
                continue;
            }

            $broken = null;
            foreach ($live as $key => $edge) {
                if (! isset($remaining[$edge['parent']], $remaining[$edge['child']])) {
                    continue;
                }
                if (in_array(true, $edge['cols'], true)) {
                    continue;
                }
                if (self::reaches($live, $remaining, $edge['child'], $edge['parent'])) {
                    $broken = $key;
                    break;
                }
            }

            if ($broken === null) {
                throw new RuntimeException('Hay una dependencia circular entre tablas que no se puede romper con columnas que admiten nulo: ' . implode(', ', array_keys($remaining)));
            }

            self::defer($live[$broken], $deferred);
            unset($live[$broken]);
        }

        return ['tables' => $order, 'deferred' => $deferred];
    }

    private static function defer(array $edge, array &$deferred): void
    {
        if (in_array(true, $edge['cols'], true)) {
            throw new RuntimeException('La tabla ' . $edge['child'] . ' depende de sí misma o de un ciclo con una columna obligatoria, no se puede ordenar.');
        }
        $cols = array_keys($edge['cols']);
        sort($cols, SORT_STRING);
        foreach ($cols as $col) {
            $deferred[] = ['table' => $edge['child'], 'column' => $col];
        }
    }

    private static function reaches(array $live, array $remaining, string $from, string $to): bool
    {
        $seen = [$from => true];
        $stack = [$from];
        while ($stack) {
            $node = array_pop($stack);
            if ($node === $to) {
                return true;
            }
            foreach ($live as $edge) {
                if ($edge['parent'] === $node && isset($remaining[$edge['child']]) && ! isset($seen[$edge['child']])) {
                    $seen[$edge['child']] = true;
                    $stack[] = $edge['child'];
                }
            }
        }

        return false;
    }
}
