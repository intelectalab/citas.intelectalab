<?php

namespace App\Support\Inbox;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Categories
{
    public const COMPLAINT = 'Reclamo';

    public static function ensure(string $tenantId): void
    {
        if (InboxSettings::get($tenantId, 'inbox.seeded')) {
            return;
        }

        DB::transaction(function () use ($tenantId) {
            InboxSettings::lock('inbox-categories:' . $tenantId);

            if (InboxSettings::get($tenantId, 'inbox.seeded')) {
                return;
            }

            foreach ((array) config('inbox.categories') as $position => $category) {
                DB::table('conversation_categories')->insertOrIgnore([
                    'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'name' => $category['name'], 'color' => $category['color'], 'position' => $position,
                    'is_complaint' => (bool) ($category['complaint'] ?? false), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            InboxSettings::put($tenantId, ['inbox.seeded' => true]);
        });
    }

    public static function active(string $tenantId): \Illuminate\Support\Collection
    {
        self::ensure($tenantId);

        return DB::table('conversation_categories')->where('tenant_id', $tenantId)->whereNull('archived_at')->orderBy('position')->orderBy('name')->get();
    }

    public static function present(object $row): array
    {
        return ['id' => $row->id, 'name' => $row->name, 'color' => $row->color, 'is_complaint' => (bool) $row->is_complaint];
    }

    public static function isComplaint(?string $categoryId): bool
    {
        return $categoryId !== null && DB::table('conversation_categories')->where('id', $categoryId)->where('is_complaint', true)->exists();
    }

    public static function save(string $tenantId, array $items): array
    {
        self::ensure($tenantId);
        $names = array_map(fn ($item) => Str::lower(trim((string) $item['name'])), $items);

        if (count($names) !== count(array_unique($names))) {
            throw ValidationException::withMessages(['categories' => 'Hay dos categorías con el mismo nombre.']);
        }

        $current = DB::table('conversation_categories')->where('tenant_id', $tenantId)->whereNull('archived_at')->get()->keyBy('id');
        $keep = array_values(array_filter(array_map(fn ($item) => $item['id'] ?? null, $items), fn ($id) => $id && $current->has($id)));

        foreach ($current->except($keep) as $row) {
            $used = DB::table('whatsapp_conversations')->where('tenant_id', $tenantId)->where('category_id', $row->id)->exists();
            $used
                ? DB::table('conversation_categories')->where('id', $row->id)->update(['archived_at' => now(), 'updated_at' => now()])
                : DB::table('conversation_categories')->where('id', $row->id)->delete();
        }

        foreach ($keep as $id) {
            DB::table('conversation_categories')->where('id', $id)->update(['name' => '~' . substr($id, 0, 36)]);
        }

        $ids = [];

        foreach (array_values($items) as $position => $item) {
            $name = trim((string) $item['name']);
            $id = $item['id'] ?? null;
            $row = $id ? $current->get($id) : null;
            $values = ['name' => $name, 'color' => strtoupper((string) ($item['color'] ?? config('inbox.default_color'))), 'position' => $position, 'updated_at' => now()];

            if ($row) {
                DB::table('conversation_categories')->where('id', $row->id)->update($values);
                $ids[$row->id] = $row->id;
                continue;
            }

            $new = (string) Str::uuid();
            DB::table('conversation_categories')->insert($values + ['id' => $new, 'tenant_id' => $tenantId, 'is_complaint' => Str::lower($name) === Str::lower(self::COMPLAINT), 'created_at' => now()]);
            $ids[$id ?: $new] = $new;
        }

        return $ids;
    }
}
