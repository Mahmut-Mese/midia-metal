<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Channels\AmazonSandbox;
use App\Channels\ChannelDrafts;
use App\Channels\ChannelPreparation;
use App\Inventory\ProductCodes;
use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Shared validation for both store and update product operations.
 *
 * Existing sizes use permanent IDs. New sizes can reference their
 * position in this request until inventory assigns their IDs.
 */
class SaveProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Auth handled by admin.only middleware
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('product_code'))) {
            $this->merge(['product_code' => strtoupper(trim($this->input('product_code')))]);
        }
    }

    public function messages(): array
    {
        return [
            'product_code.required' => 'Enter a product code (SKU) or choose the recommendation.',
            'product_code.regex' => 'Start the product code with a letter or number. Use letters, numbers, dots, underscores or hyphens.',
            'initial_channels.prohibited' => 'Set a fixed price before choosing sales channels.',
            'initial_channels.*.channel.distinct' => 'Select each sales channel only once.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        // ProductController normalizes column sections. Keep their existing JSON,
        // including empty arrays, while validating the optional editor metadata.
        $validator->excludeUnvalidatedArrayKeys = false;

        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $previousMaximum = 0;
            foreach (collect($this->input('quantity_price_tiers', []) ?? [])->sortBy('min_quantity') as $index => $tier) {
                $minimum = (int) $tier['min_quantity'];
                $maximum = isset($tier['max_quantity']) ? (int) $tier['max_quantity'] : null;
                if ($maximum !== null && $maximum < $minimum) {
                    $validator->errors()->add("quantity_price_tiers.$index.max_quantity", 'The maximum quantity must be at least the minimum quantity.');
                }
                if ($previousMaximum === null || $minimum <= $previousMaximum) {
                    $validator->errors()->add("quantity_price_tiers.$index.min_quantity", 'Quantity price ranges must not overlap.');
                }
                $previousMaximum = $previousMaximum === null || $maximum === null ? null : max($previousMaximum, $maximum);
            }
        });
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $product = $this->route('product');
        $perSizeChanges = $product || in_array($this->input('publication_action'), ['draft', 'publish'], true);
        $simple = $product instanceof Product && ! $product->variants && ! $product->price_on_request;
        $requireCount = $simple && ! $this->input('variants') && ! $this->boolean('price_on_request')
            && $this->boolean('track_stock', $product->track_stock);

        return [
            'name' => 'required|string|max:255',
            'product_code' => [...($product ? ['sometimes'] : []), 'required', 'string', 'max:40', 'regex:'.ProductCodes::FORMAT],
            'show_variant_in_title' => 'boolean',
            'variant_mode' => 'nullable|string|in:legacy,combination',
            'variant_options' => 'nullable|array',
            'frontend_variant_layout' => 'nullable|string|in:default,selection_table',
            'selection_table_config' => 'nullable|array',
            'price_on_request' => 'boolean',
            'price' => [$this->boolean('price_on_request') ? 'nullable' : 'required', 'string', 'regex:/^\s*£?\s*\d+(?:,\d{3})*(?:\.\d{1,2})?\s*$/'],
            'quantity_price_tiers' => 'nullable|array|list|max:100',
            'quantity_price_tiers.*' => 'required|array:min_quantity,max_quantity,price',
            'quantity_price_tiers.*.min_quantity' => 'required|integer|min:1|max:999',
            'quantity_price_tiers.*.max_quantity' => 'nullable|integer|min:1|max:999',
            'quantity_price_tiers.*.price' => 'required|numeric|min:0|decimal:0,2',
            'image' => 'nullable|string',
            'gallery' => 'nullable|array',
            'search_title' => 'nullable|string|max:255',
            'meta_description' => 'nullable|string|max:500',
            'image_alt_texts' => 'nullable|array',
            'image_alt_texts.*' => 'nullable|string|max:500',
            'description' => 'nullable|string',
            'pdf_download_enabled' => 'boolean',
            'product_category_id' => 'nullable|integer|exists:product_categories,id',
            'tags' => 'nullable|array',
            'badge' => 'nullable|string',
            'old_price' => ['nullable', 'string', 'regex:/^\s*£?\s*\d+(?:,\d{3})*(?:\.\d{1,2})?\s*$/'],
            'featured' => 'boolean',
            'publication_action' => AmazonSandbox::available() ? 'sometimes|required|in:draft,publish,deactivate' : 'missing',
            'draft_token' => $product && AmazonSandbox::available() ? 'sometimes|required|uuid' : 'missing',
            'active' => match ($this->input('publication_action')) {
                'publish' => 'required|boolean|accepted',
                'deactivate' => 'required|boolean|declined',
                default => 'boolean',
            },
            'order' => 'integer',
            'track_stock' => 'boolean',
            'inventory_version' => [$product && $this->has('publication_action') ? 'required' : 'sometimes', 'integer', 'min:0'],
            'initial_channels' => $product ? 'missing' : [
                Rule::prohibitedIf($this->boolean('price_on_request')), 'array', 'list', 'max:'.count(ChannelDrafts::DESTINATIONS),
            ],
            'initial_channels.*' => 'required|array:channel,price_override_pence',
            'initial_channels.*.channel' => ['bail', 'required', 'string', 'distinct:strict', Rule::in(ChannelDrafts::DESTINATIONS)],
            'initial_channels.*.price_override_pence' => 'nullable|integer:strict|min:1|max:99999999',
            'channel_changes' => $perSizeChanges ? 'sometimes|array|list|max:600' : 'prohibited',
            'channel_changes.*' => 'required|array:item_id,variant_index,channel,selected,price_override_pence',
            'channel_changes.*.item_id' => 'required_without:channel_changes.*.variant_index|uuid',
            'channel_changes.*.variant_index' => 'missing_with:channel_changes.*.item_id|integer:strict|min:0',
            'channel_changes.*.channel' => ['required', Rule::in(ChannelDrafts::DESTINATIONS)],
            'channel_changes.*.selected' => 'required|boolean',
            'channel_changes.*.price_override_pence' => 'nullable|integer|min:1|max:99999999',
            'preparation_changes' => $perSizeChanges ? 'sometimes|array|list|max:600' : 'prohibited',
            'preparation_changes.*' => 'required|array:item_id,variant_index,amazon_allocated,ebay_allocated,'.implode(',', ChannelPreparation::FIELDS),
            'preparation_changes.*.item_id' => 'required_without:preparation_changes.*.variant_index|uuid|distinct',
            'preparation_changes.*.variant_index' => 'missing_with:preparation_changes.*.item_id|integer:strict|min:0|distinct',
            'preparation_changes.*.brand' => 'nullable|string|max:128',
            'preparation_changes.*.manufacturer' => 'nullable|string|max:128',
            'preparation_changes.*.mpn' => 'nullable|string|max:128',
            'preparation_changes.*.gtin' => ['bail', 'nullable', 'string', function ($attribute, $value, $fail) {
                if (! ChannelPreparation::validGtin($value)) {
                    $fail('Enter a valid 8, 12, 13 or 14 digit GTIN including its check digit.');
                }
            }],
            'preparation_changes.*.gtin_exemption' => 'nullable|string|max:255',
            'preparation_changes.*.amazon_category' => 'nullable|string|max:255',
            'preparation_changes.*.ebay_category' => 'nullable|string|max:255',
            'preparation_changes.*.unit_cost_pence' => 'nullable|integer|min:0|max:99999999',
            'preparation_changes.*.packaging_pence' => 'nullable|integer|min:0|max:99999999',
            'preparation_changes.*.shipping_cost_pence' => 'nullable|integer|min:0|max:99999999',
            'preparation_changes.*.amazon_fee_bps' => 'nullable|integer|min:0|max:10000',
            'preparation_changes.*.ebay_fee_bps' => 'nullable|integer|min:0|max:10000',
            'preparation_changes.*.amazon_allocated' => 'sometimes|nullable|integer|min:0|max:2147483647',
            'preparation_changes.*.ebay_allocated' => 'sometimes|nullable|integer|min:0|max:2147483647',
            'preparation_changes.*.amazon_match' => 'sometimes|required|string|in:unreviewed,new,external,link',
            'preparation_changes.*.ebay_match' => 'sometimes|required|string|in:unreviewed,new,external,link',
            'preparation_changes.*.amazon_listing_id' => 'nullable|string|max:128',
            'preparation_changes.*.ebay_listing_id' => 'nullable|string|max:128',
            'stock_quantity' => ($requireCount ? 'required' : 'nullable').'|integer|min:0|max:2147483647',
            'sku' => 'nullable|string|max:40',
            'item_id' => $product ? 'nullable|uuid' : 'prohibited',
            'safety_stock' => 'nullable|integer|min:0|max:2147483647',
            'variants.*' => 'array',
            'variants.*.item_id' => $product ? 'nullable|uuid|distinct' : 'prohibited',
            'variants.*.sku' => 'nullable|string|max:40',
            'variants.*.stock' => 'nullable|integer|min:0|max:2147483647',
            'variants.*.safety_stock' => 'nullable|integer|min:0|max:2147483647',
            'variants.*.dimension_unit' => 'sometimes|required|string|in:mm,cm,m',
            'variants.*.size_group' => 'sometimes|required|string|max:64',
            'shipping_weight_kg' => 'nullable|numeric|min:0.01|max:999.999',
            'shipping_length_cm' => 'nullable|numeric|min:0.01|max:999.99',
            'shipping_width_cm' => 'nullable|numeric|min:0.01|max:999.99',
            'shipping_height_cm' => 'nullable|numeric|min:0.01|max:999.99',
            'shipping_class' => 'nullable|string|in:standard,freight',
            'ships_separately' => 'nullable|boolean',
            'freight_delivery_price' => 'nullable|numeric|min:0|max:9999.99',
            'specifications' => 'nullable|array',
            'variants' => $this->boolean('price_on_request') || $simple ? 'nullable|array' : 'required|array|min:1',
            'variant_table_columns' => 'nullable|array',
            'variant_table_columns.dimension_unit' => 'sometimes|required|string|in:mm,cm,m',
            'variant_table_columns.pending_attributes' => 'sometimes|array|list',
            'variant_table_columns.pending_attributes.*' => 'bail|required|string|max:255|distinct:ignore_case',
        ];
    }
}
