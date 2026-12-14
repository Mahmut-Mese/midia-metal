<?php

namespace App\Models;

use App\Models\Concerns\NormalizesMediaUrls;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class ProductCategory extends Model
{
    use HasFactory, NormalizesMediaUrls;

    protected $fillable = ['name', 'slug', 'image', 'description', 'meta_description', 'order', 'active'];

    protected $casts = ['active' => 'boolean'];

    public function getImageAttribute($value)
    {
        return $this->normalizeMediaUrl($value);
    }

    public function getSearchDescriptionAttribute(): ?string
    {
        $summary = $this->plainDescription($this->meta_description);
        if ($summary !== '') {
            return $summary;
        }

        $overview = $this->plainDescription($this->description);

        return $overview === '' ? null : Str::limit($overview, 155, '…', preserveWords: true);
    }

    private function plainDescription(?string $value): string
    {
        if (blank($value)) {
            return '';
        }

        $html = Str::markdown($value);
        $html = preg_replace('~<(script|style)\b[^>]*>.*?</\1\s*>~is', ' ', $html);
        $html = preg_replace('~<br\b[^>]*>|</(?:p|div|li|h[1-6])>~i', ' ', $html);

        return Str::squish(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public function products()
    {
        return $this->hasMany(Product::class);
    }
}
