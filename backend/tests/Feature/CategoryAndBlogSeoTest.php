<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Services\SeoMetaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class CategoryAndBlogSeoTest extends TestCase
{
    use RefreshDatabase;

    public function test_category_summary_handles_legacy_markup_and_preserves_editor_overrides(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $name = 'Extractor fans';
        $overview = '<p>Kitchen fans &amp; controls.</p><p>Check the size.</p>';
        $record = $this->postJson('/api/admin/product-categories', [
            'name' => $name, 'description' => $overview, 'active' => true,
        ])->assertCreated()->json();
        $admin = '/api/admin/product-categories/'.$record['id'];
        $public = '/api/v1/product-categories/'.$record['slug'];
        $this->getJson($public)->assertOk()->assertJsonPath('search_description', 'Kitchen fans & controls. Check the size.');

        $this->putJson($admin, ['name' => $name, 'meta_description' => 'Compare **fans** & controls.'])->assertOk();
        $this->putJson($admin, ['name' => $name])->assertOk();
        $this->putJson($admin, ['name' => $name, 'meta_description' => str_repeat('x', 501)])
            ->assertUnprocessable()->assertJsonValidationErrors('meta_description');
        $this->getJson($public)->assertOk()->assertJsonPath('search_description', 'Compare fans & controls.')
            ->assertJsonPath('description', $overview);
        $meta = app(SeoMetaService::class)->buildSeoMeta(Request::create('/shop/category/'.$record['slug']));
        $this->assertSame('Compare fans & controls.', $meta['description']);
    }

    public function test_blog_metadata_edits_preserve_article_copy_and_replaced_photos_drop_the_old_description(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $title = 'Workshop tour';
        $content = '<p>Inside the fabrication workshop.</p>';
        $alt = 'Folding press in the workshop.';
        $record = $this->postJson('/api/admin/blog', [
            'title' => $title, 'content' => $content, 'active' => true,
            'image' => '/images/workshop.jpg', 'image_alt' => $alt,
        ])->assertCreated()->json();
        $admin = '/api/admin/blog/'.$record['id'];
        $this->putJson($admin, ['title' => $title])->assertOk()
            ->assertJsonPath('image_alt', $alt)->assertJsonPath('content', $content);
        $this->putJson($admin, ['title' => $title, 'image_alt' => str_repeat('x', 501)])
            ->assertUnprocessable()->assertJsonValidationErrors('image_alt');
        $meta = app(SeoMetaService::class)->buildSeoMeta(Request::create('/blog/'.$record['slug']));
        $this->assertSame($alt, $meta['image_alt']);
        $this->putJson($admin, ['title' => $title, 'image' => '/images/welding.jpg'])
            ->assertOk()->assertJsonPath('image_alt', null)->assertJsonPath('content', $content);
    }
}
