<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DpdPickupOrder extends Model
{
    protected $fillable = ['order_id', 'dpd_pickup_id', 'status'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function pickup(): BelongsTo
    {
        return $this->belongsTo(DpdPickup::class, 'dpd_pickup_id');
    }
}
