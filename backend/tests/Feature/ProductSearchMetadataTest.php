<?php

namespace Tests\Feature;

use App\Models\Product;
use Database\Seeders\ProductSearchMetadataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductSearchMetadataTest extends TestCase
{
    use RefreshDatabase;

    public function test_captions_follow_the_photo_across_hosts_and_gallery_changes(): void
    {
        $product = Product::factory()->create([
            'image' => 'uploads/bowl.top.jpg',
            'gallery' => ['uploads/base.jpg?v=1', '/images/drawing.webp'],
            'image_alt_texts' => [
                'https://old.example/storage/uploads/bowl.top.jpg' => 'Top of the bowl.',
                'uploads/base.jpg?v=1' => 'Underside.',
                '/images/drawing.webp' => 'Dimension drawing.',
            ],
        ])->fresh();
        $this->assertSame('Top of the bowl.', $product->image_alt);
        $this->assertSame(['Underside.', 'Dimension drawing.'], array_map(fn ($url) => $product->image_alt_texts[$url], $product->gallery));

        $product->update(['image' => '/storage/uploads/replacement.jpg', 'gallery' => array_reverse($product->gallery)]);
        $product->refresh();
        $this->assertNull($product->image_alt);
        $this->assertSame(['Dimension drawing.', 'Underside.'], array_values($product->image_alt_texts));
    }

    public function test_catalogue_import_fills_reviewed_fields_and_preserves_owner_edits(): void
    {
        $inline = '/storage/uploads/1794498580_fWgGRj19Xe.png';
        $product = Product::factory()->create([
            'slug' => 'divide-bar-srBX',
            'image' => '/storage/uploads/1794499338_qU5oRdXrTH.png',
            'gallery' => ['/storage/uploads/new-detail.jpg'],
            'description' => '<p>Original copy.</p><img src="'.$inline.'" alt="">',
            'meta_description' => 'Written by the product owner.',
        ]);
        $this->seed(ProductSearchMetadataSeeder::class);
        $product->refresh();
        $this->assertSame('Stainless steel cladding divider bar, 2500 × 30 mm', $product->search_title);
        $this->assertSame('Written by the product owner.', $product->meta_description);
        $this->assertNotEmpty($product->image_alt);
        $this->assertArrayNotHasKey($product->gallery[0], $product->image_alt_texts);
        $this->assertStringContainsString('<p>Original copy.</p><img src="'.$inline.'" alt="Cross-section', $product->description);

        $product->update(['image_alt_texts' => [$product->image => 'Edited caption.'],
            'description' => '<p>Updated copy.</p><img src="'.$inline.'" alt="Edited inline photo.">']);
        $this->seed(ProductSearchMetadataSeeder::class);
        $product->refresh();
        $this->assertSame('Edited caption.', $product->image_alt);
        $this->assertStringContainsString('alt="Edited inline photo."', $product->description);
        $this->assertDatabaseCount('products', 1);
    }
}
