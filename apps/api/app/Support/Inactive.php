<?php

namespace App\Support;

use App\Models\Professional;
use App\Models\Service;
use App\Models\Status;
use Illuminate\Support\Facades\DB;

class Inactive
{
    public const SLUG = 'inactive';

    public static function is(Professional|Service|null $item): bool
    {
        $status = $item?->status;

        return $status instanceof Status && $status->slug === self::SLUG;
    }

    public static function skip($query, string $column = 'status_id')
    {
        return $query->where(fn ($q) => $q->whereNull($column)->orWhereNotIn($column, DB::table('statuses')->where('slug', self::SLUG)->select('id')));
    }
}
