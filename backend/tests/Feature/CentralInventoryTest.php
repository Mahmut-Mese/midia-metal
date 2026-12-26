<?php

namespace Tests\Feature;

use App\Inventory\CatalogInventory;
use App\Inventory\InventoryReservations;
use App\Models\AdminUser;
use App\Models\CatalogItem;
use App\Models\Order;
use App\Models\Product;
use App\Services\StripeGateway;
use App\Support\CheckoutCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Fakes\StripeGatewayFake;
use Tests\TestCase;

class CentralInventoryTest extends TestCase
{
    use RefreshDatabase;

    private StripeGatewayFake $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->gateway = new StripeGatewayFake;
        $this->app->instance(StripeGateway::class, $this->gateway);
        config(['services.bank_transfer.account_name' => 'Example', 'services.bank_transfer.sort_code' => '010203',
            'services.bank_transfer.account_number' => '00000001']);
    }

    private function sizeRow(string $label, int $count = 1): array
    {
        return ['option' => 'Size', 'value' => $label, 'price' => '£17.00', 'stock' => $count];
    }

    private function enrolled(int $count = 1): Product
    {
        $product = Product::factory()->withVariants([$this->sizeRow('Small', $count)])->tracked($count)->create(['price' => '£17.00']);
        app(CatalogInventory::class)->initialise($product->id, true);

        return $product->refresh();
    }

    private function checkout(Product $product, bool $bank = false): array
    {
        return [
            'customer_name' => 'Checkout Test', 'customer_email' => 'checkout@example.com',
            'shipping_address' => 'Collection', 'billing_address' => 'Test address',
            'payment_method' => $bank ? 'bank_transfer' : 'card', 'fulfilment_method' => 'click_collect',
            'payment_attempt_id' => (string) Str::uuid(),
            'items' => [['product_id' => $product->id, 'quantity' => 1,
                'selected_variants' => ['Size' => ['value' => 'Small']]]],
        ] + ($bank ? ['expected_total' => 17] : []);
    }

    private function prepare(array $payload): array
    {
        $setup = $this->postJson('/api/v1/payment/intent', $payload)->assertOk()->assertJsonPath('stock_reserved', true)->json();

        return $payload + ['stripe_payment_intent_id' => $setup['payment_intent_id'], 'payment_token' => $setup['payment_token']];
    }

    public function test_preview_skips_quotes_and_rejects_ambiguous_items_without_switching_on_stock(): void
    {
        $p = Product::factory()->combination(['Finish', 'Size'], [
            ['attributes' => ['Finish' => 'Steel', 'Size' => 'M']],
            ['attributes' => ['Finish' => 'Steel', 'Size' => 'L']],
        ])->create();
        Product::factory()->create(['price_on_request' => true]);
        $bad = Product::factory()->withVariants([$this->sizeRow('Small'), $this->sizeRow('Small')])->create();
        $this->artisan('inventory:initialise')->expectsOutputToContain("Product #{$bad->id}")->assertFailed();
        $this->assertDatabaseCount('catalog_items', 0);
        $this->artisan('inventory:initialise --apply')->assertFailed();
        $this->assertDatabaseCount('catalog_items', 2);
        $this->assertFalse($p->refresh()->track_stock);
        $this->assertNull($p->catalogItems()->first()->on_hand);
        $this->assertSame(0, $bad->refresh()->inventory_version);
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $this->getJson("/api/admin/products/$bad->id")->assertOk()->assertJsonStructure(['inventory_review']);
        $this->getJson("/api/v1/products/$bad->id")->assertOk()->assertJsonMissingPath('inventory_review');
        $rows = $p->variants;
        $this->artisan('inventory:initialise --apply --product='.$p->id)->assertSuccessful();
        $this->assertSame($rows, $p->refresh()->variants);
        $this->assertDatabaseCount('inventory_movements', 2);
    }

    public function test_admin_keeps_identity_through_reordering_and_renaming_and_exposes_only_available_stock(): void
    {
        $admin = AdminUser::factory()->create();
        $this->actingAs($admin, 'sanctum');
        $draft = ['name' => 'Filter', 'product_code' => 'filter', 'price' => '£17.00', 'active' => true, 'track_stock' => true,
            'variants' => [$this->sizeRow('Small', 6) + ['safety_stock' => 2], $this->sizeRow('Large', 2)]];
        $data = $this->postJson('/api/admin/products', $draft)->assertCreated()->assertJsonPath('variants.0.sku', 'FILTER-SMALL')
            ->assertJsonPath('variants.0.stock', 6)->assertJsonPath('variants.0.available_stock', 4)->json();
        $id = $data['id'];
        $small = $data['variants'][0]['item_id'];
        $this->getJson("/api/v1/products/$id")->assertOk()->assertJsonPath('variants.0.stock', 4)
            ->assertJsonMissingPath('inventory_version')->assertJsonMissingPath('variants.0.sku')->assertJsonMissingPath('variants.0.item_id')
            ->assertJsonMissingPath('variants.0.safety_stock');
        $this->getJson('/api/admin/products?search=FILTER-SMALL')->assertOk()->assertJsonPath('data.0.id', $id);
        $draft['inventory_version'] = $data['inventory_version'];
        $draft['variants'] = array_reverse($data['variants']);
        $draft['variants'][1]['value'] = 'Medium';
        $this->putJson("/api/admin/products/$id", $draft)->assertOk()->assertJsonPath('variants.1.item_id', $small)
            ->assertJsonPath('variants.1.sku', 'FILTER-SMALL')->assertJsonPath('variants.1.stock', 6);
        $this->putJson("/api/admin/products/$id", $draft)->assertConflict();
        $this->assertDatabaseHas('inventory_movements', ['admin_id' => $admin->id, 'item_id' => $small, 'reason' => 'initialise']);
    }

    public function test_admin_cannot_reuse_a_previous_sku_or_another_products_item_or_remove_nonempty_stock(): void
    {
        $p = $this->enrolled(3);
        $other = $this->enrolled();
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $old = $p->catalogItems()->sole();
        $payload = ['name' => $p->name, 'price' => $p->price, 'inventory_version' => 1, 'variants' => $p->variants];
        $payload['product_code'] = 'new-01';
        $this->putJson("/api/admin/products/$p->id", $payload)->assertOk();
        $payload['inventory_version']++;
        $payload['product_code'] = $old->sku;
        $this->putJson("/api/admin/products/$p->id", $payload)->assertUnprocessable()->assertJsonValidationErrors('product_code');
        $this->assertSame('NEW-01', $old->fresh()->sku);
        $payload['product_code'] = 'NEW-01';
        $payload['variants'][0]['item_id'] = $other->variants[0]['item_id'];
        $this->putJson("/api/admin/products/$p->id", $payload)->assertUnprocessable()->assertJsonValidationErrors('item_id');
        unset($payload['variants'][0]['item_id']);
        $this->putJson("/api/admin/products/$p->id", $payload)->assertUnprocessable()->assertJsonValidationErrors('item_id');
        $this->deleteJson("/api/admin/products/$p->id")->assertUnprocessable();
        $this->assertSame(2, $p->refresh()->inventory_version);
    }

    public function test_tracking_requires_physical_counts_and_rejects_a_negative_available_balance(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $payload = ['name' => 'Filter', 'product_code' => 'filter', 'price' => '£17.00', 'track_stock' => true, 'variants' => [$this->sizeRow('Small')]];
        foreach ([null, -1, 0.5] as $invalid) {
            $payload['variants'][0]['stock'] = $invalid;
            $this->postJson('/api/admin/products', $payload)->assertUnprocessable();
        }
        $payload['variants'][0] = $this->sizeRow('Small') + ['safety_stock' => 2];
        $this->postJson('/api/admin/products', $payload)->assertUnprocessable()->assertJsonValidationErrors('stock');
        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('catalog_items', 0);
    }

    public function test_simple_products_get_a_single_id_and_order_snapshot_without_guessing_stock(): void
    {
        $p = Product::factory()->create(['price' => '£17.00']);
        app(CatalogInventory::class)->initialise($p->id, true);
        $item = $p->catalogItems()->sole();
        $checkout = $this->checkout($p, true);
        unset($checkout['items'][0]['selected_variants']);
        $this->postJson('/api/v1/orders', $checkout)->assertCreated();
        $this->assertDatabaseHas('order_items', ['catalog_item_id' => $item->id, 'sku' => $item->sku]);
        $this->assertDatabaseCount('inventory_holds', 0);
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $draft = ['name' => $p->name, 'price' => $p->price, 'track_stock' => true, 'item_id' => $item->id, 'inventory_version' => 1];
        $this->deleteJson("/api/admin/products/$p->id")->assertUnprocessable();
        $this->putJson("/api/admin/products/$p->id", $draft)->assertUnprocessable();
        $this->putJson("/api/admin/products/$p->id", $draft + ['stock_quantity' => 4])->assertOk()->assertJsonPath('available_stock', 4);
    }

    public function test_existing_admin_order_shows_the_original_sku_and_protects_open_holds(): void
    {
        $p = $this->enrolled();
        $this->postJson('/api/v1/orders', $this->checkout($p, true))->assertCreated();
        $order = Order::sole();
        $this->assertArrayNotHasKey('sku', $order->items->first()->toArray());
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $url = "/api/admin/orders/$order->id";
        $this->getJson($url)->assertOk()->assertJsonPath('items.0.sku', $p->catalogItems()->sole()->sku)
            ->assertJsonMissingPath('items.0.catalog_item_id');
        $this->deleteJson($url)->assertConflict();
        $this->putJson($url, ['status' => 'collected'])->assertOk();
        $this->putJson($url, ['status' => 'pending'])->assertConflict();
        $this->assertDatabaseHas('inventory_holds', ['status' => 'dispatched']);
        $this->assertSame(0, $p->catalogItems()->sole()->on_hand);
    }

    public function test_combination_reserves_only_the_exact_size_and_leaves_other_finishes_untouched(): void
    {
        $p = Product::factory()->tracked(3)->combination(['Finish', 'Size'], [
            ['attributes' => ['Finish' => 'Steel', 'Size' => 'Small'], 'stock' => 2, 'price' => '£17.00'],
            ['attributes' => ['Finish' => 'Black', 'Size' => 'Small'], 'stock' => 1, 'price' => '£17.00'],
        ])->create(['price' => '£17.00']);
        app(CatalogInventory::class)->initialise($p->id, true);
        $payload = $this->checkout($p, true);
        $payload['items'][0]['selected_variants']['Finish'] = ['value' => 'Black'];
        $this->postJson('/api/v1/orders', $payload)->assertCreated();
        $this->assertSame([2, 0], array_column($p->refresh()->variants, 'stock'));
        $this->assertSame($p->variants[1]['item_id'], Order::sole()->items->sole()->catalog_item_id);
    }

    public function test_bank_retries_reserve_once_and_cancellation_restores_only_unshipped_units(): void
    {
        $p = $this->enrolled();
        $checkout = $this->checkout($p, true);
        $this->postJson('/api/v1/orders', $checkout)->assertCreated();
        $this->postJson('/api/v1/orders', $checkout)->assertSuccessful();
        $this->assertDatabaseCount('inventory_holds', 1);
        $this->assertSame(0, $p->refresh()->stock_quantity);
        $this->assertSame(1, $p->catalogItems()->sole()->on_hand);
        $this->postJson('/api/v1/orders', $this->checkout($p, true))->assertUnprocessable();
        $order = Order::sole();
        $order->update(['status' => 'cancelled']);
        $this->assertSame(1, $p->refresh()->stock_quantity);
        $this->assertDatabaseHas('inventory_holds', ['status' => 'released']);
        $this->assertSame(0, $p->catalogItems()->sole()->held);
    }

    public function test_paid_card_consumes_its_own_last_unit_once_and_dispatch_is_final(): void
    {
        $p = $this->enrolled();
        $payload = $this->checkout($p);
        $payment = $this->prepare($payload);
        $intent = $payment['stripe_payment_intent_id'];
        $this->assertSame($intent, $this->prepare($payload)['stripe_payment_intent_id']);
        $this->assertSame(0, $p->refresh()->variants[0]['stock']);
        $this->postJson('/api/v1/payment/intent', $this->checkout($p))->assertUnprocessable();
        $this->gateway->intents[$intent]['status'] = 'succeeded';
        $this->gateway->intents[$intent]['amount_received'] = 1700;
        $this->postJson('/api/v1/orders', $payment)->assertCreated();
        $this->postJson('/api/v1/orders', $payment)->assertSuccessful();
        $this->assertDatabaseCount('inventory_holds', 1);
        $this->assertDatabaseHas('inventory_holds', ['status' => 'ordered', 'order_id' => Order::sole()->id]);
        $order = Order::sole();
        $order->update(['payment_status' => 'refunded']);
        $this->assertSame(1, $p->catalogItems()->sole()->held);
        $order->update(['status' => 'shipped']);
        $order->update(['status' => 'delivered']);
        $order->update(['status' => 'cancelled']);
        $this->assertDatabaseHas('catalog_items', ['on_hand' => 0, 'held' => 0]);
        $this->assertSame(0, $p->refresh()->stock_quantity);
        $this->assertDatabaseCount('inventory_movements', 3);
    }

    public function test_switch_requires_own_payment_token_and_provider_confirmed_cancellation(): void
    {
        $p = $this->enrolled();
        $payment = $this->prepare($this->checkout($p)) + ['release_reservation' => true];
        $this->postJson('/api/v1/payment/status', ['payment_token' => 'invalid'] + $payment)->assertForbidden();
        $this->assertSame(0, $p->refresh()->stock_quantity);
        $this->postJson('/api/v1/payment/status', $payment)->assertOk()->assertJsonPath('status', 'canceled')->assertJsonPath('stock_reserved', false);
        $this->postJson('/api/v1/payment/status', $payment)->assertOk();
        $this->assertSame(1, $p->refresh()->stock_quantity);
        $this->postJson('/api/v1/orders', $this->checkout($p, true))->assertCreated();
        $this->assertSame(0, $p->refresh()->stock_quantity);
    }

    public function test_expiry_rechecks_stripe_and_protects_paid_and_processing_attempts(): void
    {
        $p = $this->enrolled(3);
        foreach (['requires_payment_method', 'processing', 'succeeded'] as $status) {
            $payment = $this->prepare($this->checkout($p));
            $this->gateway->intents[$payment['stripe_payment_intent_id']]['status'] = $status;
        }
        $this->travel(29)->minutes();
        $this->artisan('inventory:expire-holds')->assertSuccessful();
        $this->assertSame(0, $p->refresh()->stock_quantity);
        $this->travel(2)->minutes();
        $this->artisan('inventory:expire-holds')->assertFailed();
        $this->assertSame(1, $p->refresh()->stock_quantity);
        $this->assertSame(2, DB::table('inventory_holds')->where('status', 'held')->count());
    }

    public function test_only_a_signed_cancellation_releases_an_unordered_card_once(): void
    {
        config(['services.stripe.webhook_secret' => 'whsec_test_inventory']);
        $p = $this->enrolled();
        $id = $this->prepare($this->checkout($p))['stripe_payment_intent_id'];
        $this->gateway->intents[$id]['status'] = 'canceled';
        $body = json_encode(['id' => 'evt_cancel', 'object' => 'event', 'type' => 'payment_intent.canceled',
            'data' => ['object' => $this->gateway->intents[$id]]], JSON_THROW_ON_ERROR);
        $send = function ($secret) use ($body) {
            $time = time();
            $signature = hash_hmac('sha256', $time.'.'.$body, $secret);

            return $this->call('POST', '/api/v1/webhooks/stripe', [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t=$time,v1=$signature",
            ], $body);
        };
        $send('incorrect')->assertBadRequest();
        $this->assertSame(0, $p->refresh()->stock_quantity);
        $send('whsec_test_inventory')->assertOk();
        $send('whsec_test_inventory')->assertOk();
        $this->assertSame(1, $p->refresh()->stock_quantity);
        $this->assertSame(1, DB::table('inventory_movements')->where('reason', 'released')->count());
    }

    public function test_old_card_attempt_cannot_shift_a_hold_to_another_basket(): void
    {
        $p = $this->enrolled(4);
        $payload = $this->checkout($p);
        $payment = $this->prepare($payload);
        $payment['items'][0]['quantity'] = 2;
        $this->postJson('/api/v1/payment/status', $payment + ['release_reservation' => true])->assertForbidden();
        $this->assertSame(3, $p->refresh()->stock_quantity);
        $this->assertDatabaseCount('inventory_holds', 1);
    }

    public function test_locked_recheck_rejects_stale_checkout_and_rolls_back_the_entire_basket(): void
    {
        $p = $this->enrolled();
        $second = $this->enrolled();
        $lines = app(CheckoutCalculator::class)->calculate([
            ...$this->checkout($p)['items'], ...$this->checkout($second)['items'],
        ], null, 'click_collect')['items'];
        $this->prepare($this->checkout($second));
        try {
            app(InventoryReservations::class)->reserveCard($lines, 'different-attempt', 'pi_competing');
            $this->fail('Stale inventory must be checked under lock');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items', $e->errors());
        }
        $this->assertSame(1, $p->refresh()->stock_quantity);
        $this->assertSame(0, $p->catalogItems()->sole()->held);
        $this->assertDatabaseCount('inventory_holds', 1);
        $this->assertSame(2, CatalogItem::count());
    }

    public function test_admin_cannot_overwrite_or_remove_reserved_units(): void
    {
        $p = $this->enrolled(2);
        $draft = ['name' => $p->name, 'price' => $p->price, 'inventory_version' => 1, 'variants' => $p->variants];
        $this->prepare($this->checkout($p));
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $this->putJson("/api/admin/products/$p->id", $draft)->assertConflict();
        $draft['inventory_version']++;
        $this->putJson("/api/admin/products/$p->id", $draft + ['track_stock' => false])->assertUnprocessable();
        $draft['variants'][0]['stock'] = 0;
        $this->putJson("/api/admin/products/$p->id", $draft)->assertUnprocessable();
        $draft['variants'][0]['stock'] = 4;
        $this->putJson("/api/admin/products/$p->id", $draft)->assertOk()->assertJsonPath('variants.0.available_stock', 3);
    }
}
