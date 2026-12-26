<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Private local UK drafts. Remote publication is disabled. */
class ChannelListing extends Model
{
    protected $casts = ['issues' => 'array', 'checked_at' => 'datetime', 'price_override_pence' => 'integer'];
}
