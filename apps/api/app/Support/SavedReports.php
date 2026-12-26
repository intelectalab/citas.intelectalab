<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SavedReports
{
    public const LIMIT = 30;

    public static function visible(User $user)
    {
        return DB::table('saved_reports as r')->where('r.tenant_id', $user->tenant_id)
            ->where(fn ($q) => $q->where('r.user_id', $user->id)->orWhere('r.shared', true));
    }

    public static function find(User $user, string $id): ?object
    {
        return Str::isUuid($id) ? self::visible($user)->where('r.id', $id)->first('r.*') : null;
    }

    public static function own(User $user, string $id): object
    {
        $row = self::find($user, $id);
        abort_unless($row !== null, 404, 'Ese reporte guardado ya no existe.');
        abort_unless($row->user_id === $user->id, 403, 'Solo quien guardó el reporte puede cambiarlo.');

        return $row;
    }

    public static function present(object $row, User $user): array
    {
        return [
            'id'         => $row->id,
            'name'       => $row->name,
            'shared'     => (bool) $row->shared,
            'mine'       => $row->user_id === $user->id,
            'by'         => $row->user_id === $user->id ? null : (trim(($row->first_name ?? '') . ' ' . ($row->last_name ?? '')) ?: null),
            'definition' => self::definition($row),
        ];
    }

    public static function definition(object $row): array
    {
        $definition = json_decode((string) $row->definition, true) ?: [];
        $definition['filters'] = (object) ($definition['filters'] ?? []);

        return $definition;
    }

    public static function query(object $row): array
    {
        return json_decode((string) $row->definition, true) ?: [];
    }

    public static function listFor(User $user): array
    {
        return self::visible($user)->leftJoin('users as u', 'u.id', '=', 'r.user_id')->orderByRaw('lower(r.name)')
            ->get(['r.*', 'u.first_name', 'u.last_name'])->map(fn (object $row) => self::present($row, $user))->all();
    }

    private static function clean(User $user, array $definition): string
    {
        $query = ReportQuery::normalize($definition);
        ReportBuilder::resolve($user, $definition);
        unset($query['page']);

        return (string) json_encode($query);
    }

    public static function create(User $user, array $data): array
    {
        $definition = self::clean($user, $data['definition']);

        $id = DB::transaction(function () use ($user, $data, $definition) {
            DB::table('users')->where('id', $user->id)->lockForUpdate()->first(['id']);

            if (DB::table('saved_reports')->where('tenant_id', $user->tenant_id)->where('user_id', $user->id)->count() >= self::LIMIT) {
                ReportQuery::fail('name', 'Ya tienes ' . self::LIMIT . ' reportes guardados. Borra uno que no uses.');
            }

            $id = (string) Str::uuid();
            DB::table('saved_reports')->insert([
                'id' => $id, 'tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'name' => trim($data['name']),
                'shared' => (bool) ($data['shared'] ?? false), 'definition' => $definition, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $id;
        });

        return self::present(DB::table('saved_reports')->where('id', $id)->first(), $user);
    }

    public static function update(User $user, string $id, array $data): array
    {
        $row = self::own($user, $id);
        $changes = array_filter([
            'name'       => isset($data['name']) ? trim($data['name']) : null,
            'shared'     => array_key_exists('shared', $data) ? (bool) $data['shared'] : null,
            'definition' => isset($data['definition']) ? self::clean($user, $data['definition']) : null,
        ], fn ($value) => $value !== null);

        DB::table('saved_reports')->where('id', $row->id)->update($changes + ['updated_at' => now()]);

        return self::present(DB::table('saved_reports')->where('id', $row->id)->first(), $user);
    }

    public static function delete(User $user, string $id): void
    {
        DB::table('saved_reports')->where('id', self::own($user, $id)->id)->delete();
    }
}
