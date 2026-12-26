<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class MarketplaceDispatch extends Model
{
    protected $primaryKey = 'order_id';

    public $incrementing = false;

    protected $guarded = [];

    // Only the allowlisted dispatch summary may leave the service.
    protected $visible = ['state'];

    protected $casts = [
        'lines' => 'array', 'simulated' => 'boolean', 'label' => 'encrypted',
        'label_expires_at' => 'datetime', 'handed_over_at' => 'datetime',
    ];
}
