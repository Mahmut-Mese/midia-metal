<?php

namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class SearchCatalogueReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_numeric_slug_takes_precedence_over_another_products_id(): void
    {
        $number = Product::factory()->withCategory()->create(['slug' => 'original-fan']);
        $named = Product::factory()->withCategory()->create(['slug' => (string) $number->id]);
        $this->getJson('/api/v1/products/'.$number->id)->assertOk()->assertJsonPath('id', $named->id);
        $this->getJson('/api/v1/products/'.$number->id.'-absent')->assertNotFound();
    }

    public function test_reviewed_corrections_have_a_dry_run_protect_new_edits_and_can_be_retried(): void
    {
        $product = Product::factory()->withCategory()->make([
            'name' => 'Helios GBW 400/4 T120', 'slug' => 'helios-gbw-4004-t120-400mm-high-temperature-gigabox-centrifugal-fan-single-phase-120c-pPMC',
            'specifications' => ['Finish' => 'Silver'],
        ]);
        $product->id = 115;
        $product->save();
        $this->artisan('catalogue:reconcile-search')->assertSuccessful();
        $this->assertSame(['Finish' => 'Silver'], $product->fresh()->specifications);
        $this->artisan('catalogue:reconcile-search --apply')->assertSuccessful();
        $facts = $product->fresh()->specifications;
        $this->assertSame('Helios', $facts['Manufacturer']);
        $this->assertSame('05772', $facts['MPN']);
        $this->assertSame('Silver', $facts['Finish']);
        $this->artisan('catalogue:reconcile-search --apply')->expectsOutputToContain('0 changes')->assertSuccessful();
        $product->update(['specifications' => ['Manufacturer' => 'Reviewed by owner']]);
        $this->artisan('catalogue:reconcile-search --apply')->assertFailed();
        $this->assertSame(['Manufacturer' => 'Reviewed by owner'], $product->fresh()->specifications);
    }

    public function test_qa_uses_its_reviewed_description_and_own_upload_path(): void
    {
        $live = '<img src="https://midiametal.com/storage/filter.jpg">';
        $qa = '<img src="https://test.midiametal.com/storage/filter.jpg">';
        $local = '<img src="/storage/filter.jpg" alt="Mesh filter">';
        $product = Product::factory()->withCategory()->create(['description' => $qa]);
        $manifest = [
            'products' => [[
                'id' => $product->id,
                'slug' => $product->slug,
                'attributes' => ['description' => [
                    'was' => hash('sha256', $live),
                    'set' => str_replace('/storage/', 'https://midiametal.com/storage/', $local),
                    'qa' => ['was' => hash('sha256', $qa), 'set' => $local],
                ]],
            ]],
            'categories' => [],
            'articles' => [],
        ];
        File::partialMock()->shouldReceive('json')
            ->with(resource_path('data/search-catalogue-2026-12.json'), JSON_THROW_ON_ERROR)->andReturn($manifest);

        $this->artisan('catalogue:reconcile-search --apply')->assertFailed();
        $this->app->instance('env', 'qa');
        $this->artisan('catalogue:reconcile-search')->assertSuccessful();
        $this->assertSame($qa, $product->fresh()->description);
        $this->artisan('catalogue:reconcile-search --apply')->assertSuccessful();
        $this->assertSame($local, $product->fresh()->description);
        $this->artisan('catalogue:reconcile-search --apply')->expectsOutputToContain('0 changes')->assertSuccessful();

        $product->update(['description' => 'Edited in QA']);
        $this->artisan('catalogue:reconcile-search --apply')->assertFailed();
        $this->assertSame('Edited in QA', $product->fresh()->description);
    }
}
