<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MarketplaceReader
{
    public const ROLE = 'marketplace_reader';

    private static ?bool $available = null;

    public static function available(): bool
    {
        if (self::$available !== null) {
            return self::$available;
        }

        $row = DB::selectOne("SELECT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = ?) AS present, CASE WHEN EXISTS (SELECT 1 FROM pg_roles WHERE rolname = ?) THEN pg_has_role(current_user, ?, 'MEMBER') ELSE false END AS member", [self::ROLE, self::ROLE, self::ROLE]);

        if (!$row->present || !$row->member) {
            Log::warning('El marketplace se lee sin el rol de solo lectura: falta ' . self::ROLE . ' o el permiso para usarlo.');
        }

        return self::$available = (bool) $row->present && (bool) $row->member;
    }

    public const TABLES = ['marketplace_listings', 'marketplace_locations', 'marketplace_services', 'marketplace_photos', 'marketplace_reviews', 'marketplace_redirects'];

    public static function grantReadAccess(): void
    {
        $role = self::ROLE;

        DB::unprepared(<<<SQL
DO \$\$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '{$role}') THEN
        BEGIN
            CREATE ROLE {$role} NOLOGIN NOSUPERUSER NOBYPASSRLS NOINHERIT;
        EXCEPTION WHEN insufficient_privilege THEN
            RAISE NOTICE 'Sin permiso para crear el rol {$role}: lo crea deploy/base-docker/initdb/rol-app.psql.';
        END;
    END IF;
END \$\$;
SQL);

        if (!DB::selectOne('select 1 as ok from pg_roles where rolname = ?', [$role])) {
            return;
        }

        foreach (self::TABLES as $table) {
            if (DB::selectOne('select to_regclass(?) as name', ["public.{$table}"])->name) {
                DB::statement("GRANT SELECT ON {$table} TO {$role}");
            }
        }
        DB::statement("GRANT USAGE ON SCHEMA public TO {$role}");
        self::forget();
    }

    public static function forget(): void
    {
        self::$available = null;
    }

    public static function run(callable $callback): mixed
    {
        return DB::transaction(function () use ($callback) {
            if (!self::available()) {
                return $callback();
            }

            $previous = DB::selectOne('SELECT quote_ident(current_user) AS name')->name;
            DB::statement('SET LOCAL ROLE ' . self::ROLE);

            $result = $callback();
            DB::statement('SET LOCAL ROLE ' . $previous);

            return $result;
        });
    }
}
