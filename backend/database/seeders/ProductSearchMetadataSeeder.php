<?php

namespace Database\Seeders;

use App\Models\Product;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class ProductSearchMetadataSeeder extends Seeder
{
    public function run(): void
    {
        $catalogue = File::json(database_path('content/product-search-metadata.json'), JSON_THROW_ON_ERROR);
        $updated = DB::transaction(function () use ($catalogue) {
            $count = 0;
            foreach (Product::whereIn('slug', array_keys($catalogue))->orderBy('id')->lockForUpdate()->get() as $product) {
                $entry = $catalogue[$product->slug];
                $copy = ($entry['previous_listing']['name'] ?? null) === $product->name ? $entry['previous_listing'] : $entry;
                foreach (['search_title', 'meta_description'] as $field) {
                    if (blank($product->$field)) {
                        $product->$field = $copy[$field];
                    }
                }

                $captions = $product->image_alt_texts;
                $original = $captions;
                foreach (array_filter([$product->image, ...($product->gallery ?? [])], 'is_string') as $url) {
                    $text = $entry['image_alt_texts'][Product::photoKey($url)] ?? null;
                    if ($text !== null) {
                        $captions[$url] ??= $text;
                    }
                }
                if ($captions !== $original) {
                    $product->image_alt_texts = $captions;
                }
                if ($product->description && ! empty($entry['inline_alt_texts'])) {
                    $product->description = $this->applyInlineCaptions($product->description, $entry['inline_alt_texts']);
                }
                if ($product->isDirty()) {
                    $product->save();
                    $count++;
                }
            }

            return $count;
        });
        $this->command?->info("Updated search metadata for {$updated} products.");
    }

    /** Change only the alt attribute on a reviewed image and preserve subsequent edits by the owner. */
    private function applyInlineCaptions(string $html, array $captions): string
    {
        return preg_replace_callback('~<img\b(?:[^>"\']++|"[^"]*"|\'[^\']*\')*>~i', static function ($matches) use ($captions) {
            $tag = $matches[0];
            if (! preg_match('~\ssrc\s*=\s*(["\'])(.*?)\1~is', $tag, $src)) {
                return $tag;
            }
            $entry = $captions[Product::photoKey(html_entity_decode($src[2], ENT_QUOTES | ENT_HTML5))] ?? null;
            if ($entry === null) {
                return $tag;
            }
            $attribute = ' alt="'.e($entry['text']).'"';
            if (preg_match('~\salt\s*=\s*(["\'])(.*?)\1~is', $tag, $alt, PREG_OFFSET_CAPTURE)) {
                $current = html_entity_decode($alt[2][0], ENT_QUOTES | ENT_HTML5);
                if ($current === $entry['text'] || ($current !== '' && ! in_array($current, $entry['previous'] ?? [], true))) {
                    return $tag;
                }

                return substr_replace($tag, $attribute, $alt[0][1], strlen($alt[0][0]));
            }

            return substr_replace($tag, $attribute, 4, 0);
        }, $html);
    }
}
