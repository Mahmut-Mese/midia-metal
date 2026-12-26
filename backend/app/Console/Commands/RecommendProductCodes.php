<?php

namespace App\Console\Commands;

use App\Inventory\CatalogInventory;
use App\Inventory\ProductCodes;
use App\Models\Product;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class RecommendProductCodes extends Command
{
    protected $signature = 'inventory:recommend-codes {--apply= : Exact digest from a reviewed preview}';

    protected $description = 'Preview a one-time catalogue conversion. New products are never assigned automatically.';

    public function handle(ProductCodes $codes, CatalogInventory $inventory): int
    {
        $digest = $this->option('apply');
        if ($digest !== null && ! app()->environment(['local', 'qa', 'testing'])) {
            $this->error('Bulk assignment is limited to local, QA and test databases.');

            return self::FAILURE;
        }

        return DB::transaction(function () use ($codes, $inventory, $digest) {
            $query = Product::orderBy('id')->with(['catalogItems' => fn ($query) => $query->orderBy('id')]);
            if ($digest !== null) {
                $query->lockForUpdate();
            }
            $products = $query->get()->keyBy('id');
            $used = $plan = [];
            foreach ($products as $product) {
                $code = $codes->recommend($product->name, $product->id, $used);
                $used[$code] = true;
                $items = [];
                foreach ($product->catalogItems as $item) {
                    $new = $codes->item($code, $item->selection, $product->catalogItems->count() > 1);
                    if ($new !== $code && (isset($used[$new]) || ! $codes->available($new, $product->id))) {
                        $this->error("Conflicting size code $new for product #{$product->id}.");

                        return self::FAILURE;
                    }
                    $used[$new] = true;
                    $items[$item->id] = ['from' => $item->sku, 'to' => $new];
                }
                $plan[$product->id] = ['slug' => $product->slug, 'version' => $product->inventory_version,
                    'from' => $product->product_code, 'to' => $code, 'items' => $items];
            }

            $json = json_encode([app()->environment(), DB::connection()->getDatabaseName(), $plan], JSON_THROW_ON_ERROR);
            $actual = hash('sha256', $json);
            if ($digest === null) {
                foreach ($plan as $id => $entry) {
                    $this->line($id.' '.$entry['to'].' '.implode(' ', array_column($entry['items'], 'to')));
                }
                $this->info('Preview only. Digest '.$actual);

                return self::SUCCESS;
            }
            if (! hash_equals($actual, $digest)) {
                $this->error('The catalogue or target changed. Review a fresh preview.');

                return self::FAILURE;
            }

            $directory = storage_path('app/private');
            File::ensureDirectoryExists($directory, 0700);
            $name = 'product-codes-'.now()->format('Ymd-His').'-'.Str::random(8).'.json';
            $path = $directory.'/'.$name;
            $stream = fopen($path, 'xb');
            if (! $stream || ! chmod($path, 0600) || fwrite($stream, $json) !== strlen($json) || ! fclose($stream) || hash_file('sha256', $path) !== $actual) {
                throw new \RuntimeException('Could not save the private code history.');
            }

            $changed = 0;
            foreach ($products as $product) {
                if ($inventory->applyRecommendation($product, $plan[$product->id])) {
                    $changed++;
                }
            }
            $this->info("Changed $changed of {$products->count()} products. Private snapshot $name");

            return self::SUCCESS;
        });
    }
}
