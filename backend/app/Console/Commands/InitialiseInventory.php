<?php

namespace App\Console\Commands;

use App\Inventory\CatalogInventory;
use App\Models\Product;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class InitialiseInventory extends Command
{
    protected $signature = 'inventory:initialise {--apply : Assign permanent inventory IDs and SKUs} {--product=* : Limit to product IDs}';

    protected $description = 'Check the catalogue for SKU enrolment. Leaves untracked stock and quotes alone.';

    public function handle(CatalogInventory $inventory): int
    {
        $apply = (bool) $this->option('apply');
        $registered = $skipped = $review = 0;
        $query = Product::query()->select('id');
        if ($ids = $this->option('product')) {
            $query->whereIn('id', $ids);
        }
        foreach ($query->lazyById() as $product) {
            try {
                if ($inventory->initialise($product->id, $apply)) {
                    $registered++;
                } else {
                    $skipped++;
                }
            } catch (ValidationException $e) {
                $review++;
                $this->warn("Product #{$product->id} — {$e->getMessage()}");
            }
        }
        $mode = $apply ? 'Enrolled' : 'Dry run, eligible';
        $this->info("$mode $registered products. Skipped $skipped enrolled or quote-only products. Review $review.");

        return $review ? self::FAILURE : self::SUCCESS;
    }
}
