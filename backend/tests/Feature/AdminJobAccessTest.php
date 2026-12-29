<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class AdminJobAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
    }

    private function loginAsJob(?string $job): AdminUser
    {
        $admin = AdminUser::factory()->superAdmin()->create(['job_role' => $job]);
        $this->actingAs($admin, 'sanctum');

        return $admin;
    }

    private function marketplace(): Order
    {
        return Order::factory()->processing()->create([
            'order_number' => 'MOCK-PRIVATE-ORDER', 'external_order_ref' => 'MOCK-PRIVATE-REFERENCE',
            'order_channel' => 'amazon-uk', 'payment_method' => 'mock', 'payment_status' => 'paid',
            'customer_name' => 'Private Recipient', 'customer_email' => 'private@example.invalid',
            'shipping_metadata' => ['mode' => 'marketplace_simulation'],
        ]);
    }

    private function assertNoOrderAccess(Order $order): void
    {
        foreach (['orders', "orders/$order->id", "orders/$order->id/channel-customer",
            "orders/$order->id/channel-label", "orders/$order->id/shipping/label/download",
            'stats/top-products', 'stats/sales-overview', 'dashboard', 'settings', 'settings/bank-transfer',
            'customers', 'product-reviews', 'quotes', 'messages', 'portfolio'] as $route) {
            $this->getJson('/api/admin/'.$route.'?job_role=manager')->assertForbidden()->assertDontSee('PRIVATE-');
        }
        $this->postJson("/api/admin/orders/$order->id/channel-dispatch", ['action' => 'book', 'confirmed' => true])->assertForbidden();
        $this->assertDatabaseEmpty('marketplace_dispatches');
    }

    public function test_legacy_super_admin_and_unrecognised_jobs_have_only_identity_and_logout(): void
    {
        foreach ([null, 'unassigned'] as $job) {
            $admin = $this->loginAsJob($job);
            $this->getJson('/api/admin/me')->assertOk()->assertJsonPath('id', $admin->id);
            foreach (['orders', 'sales-channels/amazon-uk', 'products', 'blog', 'settings', 'dashboard'] as $route) {
                $this->getJson('/api/admin/'.$route)->assertForbidden();
            }
            $this->postJson('/api/admin/upload')->assertForbidden();
            $this->postJson('/api/admin/logout')->assertOk();
        }
    }

    public function test_catalogue_gets_listings_without_order_references_spend_or_any_sales_summary(): void
    {
        $order = $this->marketplace();
        $this->loginAsJob('catalogue');
        $this->assertNoOrderAccess($order);
        foreach (['products', 'product-category-list', 'product-categories'] as $path) {
            $this->getJson('/api/admin/'.$path)->assertOk();
        }
        $this->postJson('/api/admin/product-categories', ['name' => 'Ducts'])->assertCreated();
        foreach (['amazon-uk', 'ebay-uk', 'google-shopping', 'google-ads', 'website'] as $view) {
            $this->getJson('/api/admin/sales-channels/'.$view)->assertOk()
                ->assertJsonStructure(['items', 'orders', 'ads'])->assertJsonPath('orders', null)
                ->assertJsonPath('ads', null)->assertDontSee('PRIVATE-')->assertDontSee('sales_pence');
        }
        $this->postJson('/api/admin/sales-channels/amazon-uk/check-connection')->assertOk();
        // Publication is independently disabled in the test environment.
        $this->postJson('/api/admin/sales-channels/amazon-uk/listing')->assertNotFound();
        $this->postJson('/api/admin/upload')->assertUnprocessable();
        $this->postJson('/api/admin/blog')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_content_allows_public_editor_actions_but_no_customer_or_marketplace_actions(): void
    {
        $order = $this->marketplace();
        $this->loginAsJob('content');
        $this->assertNoOrderAccess($order);
        foreach (['hero-slides', 'services', 'faqs', 'blog'] as $route) {
            $this->getJson('/api/admin/'.$route)->assertOk();
        }
        $this->postJson('/api/admin/faqs', ['question' => 'Hours?', 'answer' => 'Weekdays', 'active' => false])->assertCreated();
        $this->postJson('/api/admin/upload-video')->assertUnprocessable();
        $this->getJson('/api/admin/sales-channels/amazon-uk')->assertForbidden();
        $this->postJson('/api/admin/sales-channels/amazon-uk/listing')->assertForbidden();
        $this->postJson('/api/admin/sales-channels/amazon-uk/check-connection')->assertForbidden();
        $this->getJson('/api/admin/products')->assertForbidden();
        $this->putJson('/api/admin/settings', ['settings' => ['site_name' => 'Changed']])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_fulfilment_sees_eligible_order_details_without_billing_or_financial_actions(): void
    {
        $seller = $this->marketplace();
        $web = Order::factory()->processing()->create([
            'bank_transfer_details' => ['provider' => 'manual', 'account_number' => 'PRIVATE-BANK'],
            'billing_address' => 'PRIVATE-BILLING', 'stripe_receipt_url' => 'https://example.invalid/PRIVATE-RECEIPT',
        ]);
        $this->loginAsJob('fulfilment');
        $this->getJson('/api/admin/orders')->assertOk()->assertJsonCount(2, 'data')
            ->assertDontSee('PRIVATE-BANK')->assertDontSee('PRIVATE-BILLING')->assertDontSee('PRIVATE-RECEIPT')
            ->assertDontSee('Private Recipient');
        $this->getJson("/api/admin/orders/$seller->id")->assertOk()
            ->assertJsonPath('marketplace_customer.name', 'Private Recipient')->assertDontSee('billing_address');
        $this->postJson("/api/admin/orders/$seller->id/channel-dispatch", [])->assertUnprocessable();
        $path = "/api/admin/orders/$web->id";
        $this->getJson($path)->assertOk()->assertJsonMissingPath('billing_address')
            ->assertJsonMissingPath('bank_transfer_details')->assertJsonMissingPath('stripe_payment_intent_id')
            ->assertJsonMissingPath('stripe_receipt_url')->assertJsonMissingPath('customer_requests')
            ->assertJsonPath('can_confirm_bank_payment', false);
        $this->putJson($path, ['notes' => 'Pack separately'])->assertOk()
            ->assertJsonMissingPath('bank_transfer_details')->assertJsonMissingPath('billing_address');
        foreach (['payment_status' => 'paid', 'total' => 0, 'refunded_amount' => 1, 'bank_transfer_details' => []] as $field => $value) {
            $this->putJson($path, ['notes' => 'Do not save', $field => $value])->assertForbidden();
        }
        foreach (['refund', 'confirm-bank-payment', 'confirm-bank-refund', 'shipping/pickup/ready'] as $route) {
            $this->postJson("$path/$route", ['payment_received' => true])->assertForbidden();
        }
        $this->deleteJson($path)->assertForbidden();
        $this->assertSame('pending', $web->refresh()->payment_status);
        $this->assertSame('Pack separately', $web->notes);
        $this->assertDatabaseEmpty('dpd_pickup_orders');
        foreach (['messages', 'customers', 'settings', 'dashboard', 'stats/sales-overview', 'sales-channels/amazon-uk', 'products'] as $route) {
            $this->getJson('/api/admin/'.$route)->assertForbidden();
        }
        $this->postJson('/api/admin/sales-channels/amazon-uk/check-connection')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_fulfilment_can_queue_a_paid_pickup_with_a_restricted_embedded_order(): void
    {
        Storage::fake('local');
        $web = Order::factory()->processing()->paid()->create(['billing_address' => 'Private billing data']);
        $path = "shipping-labels/dpd/$web->id/label.html";
        Storage::disk('local')->put($path, 'Test');
        $web->update(['shipping_metadata' => [
            'selected_delivery_option' => ['parcels' => [['carrier' => 'dpd', 'reference' => 'p1', 'weight' => 1.25]]],
            'shipments' => [['provider' => 'dpd', 'parcel_reference' => 'p1', 'shipment_id' => 'TEST',
                'tracking_number' => 'P11', 'status' => 'pre_transit', 'label_path' => $path, 'label_disk' => 'local']],
        ]]);
        $this->loginAsJob('fulfilment');
        $this->postJson("/api/admin/orders/$web->id/shipping/pickup/ready")->assertOk()
            ->assertJsonPath('order.dpd_pickup.status', 'ready')->assertJsonMissingPath('order.stripe_payment_intent_id')
            ->assertJsonMissingPath('order.customer_requests')->assertDontSee('Private billing data');
        $this->assertDatabaseCount('dpd_pickup_orders', 1);
        Http::assertNothingSent();
    }

    public function test_manager_keeps_financial_views_and_existing_marketplace_safeguards(): void
    {
        $order = $this->marketplace();
        $this->loginAsJob('manager');
        $this->getJson('/api/admin/sales-channels/amazon-uk')->assertOk()
            ->assertJsonPath('orders.total', 1)->assertJsonPath('orders.recent.0.number', $order->order_number);
        $this->getJson('/api/admin/settings')->assertOk();
        $this->getJson('/api/admin/messages')->assertOk();
        $this->getJson('/api/admin/products')->assertOk();
        $this->getJson('/api/admin/services')->assertOk();
        $this->getJson("/api/admin/orders/$order->id")->assertOk()->assertJsonPath('marketplace_customer.name', 'Private Recipient');
        $this->postJson("/api/admin/orders/$order->id/refund")->assertForbidden();
        $this->deleteJson("/api/admin/orders/$order->id")->assertForbidden();
        Http::assertNothingSent();
    }
}
