<?php

namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
