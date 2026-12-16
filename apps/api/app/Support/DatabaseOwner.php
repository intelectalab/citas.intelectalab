<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DatabaseOwner
{
    public static function needs(?string $command): bool
    {
        return $command !== null && Str::is((array) config('database.owner.commands', []), $command);
    }

    public static function configured(): bool
    {
        return filled(config('database.owner.username'));
    }

    public static function settingsFor(?string $command): ?array
    {
        $name = (string) config('database.default');

        if (!self::configured() || !self::needs($command) || config("database.connections.{$name}.driver") !== 'pgsql') {
            return null;
        }

        return [
            "database.connections.{$name}.username" => (string) config('database.owner.username'),
            "database.connections.{$name}.password" => (string) config('database.owner.password', ''),
        ];
    }

    public static function useFor(?string $command): bool
    {
        $settings = self::settingsFor($command);

        if ($settings === null) {
            return false;
        }

        config($settings);
        DB::purge((string) config('database.default'));

        return true;
    }

    public static function check(): array
    {
        $role = DB::selectOne('select current_user as name, r.rolsuper as super, r.rolbypassrls as bypass from pg_roles r where r.rolname = current_user');
        $owned = (int) DB::selectOne("select count(*) as n from pg_class c join pg_namespace n on n.oid = c.relnamespace where n.nspname = current_schema() and c.relkind in ('r', 'p', 'v', 'm', 'S') and c.relowner = (select oid from pg_roles where rolname = current_user)")->n;
        $table = DB::selectOne("select c.relname as name, p.polname as policy from pg_class c join pg_policy p on p.polrelid = c.oid join pg_namespace n on n.oid = c.relnamespace where n.nspname = current_schema() and c.relrowsecurity order by c.relname limit 1");

        $blocked = fn (string $sql) => self::refused($sql);

        return [
            'role'           => (string) $role->name,
            'superuser'      => (bool) $role->super,
            'bypass_rls'     => (bool) $role->bypass,
            'owned_tables'   => $owned,
            'disable_rls'    => $table ? $blocked(sprintf('alter table %s disable row level security', self::quote($table->name))) : true,
            'drop_policy'    => $table ? $blocked(sprintf('drop policy %s on %s', self::quote($table->policy), self::quote($table->name))) : true,
            'owner_for_migrations' => self::configured() ? (string) config('database.owner.username') : null,
        ];
    }

    public static function safe(array $check): bool
    {
        return !$check['superuser'] && !$check['bypass_rls'] && $check['owned_tables'] === 0 && $check['disable_rls'] && $check['drop_policy'];
    }

    private static function refused(string $sql): bool
    {
        DB::beginTransaction();

        try {
            DB::statement("set local lock_timeout = '2s'");
            DB::statement($sql);

            return false;
        } catch (\Illuminate\Database\QueryException $e) {
            return (string) $e->getCode() === '42501';
        } finally {
            DB::rollBack();
        }
    }

    private static function quote(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }
}
