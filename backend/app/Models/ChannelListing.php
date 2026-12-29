<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Private UK drafts require separate approval before publication. */
class ChannelListing extends Model
{
    protected $casts = ['approved_at' => 'datetime', 'planned_units' => 'integer', 'issues' => 'array', 'checked_at' => 'datetime', 'price_override_pence' => 'integer'];
}
