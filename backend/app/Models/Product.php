<?php

namespace App\Models;

use App\Models\Concerns\NormalizesMediaUrls;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    use HasFactory, NormalizesMediaUrls;

    protected $fillable = [
        'name',
        'product_code',
        'show_variant_in_title',
        'slug',
        'variant_mode',
        'variant_options',
        'frontend_variant_layout',
        'selection_table_config',
        'price',
        'quantity_price_tiers',
        'price_on_request',
        'old_price',
        'image',
        'gallery',
        'search_title',
        'meta_description',
        'image_alt_texts',
        'description',
        'pdf_download_enabled',
        'product_category_id',
        'tags',
        'badge',
        'featured',
        'active',
        'order',
        'stock_quantity',
        'track_stock',
        'shipping_weight_kg',
        'shipping_length_cm',
        'shipping_width_cm',
        'shipping_height_cm',
        'shipping_class',
        'ships_separately',
        'freight_delivery_price',
        'specifications',
        'variants',
        'variant_table_columns',
    ];

    protected $attributes = ['pdf_download_enabled' => true];

    protected $hidden = ['is_divider_bar', 'inventory_version', 'catalogItems'];

    public function catalogItems()
    {
        return $this->hasMany(CatalogItem::class)->whereNull('retired_at');
    }

    public function attributesToArray(): array
    {
        $attributes = parent::attributesToArray();
        // Only the admin resource exposes editor state and stable inventory keys.
        unset($attributes['variant_table_columns']['pending_attributes']);
        if (is_array($attributes['variants'] ?? null)) {
            foreach ($attributes['variants'] as &$variant) {
                if (is_array($variant)) {
                    unset($variant['item_id'], $variant['dimension_unit'], $variant['size_group']);
                }
            }
        }

        return $attributes;
    }

    protected $appends = ['image_alt'];

    protected $casts = [
        'pdf_download_enabled' => 'boolean',
        'price_on_request' => 'boolean',
        'quantity_price_tiers' => 'array',
        'show_variant_in_title' => 'boolean',
        'variant_options' => 'array',
        'selection_table_config' => 'array',
        'gallery' => 'array',
        'tags' => 'array',
        'featured' => 'boolean',
        'active' => 'boolean',
        'track_stock' => 'boolean',
        'shipping_weight_kg' => 'float',
        'shipping_length_cm' => 'float',
        'shipping_width_cm' => 'float',
        'shipping_height_cm' => 'float',
        'ships_separately' => 'boolean',
        'freight_delivery_price' => 'float',
        'specifications' => 'array',
        'variants' => 'array',
        'variant_table_columns' => 'array',
    ];

    public function publicProductCode(): ?string
    {
        return empty($this->specifications['Specification review']) ? $this->product_code : null;
    }

    public function category()
    {
        return $this->belongsTo(ProductCategory::class, 'product_category_id');
    }

    public function getImageAttribute($value)
    {
        return $this->normalizeMediaUrl($value);
    }

    public function getGalleryAttribute($value)
    {
        return $this->normalizeMediaArray($value);
    }

    /** Upload URLs can have different hosts in the editor and on the storefront. */
    public static function photoKey(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH) ?: '';
        if (str_starts_with($path, '/storage/')) {
            return $path;
        }
        if (str_starts_with($path, 'storage/')) {
            return '/'.$path;
        }
        if (str_starts_with($path, 'uploads/')) {
            return '/storage/'.$path;
        }

        return $url;
    }

    public function setImageAltTextsAttribute(?array $values): void
    {
        $stored = [];
        foreach ($values ?? [] as $url => $alt) {
            if (filled($alt)) {
                $stored[self::photoKey($url)] = trim($alt);
            }
        }
        $this->attributes['image_alt_texts'] = $stored ? json_encode($stored, JSON_THROW_ON_ERROR) : null;
    }

    /** Expose captions using the same URLs as image and gallery, in their current order. */
    public function getImageAltTextsAttribute(?string $value): array
    {
        $stored = json_decode($value ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        if (! $stored) {
            return [];
        }
        $captions = [];
        $gallery = $this->gallery;
        foreach (array_filter([$this->image, ...(is_array($gallery) ? $gallery : [])], 'is_string') as $url) {
            $key = self::photoKey($url);
            if (isset($stored[$key])) {
                $captions[$url] = $stored[$key];
            }
        }

        return $captions;
    }

    public function getImageAltAttribute(): ?string
    {
        return $this->image_alt_texts[$this->image] ?? null;
    }

    public function orderItems()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function reviews()
    {
        return $this->hasMany(ProductReview::class);
    }
}
