<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DpdPickup extends Model
{
    protected $fillable = ['status', 'collection_date', 'collection_code', 'reference', 'contact', 'parcel_count', 'weight_kg', 'error'];

    protected $casts = ['contact' => 'array', 'collection_date' => 'date:Y-m-d', 'weight_kg' => 'decimal:3'];

    protected $hidden = ['contact'];

    public function orders(): HasMany
    {
        return $this->hasMany(DpdPickupOrder::class);
    }
}
