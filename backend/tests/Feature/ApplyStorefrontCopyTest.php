<?php

namespace Tests\Feature;

use App\Models\BlogPost;
use App\Models\Faq;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ApplyStorefrontCopyTest extends TestCase
{
    use RefreshDatabase;

    private function catalogue(): array
    {
        $product = Product::factory()->tracked(7)->create([
            'image' => '/storage/uploads/bowl.jpg',
            'price' => '£19.00',
            'product_code' => 'BOWL-19',
        ]);
        $article = BlogPost::create([
            'title' => 'Measuring a sink', 'slug' => 'measuring-a-sink', 'image' => '/images/sink.jpg',
            'content' => '<h2>Depth</h2><p>Original.</p><h2>Width</h2><p>Keep me.</p>',
        ]);
        $files = File::partialMock();
        $files->shouldReceive('json')->with(database_path('content/storefront-copy.json'), JSON_THROW_ON_ERROR)->andReturn([
            'products' => [$product->id => [
                'slug' => $product->slug,
                'fields' => ['name' => 'Weld-in bowl', 'price' => '£1', 'stock_quantity' => 0, 'product_code' => 'OTHER'],
            ]],
            'categories' => [], 'services' => [], 'projects' => [],
            'articles' => [$article->id => [
                'slug' => $article->slug, 'image' => $article->image, 'fields' => ['image_alt' => 'Sink in a worktop'],
                'section' => 'Depth', 'addition' => 'Check the bowl depth.',
            ]],
            'settings' => ['site_name' => 'Midia Metal'],
            'faq' => ['question' => 'Can I send a drawing?', 'answer' => 'Yes.'],
        ]);
        $files->shouldReceive('json')->with(database_path('content/product-search-metadata.json'), JSON_THROW_ON_ERROR)->andReturn([
            $product->slug => [
                'search_title' => 'Sink bowl', 'meta_description' => 'A bowl for welding into a counter.',
                'image_alt_texts' => ['/storage/uploads/bowl.jpg' => 'Bowl viewed from above'],
            ],
        ]);

        return [$product, $article];
    }

    private function preview(): string
    {
        $this->assertSame(0, Artisan::call('catalogue:storefront-copy'));
        $this->assertSame(1, preg_match('/--apply=([a-f0-9]{64})/', Artisan::output(), $matches));

        return $matches[1];
    }

    public function test_only_the_reviewed_copy_changes_and_a_repeat_is_a_no_op(): void
    {
        [$product, $article] = $this->catalogue();
        $token = $this->preview();
        $this->assertSame($product->name, $product->fresh()->name);
        $this->assertSame(0, Faq::count());
        $this->artisan('catalogue:storefront-copy', ['--apply' => $token])->assertSuccessful();
        $product->refresh();
        $this->assertSame('Weld-in bowl', $product->name);
        $this->assertSame('Sink bowl', $product->search_title);
        $this->assertSame('Bowl viewed from above', $product->image_alt);
        $this->assertSame('£19.00', $product->price);
        $this->assertSame(7, $product->stock_quantity);
        $this->assertSame('BOWL-19', $product->product_code);
        $this->assertSame("<h2>Depth</h2><p>Original.</p>\n<p>Check the bowl depth.</p>\n<h2>Width</h2><p>Keep me.</p>", $article->fresh()->content);
        $this->artisan('catalogue:storefront-copy')->expectsOutput('All reviewed content is already in place.')->assertSuccessful();
        $this->assertSame(1, Faq::count());
    }

    public function test_stale_preview_or_replaced_photograph_blocks_the_whole_import(): void
    {
        [$product, $article] = $this->catalogue();
        $token = $this->preview();
        $product->update(['name' => 'Edited in admin']);
        $this->artisan('catalogue:storefront-copy', ['--apply' => $token])->assertFailed();
        $this->assertSame('Edited in admin', $product->fresh()->name);
        $token = $this->preview();
        $product->update(['image' => '/storage/uploads/new.jpg']);
        $this->artisan('catalogue:storefront-copy', ['--apply' => $token])->assertFailed();
        $this->assertSame($article->content, $article->fresh()->content);
        $this->assertSame(0, Faq::count());
    }

    public function test_mapping_requires_the_exact_product_slug_and_preserves_the_previous_record(): void
    {
        [$original] = $this->catalogue();
        $slug = $original->slug;
        $original->update(['slug' => 'old-test-product']);
        $target = Product::factory()->create(['image' => $original->image]);
        $options = ['--product-id' => ["{$original->id}:{$target->id}"]];
        $this->artisan('catalogue:storefront-copy', $options)->assertFailed();
        $target->update(['slug' => $slug]);
        $this->artisan('catalogue:storefront-copy')->assertFailed();
        $this->assertSame(0, Artisan::call('catalogue:storefront-copy', $options));
        $this->assertSame(1, preg_match('/--apply=([a-f0-9]{64})/', Artisan::output(), $matches));
        $this->artisan('catalogue:storefront-copy', $options + ['--apply' => $matches[1]])->assertSuccessful();
        $this->assertSame('Weld-in bowl', $target->fresh()->name);
        $this->assertSame($original->name, $original->fresh()->name);
    }
}
