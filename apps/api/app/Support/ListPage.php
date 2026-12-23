<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class ListPage
{
    public const MAX_PER_PAGE = 500;

    public static function wanted(Request $request): bool
    {
        return $request->filled('page');
    }

    public static function perPage(Request $request, int $default = 25): int
    {
        return min(max((int) $request->input('per_page', $default), 1), self::MAX_PER_PAGE);
    }

    public static function page(Request $request): int
    {
        return max((int) $request->input('page', 1), 1);
    }

    public static function direction(Request $request): string
    {
        return $request->input('dir') === 'asc' ? 'asc' : 'desc';
    }

    public static function sort($query, Request $request, array $columns, string $fallback, string $fallbackDir = 'desc'): void
    {
        $id = (string) $request->input('sort', '');

        if (isset($columns[$id])) {
            $dir = self::direction($request);
            $query->orderByRaw("{$columns[$id]} {$dir} nulls last");
            self::then($query, $request, $columns);
        }

        $query->orderBy($fallback, $fallbackDir);
    }

    public static function then($query, Request $request, array $columns, array $inverted = []): void
    {
        $first = (string) $request->input('sort', '');
        $id = (string) $request->input('then', '');

        if ($id === '' || $id === $first || !isset($columns[$first], $columns[$id])) {
            return;
        }

        $dir = $request->input('then_dir') === 'asc' ? 'asc' : 'desc';

        if (in_array($id, $inverted, true)) {
            $dir = $dir === 'asc' ? 'desc' : 'asc';
        }

        $query->orderByRaw("{$columns[$id]} {$dir} nulls last");
    }

    public static function dates($query, Request $request, string $param, string $column, string $zone): void
    {
        $from = self::day($request->input("{$param}_from"));
        $to = self::day($request->input("{$param}_to"));

        if ($from) {
            $query->where($column, '>=', Carbon::parse($from, $zone)->startOfDay()->utc());
        }

        if ($to) {
            $query->where($column, '<', Carbon::parse($to, $zone)->addDay()->startOfDay()->utc());
        }
    }

    public static function days($query, Request $request, string $param, string $column): void
    {
        $from = self::day($request->input("{$param}_from"));
        $to = self::day($request->input("{$param}_to"));

        $query->when($from, fn ($q) => $q->where($column, '>=', $from))->when($to, fn ($q) => $q->where($column, '<=', $to));
    }

    private static function day($value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }

    public static function search($query, Request $request, array $expressions): void
    {
        $term = trim((string) $request->input('search', ''));

        if ($term === '') {
            return;
        }

        $query->where(function ($q) use ($expressions, $term) {
            foreach (array_values($expressions) as $i => $expression) {
                Search::contains($q, "coalesce({$expression}::text, '')", $term, $i === 0 ? 'and' : 'or');
            }
        });
    }

    public static function run($query, Request $request, callable $present, int $default = 25): array
    {
        $perPage = self::perPage($request, $default);
        $total = (clone $query)->reorder()->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(self::page($request), $lastPage);
        $rows = $query->forPage($page, $perPage)->get();

        return [
            'data'         => array_values($present($rows)),
            'total'        => $total,
            'current_page' => $page,
            'per_page'     => $perPage,
            'last_page'    => $lastPage,
        ];
    }
}
