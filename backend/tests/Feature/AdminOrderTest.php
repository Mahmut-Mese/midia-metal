<?php

namespace Tests\Feature;

use App\Mail\CustomerOrderRequestUpdate;
use App\Mail\CustomerOrderStatusUpdate;
use App\Models\AdminUser;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Shipping\ShippingManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AdminOrderTest extends TestCase
{
    use RefreshDatabase;

    private function authenticatedAdmin(): AdminUser
    {
        /** @var AdminUser $admin */
        $admin = AdminUser::factory()->create();
        $this->actingAs($admin, 'sanctum');

        return $admin;
    }

    // ─── Order listing ────────────────────────────────────────────────

    public function test_admin_can_list_orders(): void
    {
        $this->authenticatedAdmin();
        $orders = Order::factory()->count(5)->create();

        $response = $this->getJson('/api/admin/orders');

        $response->assertOk();
        $response->assertJsonStructure([
            'data' => [
                '*' => ['id', 'order_number', 'customer_name', 'status', 'total'],
            ],
        ]);
        $this->assertSame(5, $response->json('total'));
    }

    public function test_older_orders_remain_accessible_and_searchable_after_first_page(): void
    {
        $this->authenticatedAdmin();
        $older = Order::factory()->create(['customer_name' => 'Older customer', 'created_at' => now()->subDay()]);
        Order::factory()->count(15)->create();

        $this->getJson('/api/admin/orders')->assertOk()->assertJsonCount(15, 'data')->assertJsonPath('last_page', 2);
        $this->getJson('/api/admin/orders?page=2')->assertOk()->assertJsonPath('data.0.id', $older->id);
        $this->getJson('/api/admin/orders?search=Older')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $older->id);
    }

    public function test_order_search_and_status_filters_apply_together(): void
    {
        $this->authenticatedAdmin();
        Order::factory()->create(['order_number' => 'TARGET-1', 'status' => 'pending']);
        Order::factory()->create(['customer_name' => 'TARGET buyer', 'status' => 'pending']);
        $match = Order::factory()->create(['customer_email' => 'target@example.com', 'status' => 'shipped']);

        $this->getJson('/api/admin/orders?search=TARGET&status=shipped')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $match->id);
    }

    public function test_admin_can_search_orders_by_name(): void
    {
        $this->authenticatedAdmin();
        Order::factory()->create([
            'order_number' => 'SEARCH-001',
            'customer_name' => 'Alice Smith',
            'customer_email' => 'buyer-one@example.test',
        ]);
        Order::factory()->create([
            'order_number' => 'SEARCH-002',
            'customer_name' => 'Bob Jones',
            'customer_email' => 'buyer-two@example.test',
        ]);

        $response = $this->getJson('/api/admin/orders?search=Alice');

        $response->assertOk();
        $this->assertSame(1, $response->json('total'));
        $this->assertSame('Alice Smith', $response->json('data.0.customer_name'));
    }

    public function test_admin_can_filter_orders_by_status(): void
    {
        $this->authenticatedAdmin();
        Order::factory()->count(3)->create(['status' => 'pending']);
        Order::factory()->count(2)->create(['status' => 'shipped']);

        $response = $this->getJson('/api/admin/orders?status=shipped');

        $response->assertOk();
        $this->assertSame(2, $response->json('total'));
    }

    // ─── Order view ───────────────────────────────────────────────────

    public function test_admin_can_view_single_order(): void
    {
        $this->authenticatedAdmin();
        $order = Order::factory()->create();
        $product = Product::factory()->create(['price' => '£50.00']);
        OrderItem::factory()->forProduct($product)->create([
            'order_id' => $order->id,
            'quantity' => 2,
        ]);

        $response = $this->getJson("/api/admin/orders/{$order->id}");

        $response->assertOk();
        $response->assertJsonPath('order_number', $order->order_number);
        $this->assertCount(1, $response->json('items'));
    }

    // ─── Order update ─────────────────────────────────────────────────

    #[TestWith(['fulfilment_method'])]
    #[TestWith(['fulfillment_method'])]
    public function test_admin_can_mark_a_collection_ready_and_collected(string $methodKey): void
    {
        Mail::fake();
        $this->authenticatedAdmin();
        $order = Order::factory()->paid()->create([
            'status' => 'processing',
            'shipping_metadata' => [$methodKey => 'click_collect'],
        ]);
        foreach (['ready_for_collection', 'ready_for_collection', 'collected'] as $status) {
            $this->putJson("/api/admin/orders/{$order->id}", ['status' => $status])
                ->assertOk()->assertJsonPath('status', $status)->assertJsonPath('payment_status', 'paid');
        }
        $this->assertSame('collected', $order->fresh()->status);
        Mail::assertSent(CustomerOrderStatusUpdate::class, 2);
    }

    #[TestWith([null])]
    #[TestWith([['fulfilment_method' => 'delivery', 'fulfillment_method' => 'click_collect']])]
    public function test_delivery_order_and_payment_statuses_are_read_only(?array $metadata): void
    {
        $this->authenticatedAdmin();
        $order = Order::factory()->paid()->create(['shipping_metadata' => $metadata, 'status' => 'processing', 'notes' => 'Original note']);

        foreach ([['delivered', 'refunded'], [null, null]] as [$status, $payment]) {
            $this->putJson("/api/admin/orders/{$order->id}", ['status' => $status, 'payment_status' => $payment, 'notes' => 'Changed'])
                ->assertUnprocessable()->assertJsonValidationErrors(['status', 'payment_status']);
        }
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'processing', 'payment_status' => 'paid', 'notes' => 'Original note']);
    }

    public function test_collection_rejects_shipping_statuses_and_manual_payment_changes(): void
    {
        $this->authenticatedAdmin();
        $order = Order::factory()->paid()->clickAndCollect()->create(['status' => 'processing']);
        foreach (['shipped', 'delivered', 'invalid_status', null] as $status) {
            $this->putJson("/api/admin/orders/{$order->id}", ['status' => $status])
                ->assertUnprocessable()->assertJsonValidationErrors('status');
        }
        $this->putJson("/api/admin/orders/{$order->id}", ['status' => 'collected', 'payment_status' => 'partially_refunded'])
            ->assertUnprocessable()->assertJsonValidationErrors('payment_status');

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'processing', 'payment_status' => 'paid']);
    }

    public function test_admin_can_record_a_pending_offline_bank_refund_once(): void
    {
        Mail::fake();
        $order = Order::factory()->create([
            'payment_method' => 'direct bank transfer', 'stripe_payment_intent_id' => null,
            'payment_status' => 'manual_refund_pending', 'status' => 'cancelled', 'total' => 27.50,
        ]);
        $order->customerRequests()->create([
            'message_type' => 'order_request', 'request_type' => 'cancel_refund', 'request_status' => 'approved',
            'name' => 'Buyer', 'email' => $order->customer_email, 'subject' => 'Refund', 'message' => 'Requested refund',
        ]);
        $path = "/api/admin/orders/{$order->id}/confirm-bank-refund";
        $this->postJson($path)->assertUnauthorized();
        $this->authenticatedAdmin();

        $this->postJson($path)->assertOk()->assertJsonPath('payment_status', 'refunded');
        $this->postJson($path)->assertOk()->assertJsonPath('payment_status', 'refunded');
        $this->assertSame('27.50', $order->fresh()->refunded_amount);
        Mail::assertSent(CustomerOrderRequestUpdate::class, 1);
        Mail::assertSent(CustomerOrderRequestUpdate::class, fn ($mail) => $mail->event === 'refund_completed' && $mail->hasTo($order->customer_email));
    }

    #[TestWith(['bank_transfer', null, 'paid'])]
    #[TestWith(['bank_transfer', 'pi_test', 'manual_refund_pending'])]
    #[TestWith(['card', null, 'manual_refund_pending'])]
    public function test_bank_refund_confirmation_is_limited_to_pending_offline_refunds(string $method, ?string $intent, string $payment): void
    {
        $this->authenticatedAdmin();
        $order = Order::factory()->create([
            'payment_method' => $method, 'stripe_payment_intent_id' => $intent, 'payment_status' => $payment,
        ]);

        $this->postJson("/api/admin/orders/{$order->id}/confirm-bank-refund")
            ->assertUnprocessable()->assertJsonValidationErrors('payment_status');
        $this->assertSame($payment, $order->fresh()->payment_status);
    }

    public function test_admin_cannot_replace_or_clear_the_carrier_tracking_number(): void
    {
        $this->authenticatedAdmin();
        $order = Order::factory()->create(['tracking_number' => 'CARRIER123']);
        foreach (['MANUAL456', null] as $replacement) {
            $this->putJson("/api/admin/orders/{$order->id}", ['tracking_number' => $replacement])
                ->assertUnprocessable()->assertJsonValidationErrors('tracking_number');
            $this->assertSame('CARRIER123', $order->fresh()->tracking_number);
        }
    }

    public function test_admin_can_add_notes(): void
    {
        $this->authenticatedAdmin();
        $order = Order::factory()->create();

        $response = $this->putJson("/api/admin/orders/{$order->id}", [
            'notes' => 'Customer requested gift wrapping',
        ]);

        $response->assertOk();
        $this->assertSame('Customer requested gift wrapping', $order->fresh()->notes);
    }

    // ─── Shipping actions ──────────────────────────────────────────────

    private function deliveryOrder(): Order
    {
        $product = Product::factory()->create([
            'price' => '£50.00', 'shipping_weight_kg' => 2,
            'shipping_length_cm' => 30, 'shipping_width_cm' => 20, 'shipping_height_cm' => 10,
        ]);
        $quote = app(ShippingManager::class)->quoteOptions([
            'street1' => '123 High St', 'city' => 'London', 'postcode' => 'SW1A 1AA', 'country' => 'GB',
        ], [['product_id' => $product->id, 'quantity' => 1]])[0];
        $order = Order::factory()->create([
            'shipping_address_line1' => '123 High St', 'shipping_city' => 'London',
            'shipping_postcode' => 'SW1A 1AA', 'shipping_country' => 'GB',
            'shipping_metadata' => ['fulfilment_method' => 'delivery', 'selected_delivery_option' => $quote],
        ]);
        OrderItem::factory()->forProduct($product)->create(['order_id' => $order->id, 'quantity' => 1]);

        return $order;
    }

    public function test_admin_can_create_shipping_label_for_delivery_order(): void
    {
        Storage::fake('local');
        $this->authenticatedAdmin();
        $order = $this->deliveryOrder();

        $response = $this->postJson("/api/admin/orders/{$order->id}/shipping/label");
        $response->assertOk()->assertJsonPath('shipping_status', 'pre_transit')
            ->assertJsonPath('shipping_carrier', 'DPD');
        $this->assertStringStartsWith('TEST-DPD-', $order->fresh()->tracking_number);
        $this->assertNotNull($order->fresh()->shipping_shipment_id);
        $this->assertNull($order->fresh()->shipping_label_url);
        Storage::disk('local')->assertExists(data_get($order->fresh()->shipping_metadata, 'shipments.0.label_path'));
        $this->assertSame('processing', $order->fresh()->status);
        $this->get("/api/admin/orders/{$order->id}/shipping/label/download?shipment=0")->assertOk()->assertDownload();
        $this->get("/api/admin/orders/{$order->id}/shipping/label/download?shipment=99")->assertNotFound();
    }

    public function test_admin_can_refresh_tracking_for_delivery_order(): void
    {
        Storage::fake('local');
        $this->authenticatedAdmin();
        $order = $this->deliveryOrder();
        $this->postJson("/api/admin/orders/{$order->id}/shipping/label")->assertOk();
        $metadata = $order->fresh()->shipping_metadata;
        $metadata['shipments'][0]['status'] = 'out_for_delivery';
        $order->update(['shipping_metadata' => $metadata]);

        $this->postJson("/api/admin/orders/{$order->id}/shipping/track")
            ->assertOk()->assertJsonPath('shipping_status', 'out_for_delivery');
        $this->assertSame('shipped', $order->fresh()->status);
    }

    public function test_admin_can_void_existing_shipment(): void
    {
        Storage::fake('local');
        $this->authenticatedAdmin();
        $order = $this->deliveryOrder();
        $this->postJson("/api/admin/orders/{$order->id}/shipping/label")->assertOk();

        $this->postJson("/api/admin/orders/{$order->id}/shipping/void")
            ->assertOk()->assertJsonPath('shipping_status', 'voided');
        $this->assertSame('voided', data_get($order->fresh()->shipping_metadata, 'shipments.0.status'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_dpd_label_is_required_before_readiness_and_replacing_a_voided_test_label_requires_marking_ready_again(bool $legacyReadyMark): void
    {
        Storage::fake('local');
        $this->authenticatedAdmin();
        $order = $this->deliveryOrder();
        $order->update(['payment_status' => 'paid']);
        $path = "/api/admin/orders/{$order->id}";
        $warning = 'Create the shipping label for every DPD parcel before marking this order ready for pickup.';
        $this->getJson($path)->assertOk()->assertJsonPath('can_mark_dpd_ready', false)->assertJsonPath('dpd_ready_warning', $warning);
        $this->postJson($path.'/shipping/pickup/ready')->assertUnprocessable()->assertJsonPath('message', $warning);
        $this->assertDatabaseEmpty('dpd_pickup_orders');
        $first = $this->postJson($path.'/shipping/label', ['tracking_number' => 'MANUAL'])->assertOk()
            ->assertJsonPath('can_mark_dpd_ready', true)->assertJsonPath('dpd_ready_warning', null)->json('tracking_number');
        $this->assertStringStartsWith('TEST-DPD-', $first);
        $this->postJson($path.'/shipping/track', ['tracking_number' => 'MANUAL'])->assertOk()->assertJsonPath('tracking_number', $first);
        $this->postJson($path.'/shipping/pickup/ready')->assertOk();
        $this->postJson($path.'/shipping/void')->assertOk()
            ->assertJsonPath('can_mark_dpd_ready', false)->assertJsonPath('dpd_ready_warning', $warning);
        $this->postJson($path.'/shipping/pickup/ready')->assertUnprocessable()->assertJsonPath('message', $warning);
        if ($legacyReadyMark) {
            // Older orders could retain their ready mark after cancelling the shipment.
            $order->dpdPickupOrder()->update(['status' => 'ready']);
        }
        $replacement = $this->postJson($path.'/shipping/label')->assertOk()->assertJsonPath('can_mark_dpd_ready', true)
            ->assertJsonPath('dpd_ready_warning', null)->assertJsonPath('dpd_pickup', null)->json('tracking_number');
        $this->assertNotSame($first, $replacement);
        $this->postJson($path.'/shipping/label')->assertOk()->assertJsonPath('tracking_number', $replacement)->assertJsonPath('dpd_pickup', null);
        $this->postJson($path.'/shipping/track')->assertOk()->assertJsonPath('dpd_pickup', null);
        $this->getJson($path)->assertOk()->assertJsonPath('dpd_pickup', null);
        $this->getJson('/api/admin/orders')->assertOk()->assertJsonPath('data.0.dpd_pickup', null)->assertJsonPath('data.0.can_mark_dpd_ready', true);
        $this->assertDatabaseMissing('dpd_pickup_orders', ['order_id' => $order->id, 'status' => 'ready']);
        $this->postJson($path.'/shipping/pickup/ready')->assertOk()->assertJsonPath('order.dpd_pickup.status', 'ready');
        $this->assertDatabaseEmpty('dpd_pickups');
    }

    public function test_click_and_collect_orders_reject_shipping_actions(): void
    {
        $this->authenticatedAdmin();

        $order = Order::factory()->clickAndCollect()->create([
            'shipping_metadata' => [
                'fulfilment_method' => 'click_collect',
            ],
        ]);

        $labelResponse = $this->postJson("/api/admin/orders/{$order->id}/shipping/label");
        $labelResponse->assertStatus(422)
            ->assertJson(['message' => 'Shipping labels are not available for click & collect orders.']);

        $trackResponse = $this->postJson("/api/admin/orders/{$order->id}/shipping/track");
        $trackResponse->assertStatus(422)
            ->assertJson(['message' => 'Tracking refresh is not available for click & collect orders.']);

        $voidResponse = $this->postJson("/api/admin/orders/{$order->id}/shipping/void");
        $voidResponse->assertStatus(422)
            ->assertJson(['message' => 'Void is not available for click & collect orders.']);
    }

    public function test_admin_cannot_void_shipment_when_none_exists(): void
    {
        $this->authenticatedAdmin();

        $order = Order::factory()->create([
            'shipping_shipment_id' => null,
            'shipping_metadata' => [
                'fulfilment_method' => 'delivery',
            ],
        ]);

        $response = $this->postJson("/api/admin/orders/{$order->id}/shipping/void");

        $response->assertStatus(422)
            ->assertJson(['message' => 'No shipping label has been created for this order.']);
    }

    public function test_admin_can_download_shipping_label_from_local_storage(): void
    {
        Storage::fake('public');
        $this->authenticatedAdmin();

        $order = Order::factory()->create([
            'shipping_label_url' => '/storage/shipping/labels/label_123.pdf',
        ]);

        Storage::disk('public')->put('shipping/labels/label_123.pdf', 'dummy content');

        $response = $this->getJson("/api/admin/orders/{$order->id}/shipping/label/download");

        $response->assertOk();
    }

    public function test_admin_is_redirected_for_external_shipping_label_url(): void
    {
        Storage::fake('public');
        $this->authenticatedAdmin();

        $order = Order::factory()->create([
            'shipping_label_url' => 'https://external-shipping-provider.com/labels/123.pdf',
        ]);

        $response = $this->getJson("/api/admin/orders/{$order->id}/shipping/label/download");

        $response->assertRedirect('https://external-shipping-provider.com/labels/123.pdf');
    }

    public function test_admin_receives_404_when_shipping_label_does_not_exist(): void
    {
        Storage::fake('public');
        $this->authenticatedAdmin();

        $order = Order::factory()->create([
            'shipping_label_url' => null,
        ]);

        $response = $this->getJson("/api/admin/orders/{$order->id}/shipping/label/download");

        $response->assertStatus(404);
    }

    public function test_admin_receives_404_when_local_shipping_label_file_is_missing(): void
    {
        Storage::fake('public');
        $this->authenticatedAdmin();

        $order = Order::factory()->create([
            'shipping_label_url' => '/storage/shipping/labels/missing.pdf',
        ]);

        $response = $this->getJson("/api/admin/orders/{$order->id}/shipping/label/download");

        $response->assertStatus(404);
    }

    // ─── Order deletion ───────────────────────────────────────────────

    public function test_admin_can_delete_order(): void
    {
        $this->authenticatedAdmin();
        $order = Order::factory()->create();

        $response = $this->deleteJson("/api/admin/orders/{$order->id}");

        $response->assertOk();
        $this->assertDatabaseMissing('orders', ['id' => $order->id]);
    }

    // ─── Auth guard ───────────────────────────────────────────────────

    public function test_unauthenticated_cannot_access_orders(): void
    {
        $response = $this->getJson('/api/admin/orders');

        $response->assertStatus(401);
    }

    public function test_unauthenticated_cannot_perform_shipping_actions(): void
    {
        $order = Order::factory()->create();

        $this->postJson("/api/admin/orders/{$order->id}/shipping/label")->assertStatus(401);
        $this->postJson("/api/admin/orders/{$order->id}/shipping/track")->assertStatus(401);
        $this->postJson("/api/admin/orders/{$order->id}/shipping/void")->assertStatus(401);
        $this->getJson("/api/admin/orders/{$order->id}/shipping/label/download")->assertStatus(401);
    }
}
