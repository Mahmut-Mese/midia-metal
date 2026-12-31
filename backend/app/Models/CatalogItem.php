<?php

namespace App\Models;

use App\Channels\StockSync;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CatalogItem extends Model
{
    use HasUuids;

    protected $hidden = ['channelDrafts'];

    public function channelDrafts()
    {
        return $this->hasMany(ChannelListing::class, 'item_id');
    }

    protected $casts = [
        'selection' => 'array',
        'on_hand' => 'integer',
        'safety_stock' => 'integer',
        'held' => 'integer',
        'amazon_allocated' => 'integer',
        'ebay_allocated' => 'integer',
    ];

    protected $attributes = [
        'safety_stock' => 0, 'held' => 0, 'amazon_allocated' => 0, 'ebay_allocated' => 0,
    ];

    public function allocated(): int
    {
        return $this->amazon_allocated + $this->ebay_allocated;
    }

    public function available(): ?int
    {
        return $this->on_hand === null ? null : $this->on_hand - $this->held - $this->allocated() - $this->safety_stock;
    }

    public function balance(): array
    {
        return $this->only(['sku', 'on_hand', 'safety_stock', 'held', 'amazon_allocated', 'ebay_allocated', 'retired_at']);
    }

    /** All callers hold the parent product lock and run within its transaction. */
    public function record(string $reason, string $key, array $before, ?int $adminId = null): void
    {
        if ($this->available() < 0 || $this->held < 0 || $this->on_hand < 0) {
            throw ValidationException::withMessages([
                'stock' => "Insufficient stock for {$this->sku}. Check physical stock, reserved units and safety stock.",
            ]);
        }
        $this->save();
        if ($before !== $this->balance()) {
            StockSync::changed($this);
            DB::table('inventory_movements')->insert([
                'item_id' => $this->id, 'reason' => $reason, 'event_key' => $key, 'admin_id' => $adminId,
                'before' => json_encode($before, JSON_THROW_ON_ERROR),
                'after' => json_encode($this->balance(), JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        }
    }
}
