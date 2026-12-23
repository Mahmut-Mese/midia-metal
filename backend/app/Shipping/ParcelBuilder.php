<?php

namespace App\Shipping;

use App\Models\Order;
use App\Models\Product;
use App\Support\ProductVariantResolver;
use RuntimeException;

class ParcelBuilder
{
    // External dimensions already include guards and padding. The carton has its own tare.
    private const DIVIDER_CARTON = ['length' => 260.0, 'width' => 15.0, 'height' => 10.0];

    private const DIVIDER_TARE_KG = 2.0;

    private const DIVIDER_CAPACITY = 147;

    public function __construct(private CarrierRoutingPolicy $routingPolicy) {}

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array{parcels: array<int, array<string, mixed>>, parcel_summary: array<string, mixed>, freight_plan: array<string, mixed>|null}
     */
    public function buildForCheckoutItems(array $items): array
    {
        $productIds = collect($items)
            ->pluck('product_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $products = Product::query()
            ->whereIn('id', $productIds)
            ->get()
            ->keyBy('id');

        if ($products->count() !== $productIds->count()) {
            throw new ShippingQuoteException('shipping_product_unavailable', 'One or more products in your basket are no longer available. Please review your basket.');
        }

        $lines = collect($items)
            ->map(function (array $item, int $index) use ($products) {
                $productId = (int) ($item['product_id'] ?? 0);
                $product = $products->get($productId);

                if (! $product instanceof Product || ! $product->active) {
                    throw new ShippingQuoteException('shipping_product_unavailable', 'Product on line '.($index + 1).' is no longer available. Please review your basket.');
                }

                return [
                    'product' => $product,
                    'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
                    'selected_variants' => is_array($item['selected_variants'] ?? null) ? $item['selected_variants'] : null,
                ];
            })
            ->all();

        return $this->buildFromLines($lines);
    }

    /**
     * @return array{parcels: array<int, array<string, mixed>>, parcel_summary: array<string, mixed>, freight_plan: array<string, mixed>|null}
     */
    public function buildForOrder(Order $order): array
    {
        $order->loadMissing('items.product');

        $lines = $order->items->map(function ($item, int $index) {
            if (! $item->product instanceof Product) {
                throw new RuntimeException('Shipping profile is missing for ordered item #'.($index + 1).'.');
            }

            return [
                'product' => $item->product,
                'quantity' => max(1, (int) $item->quantity),
                'selected_variants' => is_array($item->variant_details ?? null) ? $item->variant_details : null,
            ];
        })->all();

        return $this->buildFromLines($lines);
    }

    /**
     * @param  array<int, array{product: Product, quantity: int, selected_variants?: array<string, mixed>|null}>  $lines
     * @return array{parcels: array<int, array<string, mixed>>, parcel_summary: array<string, mixed>, freight_plan: array<string, mixed>|null}
     */
    private function buildFromLines(array $lines): array
    {
        $units = [];
        $freightItems = [];
        $dividerGroups = [];

        foreach ($lines as $line) {
            $product = $line['product'];
            $profile = $this->profileForProduct($product, $line['selected_variants'] ?? null);

            $profile['carrier'] = $this->routingPolicy->route(
                $this->applyPackagingAllowance($this->createDraftParcel($profile)),
                $profile['shipping_class'],
            );
            if (! $profile['complete_measurements'] && in_array($profile['carrier'], ['tuffnells', 'palletways'], true)) {
                $delivery = $profile['carrier'] === 'tuffnells' ? 'Tuffnells' : 'pallet';
                throw new ShippingQuoteException('shipping_measurements_missing', 'The weight and dimensions for "'.$product->name.'" need to be confirmed before '.$delivery.' delivery can be priced. Please contact us for a delivery quote.', $profile['carrier']);
            }
            $profile['shipping_class'] = $profile['carrier'] === 'palletways' ? 'freight' : 'standard';

            // A catalogue import can postdate the migration that marked existing divider bars.
            if (($product->is_divider_bar || $product->slug === 'divide-bar-srBX')
                && $profile['carrier'] === 'tuffnells' && $profile['length_cm'] === 250.0
                && $profile['width_cm'] <= 3.5 && $profile['height_cm'] <= 1.0) {
                $key = implode(':', [$product->id, $profile['weight_kg'], (int) $profile['ships_separately']]);
                $dividerGroups[$key] ??= ['profile' => $profile, 'quantity' => 0];
                $dividerGroups[$key]['quantity'] += $line['quantity'];

                continue;
            }

            for ($i = 0; $i < $line['quantity']; $i++) {
                $units[] = $profile;
                if ($profile['carrier'] === 'palletways') {
                    $freightItems[] = [
                        'product_id' => $product->id,
                        'product_name' => $product->name,
                        'quantity' => 1,
                    ];
                }
            }
        }

        if ($units === [] && $dividerGroups === []) {
            throw new ShippingQuoteException('shipping_basket_empty', 'Your basket has no items available for delivery. Please review your basket.');
        }

        // Packing metadata only: the gateway supplies carrier API / approved tariff prices.
        $freightPlan = null;
        if (count($freightItems) > 0) {
            $freightPlan = [
                'items' => collect($freightItems)
                    ->groupBy('product_id')
                    ->map(function ($group) {
                        $first = $group->first();

                        return [
                            'product_id' => $first['product_id'],
                            'product_name' => $first['product_name'],
                            'quantity' => $group->count(),
                        ];
                    })
                    ->values()
                    ->all(),
            ];
        }

        usort($units, function (array $left, array $right) {
            $leftVolume = $left['length_cm'] * $left['width_cm'] * $left['height_cm'];
            $rightVolume = $right['length_cm'] * $right['width_cm'] * $right['height_cm'];

            return $rightVolume <=> $leftVolume;
        });

        $draftParcels = [];
        foreach ($units as $unit) {
            if ($unit['ships_separately'] || $unit['carrier'] === 'palletways') {
                $draftParcels[] = $this->createDraftParcel($unit);

                continue;
            }

            $placed = false;
            foreach ($draftParcels as $index => $parcel) {
                if ($parcel['locked'] || ! $this->canAddUnit($parcel, $unit)) {
                    continue;
                }

                $draftParcels[$index] = $this->appendUnit($parcel, $unit);
                $placed = true;
                break;
            }

            if (! $placed) {
                $draftParcels[] = $this->createDraftParcel($unit);
            }
        }

        // Dedicated cartons already include packaging and cannot share space with other goods.
        $packed = array_map($this->applyPackagingAllowance(...), $draftParcels);
        foreach ($dividerGroups as $group) {
            foreach ($this->dividerCartons($group['profile'], $group['quantity']) as $carton) {
                $packed[] = $carton;
            }
        }

        $parcels = collect($packed)
            ->values()
            ->map(fn (array $parcel, int $index) => $this->finalizeParcel($parcel, $index + 1))
            ->all();

        $summary = [
            'parcel_count' => count($parcels),
            'carriers' => array_values(array_unique(array_column($parcels, 'carrier'))),
            'total_weight_kg' => round(collect($parcels)->sum(fn (array $parcel) => (float) ($parcel['weight'] ?? 0)), 3),
            'shipping_classes' => array_values(array_unique(array_merge(
                array_map(fn (array $parcel) => (string) ($parcel['shipping_class'] ?? 'standard'), $parcels),
                $freightPlan !== null ? ['freight'] : []
            ))),
            'contains_separate_parcels' => collect($parcels)->contains(fn (array $parcel) => (bool) ($parcel['ships_separately'] ?? false)),
        ];

        return [
            'parcels' => $parcels,
            'parcel_summary' => $summary,
            'freight_plan' => $freightPlan,
        ];
    }

    /** Balance the fewest cartons that meet both the bar count and gross weight limits. */
    private function dividerCartons(array $profile, int $quantity): iterable
    {
        $availableGrams = (int) round(($this->routingPolicy->tuffnellsParcelWeightLimitKg() - self::DIVIDER_TARE_KG) * 1000);
        $barGrams = (int) round($profile['weight_kg'] * 1000);
        if ($availableGrams < $barGrams) {
            throw new ShippingQuoteException('tuffnells_measurements_invalid', 'This packed divider bar order needs a separate delivery quote. Please contact us.', 'tuffnells');
        }
        $capacity = $profile['ships_separately'] ? 1 : min(self::DIVIDER_CAPACITY, intdiv($availableGrams, $barGrams));
        $count = (int) ceil($quantity / $capacity);
        if ($count > TuffnellsGateway::MAX_PARCELS
            || $quantity * $profile['weight_kg'] + $count * self::DIVIDER_TARE_KG > TuffnellsGateway::MAX_WEIGHT_KG) {
            throw new ShippingQuoteException('tuffnells_consignment_limit', 'This quantity needs a separate delivery quote. Please contact us.', 'tuffnells');
        }

        for ($i = 0; $i < $count; $i++) {
            $load = intdiv($quantity, $count) + (int) ($i < $quantity % $count);
            $carton = self::DIVIDER_CARTON + [
                'weight' => round($profile['weight_kg'] * $load + self::DIVIDER_TARE_KG, 3),
                'units' => array_fill(0, $load, $profile),
                'carrier' => $profile['carrier'],
                'shipping_class' => $profile['shipping_class'],
                'ships_separately' => $profile['ships_separately'],
            ];
            if (! $this->routingPolicy->accepts('tuffnells', $carton)) {
                throw new ShippingQuoteException('tuffnells_measurements_invalid', 'This packed divider bar order needs a separate delivery quote. Please contact us.', 'tuffnells');
            }

            yield $carton;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function profileForProduct(Product $product, ?array $selectedVariants = null): array
    {
        $selectedVariant = ProductVariantResolver::resolveSelectedVariant($product, $selectedVariants);
        $weight = round(max(0.01, (float) (($selectedVariant['shipping_weight_kg'] ?? $product->shipping_weight_kg) ?: config('services.shipping.default_parcel.weight', 2))), 3);
        $length = round(max(1, (float) (($selectedVariant['shipping_length_cm'] ?? $product->shipping_length_cm) ?: config('services.shipping.default_parcel.length', 30))), 2);
        $width = round(max(1, (float) (($selectedVariant['shipping_width_cm'] ?? $product->shipping_width_cm) ?: config('services.shipping.default_parcel.width', 20))), 2);
        $height = round(max(1, (float) (($selectedVariant['shipping_height_cm'] ?? $product->shipping_height_cm) ?: config('services.shipping.default_parcel.height', 10))), 2);
        $shippingClass = $product->shipping_class === 'freight' || ($selectedVariant['shipping_class'] ?? null) === 'freight'
            ? 'freight' : 'standard';
        $shipsSeparately = (bool) $product->ships_separately || (bool) ($selectedVariant['ships_separately'] ?? false);
        $variantOverride = $this->variantShippingOverride($product, $selectedVariants);

        if ($variantOverride['weight_kg'] !== null) {
            $weight = $variantOverride['weight_kg'];
        }
        if ($variantOverride['length_cm'] !== null) {
            $length = $variantOverride['length_cm'];
        }
        if ($variantOverride['width_cm'] !== null) {
            $width = $variantOverride['width_cm'];
        }
        if ($variantOverride['height_cm'] !== null) {
            $height = $variantOverride['height_cm'];
        }
        if ($variantOverride['shipping_class'] === 'freight') {
            $shippingClass = 'freight';
        }
        if ($variantOverride['ships_separately']) {
            $shipsSeparately = true;
        }

        $completeMeasurements = true;
        foreach (['weight_kg', 'length_cm', 'width_cm', 'height_cm'] as $field) {
            $value = $variantOverride[$field] ?? $selectedVariant['shipping_'.$field] ?? $product->{'shipping_'.$field};
            $completeMeasurements = $completeMeasurements && is_numeric($value) && is_finite((float) $value) && (float) $value > 0;
        }

        return [
            'product_id' => $product->id,
            'complete_measurements' => $completeMeasurements,
            'product_name' => $product->name,
            'shipping_class' => $shippingClass,
            'ships_separately' => $shipsSeparately,
            'weight_kg' => $weight,
            'length_cm' => $length,
            'width_cm' => $width,
            'height_cm' => $height,
        ];
    }

    /**
     * @param  array<string, mixed>  $unit
     * @return array<string, mixed>
     */
    private function createDraftParcel(array $unit): array
    {
        return [
            'units' => [$unit],
            'base_weight_kg' => (float) $unit['weight_kg'],
            'base_length_cm' => (float) $unit['length_cm'],
            'base_width_cm' => (float) $unit['width_cm'],
            'base_height_cm' => (float) $unit['height_cm'],
            'shipping_class' => (string) $unit['shipping_class'],
            'carrier' => $unit['carrier'] ?? null,
            'ships_separately' => (bool) $unit['ships_separately'],
            'locked' => (bool) $unit['ships_separately'] || ($unit['carrier'] ?? null) === 'palletways',
        ];
    }

    /**
     * @param  array<string, mixed>  $parcel
     * @param  array<string, mixed>  $unit
     * @return array<string, mixed>
     */
    private function appendUnit(array $parcel, array $unit): array
    {
        $parcel['units'][] = $unit;
        $parcel['base_weight_kg'] += (float) $unit['weight_kg'];
        $parcel['base_length_cm'] = max((float) $parcel['base_length_cm'], (float) $unit['length_cm']);
        $parcel['base_width_cm'] = max((float) $parcel['base_width_cm'], (float) $unit['width_cm']);
        $parcel['base_height_cm'] += (float) $unit['height_cm'];

        return $parcel;
    }

    /**
     * @param  array<string, mixed>  $parcel
     * @param  array<string, mixed>  $unit
     */
    private function canAddUnit(array $parcel, array $unit): bool
    {
        if ($parcel['carrier'] !== $unit['carrier']) {
            return false;
        }

        $candidate = $this->appendUnit($parcel, $unit);
        $candidate = $this->applyPackagingAllowance($candidate);

        return $this->routingPolicy->accepts($unit['carrier'], $candidate)
            && ($unit['carrier'] !== 'dpd' || ! $this->routingPolicy->requiresDpdSpecialHandling($candidate));
    }

    /**
     * @param  array<string, mixed>  $parcel
     * @return array<string, mixed>
     */
    private function applyPackagingAllowance(array $parcel): array
    {
        $padding = max(0, (float) config('services.shipping.packaging.padding_cm', 1));
        $tareWeight = max(0, (float) config('services.shipping.packaging.tare_weight_kg', 0.15));

        $parcel['length'] = round((float) $parcel['base_length_cm'] + ($padding * 2), 2);
        $parcel['width'] = round((float) $parcel['base_width_cm'] + ($padding * 2), 2);
        $parcel['height'] = round((float) $parcel['base_height_cm'] + ($padding * 2), 2);
        $parcel['weight'] = round((float) $parcel['base_weight_kg'] + $tareWeight, 3);

        if (($parcel['carrier'] ?? null) === 'palletways') {
            $parcel['height'] += max(0, (float) config('services.shipping.carriers.palletways.packaging.height_cm', 15));
            $parcel['weight'] += max(0, (float) config('services.shipping.carriers.palletways.packaging.tare_weight_kg', 20));
            $parcel['height'] = round($parcel['height'], 2);
            $parcel['weight'] = round($parcel['weight'], 3);
        }

        return $parcel;
    }

    /**
     * @param  array<string, mixed>  $parcel
     * @return array<string, mixed>
     */
    private function finalizeParcel(array $parcel, int $index): array
    {
        $itemBreakdown = collect($parcel['units'])
            ->groupBy('product_id')
            ->map(function ($units) {
                $first = $units->first();

                return [
                    'product_id' => $first['product_id'],
                    'product_name' => $first['product_name'],
                    'quantity' => $units->count(),
                ];
            })
            ->values()
            ->all();

        return [
            'reference' => 'parcel_'.$index,
            'carrier' => $parcel['carrier'],
            'length' => (float) $parcel['length'],
            'width' => (float) $parcel['width'],
            'height' => (float) $parcel['height'],
            'distance_unit' => 'cm',
            'weight' => (float) $parcel['weight'],
            'mass_unit' => 'kg',
            'shipping_class' => (string) $parcel['shipping_class'],
            'ships_separately' => (bool) $parcel['ships_separately'],
            'items' => $itemBreakdown,
        ];
    }

    /**
     * @return array{weight_kg:?float,length_cm:?float,width_cm:?float,height_cm:?float,shipping_class:?string,ships_separately:bool}
     */
    private function variantShippingOverride(Product $product, ?array $selectedVariants): array
    {
        if ((! $selectedVariants || count($selectedVariants) === 0) && ! ProductVariantResolver::usesCombinationMode($product)) {
            return [
                'weight_kg' => null,
                'length_cm' => null,
                'width_cm' => null,
                'height_cm' => null,
                'shipping_class' => null,
                'ships_separately' => false,
            ];
        }

        if (ProductVariantResolver::usesCombinationMode($product)) {
            $matchedVariant = ProductVariantResolver::resolveSelectedVariant($product, $selectedVariants);
            $resolvedSelections = collect($matchedVariant ? [$matchedVariant] : [])->values();
        } else {
            $resolvedSelections = collect($selectedVariants)->map(function ($selection, $option) use ($product) {
                $value = is_array($selection) ? ($selection['value'] ?? null) : null;
                if ($value === null) {
                    return null;
                }

                return collect($product->variants ?? [])->first(function ($variant) use ($option, $value) {
                    return (string) ($variant['option'] ?? '') === (string) $option
                        && (string) ($variant['value'] ?? '') === (string) $value;
                });
            })->filter(fn ($selection) => is_array($selection))->values();
        }

        if ($resolvedSelections->isEmpty()) {
            return [
                'weight_kg' => null,
                'length_cm' => null,
                'width_cm' => null,
                'height_cm' => null,
                'shipping_class' => null,
                'ships_separately' => false,
            ];
        }

        $classPriority = ['standard' => 1, 'freight' => 2];
        $shippingClass = $resolvedSelections
            ->map(fn (array $selection) => (string) ($selection['shipping_class'] ?? ''))
            ->filter(fn (string $value) => array_key_exists($value, $classPriority))
            ->sortByDesc(fn (string $value) => $classPriority[$value])
            ->first();

        return [
            'weight_kg' => $this->maxVariantNumeric($resolvedSelections->pluck('shipping_weight_kg')->all(), 0.01, 999.999, 3),
            'length_cm' => $this->maxVariantNumeric($resolvedSelections->pluck('shipping_length_cm')->all(), 1, 999.99, 2),
            'width_cm' => $this->maxVariantNumeric($resolvedSelections->pluck('shipping_width_cm')->all(), 1, 999.99, 2),
            'height_cm' => $this->maxVariantNumeric($resolvedSelections->pluck('shipping_height_cm')->all(), 1, 999.99, 2),
            'shipping_class' => $shippingClass ?: null,
            'ships_separately' => $resolvedSelections->contains(fn (array $selection) => (bool) ($selection['ships_separately'] ?? false)),
        ];
    }

    /**
     * @param  array<int, mixed>  $values
     */
    private function maxVariantNumeric(array $values, float $min, float $max, int $precision): ?float
    {
        $numbers = collect($values)
            ->filter(fn ($value) => $value !== null && $value !== '')
            ->map(function ($value) use ($min, $max, $precision) {
                if (! is_numeric($value)) {
                    return null;
                }

                $numeric = (float) $value;
                if ($numeric < $min || $numeric > $max) {
                    return null;
                }

                return round($numeric, $precision);
            })
            ->filter(fn ($value) => $value !== null)
            ->values();

        return $numbers->isNotEmpty() ? (float) $numbers->max() : null;
    }
}
