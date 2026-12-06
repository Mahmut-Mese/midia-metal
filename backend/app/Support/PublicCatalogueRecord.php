<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class PublicCatalogueRecord
{
    /** Resolve the real slug first, including slugs made entirely of digits. */
    public static function find(Builder $query, string $key): Model
    {
        $query->where('active', true);
        if (! ctype_digit($key)) {
            return $query->where('slug', $key)->firstOrFail();
        }

        return $query->where(fn (Builder $row) => $row->where('slug', $key)->orWhere('id', $key))
            ->orderByRaw('CASE WHEN slug = ? THEN 0 ELSE 1 END', [$key])
            ->firstOrFail();
    }
}
