<?php

namespace App\Channels;

use App\Models\Product;
use App\Support\ProductVariantResolver;
use Illuminate\Database\Query\Builder;

class CatalogueReview
{
    public const FILTERS = ['review', 'repeated', 'conflicts', 'options', 'specifications', 'enquiries'];

    /**
     * Count products once, even when a flagged product has multiple sizes.
     * Filter before paging. Enquiries are deliberately outside stock enrolment.
     */
    public function filter(Builder $website, ?string $filter): array
    {
        $ids = array_fill_keys(self::FILTERS, []);
        $issues = [];
        $candidates = Product::where('active', true)
            ->where(fn ($query) => $query->where('price_on_request', true)
                ->orWhereDoesntHave('catalogItems')->orWhereNotNull('specifications->Specification review'))
            ->select(['id', 'price_on_request', 'specifications', 'variant_mode', 'variant_options', 'variants'])
            ->withExists('catalogItems as enrolled')->cursor();

        foreach ($candidates as $product) {
            if ($product->price_on_request) {
                $ids['enquiries'][] = $product->id;

                continue;
            }
            if (! $product->enrolled) {
                [$reason, $message] = $this->options($product);
                $ids[$reason][] = $product->id;
                $issues[$product->id][] = $message;
            }
            if (! empty($product->specifications['Specification review'])) {
                $ids['specifications'][] = $product->id;
                $issues[$product->id][] = 'Check the Specification review note against the product drawing or supplier details.';
            }
        }
        $ids['review'] = array_keys($issues);
        if ($filter !== null) {
            $website->whereIntegerInRaw('p.id', $ids[$filter]);
        }

        return ['counts' => array_map('count', $ids), 'issues' => $issues];
    }

    private function options(Product $product): array
    {
        $rows = ProductVariantResolver::variants($product);
        $combination = ProductVariantResolver::usesCombinationMode($product);
        $multiple = ! $combination && count(ProductVariantResolver::optionNames($product)) > 1;
        $seen = [];
        $repeated = false;
        $differences = [];
        foreach ($rows as $row) {
            $selection = $combination ? ProductVariantResolver::attributesForVariant($row)
                : [trim((string) ($row['option'] ?? '')) => trim((string) ($row['value'] ?? ''))];
            ksort($selection);
            $key = json_encode($selection, JSON_THROW_ON_ERROR);
            if (! isset($seen[$key])) {
                $seen[$key] = $row;

                continue;
            }
            $repeated = true;
            foreach (array_keys($seen[$key] + $row) as $field) {
                if (($row[$field] ?? null) !== ($seen[$key][$field] ?? null)) {
                    $differences[] = match ($field) {
                        'shipping_length_cm', 'shipping_width_cm', 'shipping_height_cm' => 'packed dimensions',
                        'shipping_weight_kg' => 'packed weight',
                        'shipping_class', 'ships_separately' => 'delivery settings',
                        'stock' => 'stock counts',
                        'price' => 'prices',
                        default => 'option details',
                    };
                }
            }
        }
        if ($multiple) {
            return ['conflicts', 'Check the different option names and enter each sellable combination as one row.'];
        }
        if ($differences) {
            return ['conflicts', 'Rows share the same options but differ in '.implode(', ', array_unique($differences)).'. Check each physical item before editing.'];
        }
        if ($repeated) {
            return ['repeated', 'Repeated rows match. Confirm each physical item before removing duplicates. Never add repeated stock counts together.'];
        }

        return ['options', 'Check the options and save each sellable size to create its stock item.'];
    }
}
