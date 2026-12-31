<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Private UK drafts require separate approval before publication. */
class ChannelListing extends Model
{
    protected $casts = ['approved_at' => 'datetime', 'shared_stock' => 'boolean', 'planned_units' => 'integer', 'issues' => 'array', 'checked_at' => 'datetime', 'price_override_pence' => 'integer'];

    // Approvals made before shared stock still own their dedicated units, even at zero.
    public static function shares(?object $draft, int $reserved): bool
    {
        return $draft?->approved_at ? (bool) $draft->shared_stock : $reserved === 0;
    }

    public static function offered(CatalogItem $item, ?int $limit): int
    {
        $available = max(0, (int) $item->available());

        return min($available, $limit ?? $available);
    }
}
