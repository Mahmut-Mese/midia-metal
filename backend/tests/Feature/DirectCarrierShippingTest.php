<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Order;
use App\Models\Product;
use App\Shipping\BookingNotCreated;
use App\Shipping\DirectCarrierGateway;
use App\Shipping\DpdGateway;
use App\Shipping\MockCarrierGateway;
use App\Shipping\ShippingGateway;
use App\Shipping\ShippingManager;
use App\Shipping\ShippingQuoteStore;
use App\Support\CheckoutCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class DirectCarrierShippingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.shipping.mock' => true, 'services.shipping.carriers.dpd.key' => '', 'services.shipping.carriers.dpd.secret' => '']);
        Http::preventStrayRequests();
        Storage::fake('local');
        Storage::fake('public');
    }

    private function product(array $attributes = []): Product
    {
        return Product::factory()->create(array_replace([
            'price' => '£50.00', 'shipping_weight_kg' => 2, 'shipping_length_cm' => 30,
            'shipping_width_cm' => 20, 'shipping_height_cm' => 10,
            'shipping_class' => 'standard',
        ], $attributes));
    }

    private function mixedItems(): array
    {
        $products = [
            $this->product(),
            $this->product(['shipping_length_cm' => 175, 'shipping_width_cm' => 5, 'shipping_height_cm' => 5]),
            $this->product(['shipping_class' => 'freight', 'shipping_weight_kg' => 75, 'shipping_length_cm' => 110, 'shipping_width_cm' => 70, 'shipping_height_cm' => 90]),
        ];

        return array_map(fn (Product $product) => ['product_id' => $product->id, 'quantity' => 1], $products);
    }

    private function requestBody(array $items): array
    {
        return [
            'shipping_address_line1' => '10 High Street', 'shipping_city' => 'London',
            'shipping_postcode' => 'IG6 3UG', 'shipping_country' => 'United Kingdom', 'items' => $items,
        ];
    }

    private function quote(array $items): array
    {
        return $this->postJson('/api/v1/shipping/options', $this->requestBody($items))->assertOk()->json('options.0');
    }

    private function order(array $quote): Order
    {
        return Order::factory()->paid()->create([
            'customer_name' => 'Test Customer', 'customer_phone' => '07700 900123',
            'shipping_address_line1' => '10 High Street', 'shipping_city' => 'London',
            'shipping_postcode' => 'IG6 3UG', 'shipping_country' => 'GB',
            'shipping_metadata' => ['fulfilment_method' => 'delivery', 'selected_delivery_option' => $quote],
        ]);
    }

    private function admin(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
    }

    private function context(array $carriers): array
    {
        return ['parcels' => array_map(fn (string $carrier, int $index) => [
            'reference' => 'parcel_'.($index + 1), 'carrier' => $carrier,
            'length' => 32, 'width' => 22, 'height' => 12, 'weight' => 2.15,
            'distance_unit' => 'cm', 'mass_unit' => 'kg',
        ], $carriers, array_keys($carriers))];
    }

    public function test_mixed_quote_preserves_carrier_groups_and_marks_every_test_price_as_mock(): void
    {
        $items = $this->mixedItems();
        $quote = $this->quote($items);

        $this->assertSame('direct_carriers', $quote['provider']);
        $this->assertSame('mock', $quote['mode']);
        $this->assertSame(120, $quote['rate']);
        $this->assertEqualsCanonicalizing(['dpd', 'tuffnells', 'palletways'], array_keys($quote['carrier_options']));
        $this->assertCount(3, $quote['parcels']);
        foreach ($quote['carrier_options'] as $carrier => $option) {
            $this->assertSame('mock', $option['mode']);
            $this->assertSame([$carrier], array_unique(array_column($option['parcels'], 'carrier')));
        }
        $this->assertSame($quote['parcel_signature'], app(ShippingQuoteStore::class)->resolve($quote['quote_token'])['parcel_signature']);
        Http::assertNothingSent();
    }

    public function test_mixed_order_checks_payment_before_booking_even_if_another_carrier_comes_first(): void
    {
        $context = $this->context(['tuffnells', 'palletways']);
        $order = $this->order(app(DirectCarrierGateway::class)->quote([], [], $context)[0]);
        $order->update(['payment_status' => 'pending']);
        $this->admin();
        $this->postJson('/api/admin/orders/'.$order->id.'/shipping/label')->assertUnprocessable();
        $this->assertArrayNotHasKey('booking_attempts', $order->refresh()->shipping_metadata);
        $this->assertSame([], Storage::disk('local')->allFiles());
        Http::assertNothingSent();
    }

    public function test_refund_during_first_carrier_booking_preserves_its_label_and_blocks_the_next_charge(): void
    {
        $router = new class extends DirectCarrierGateway
        {
            protected function gateway(string $carrier): ShippingGateway
            {
                if ($carrier !== 'palletways') {
                    return parent::gateway($carrier);
                }

                return new class($carrier) extends MockCarrierGateway
                {
                    public function createLabel(Order $order, array $context = []): array
                    {
                        $payload = parent::createLabel($order, $context);
                        $order->fresh()->update(['status' => 'cancelled', 'payment_status' => 'refunded']);

                        return $payload;
                    }
                };
            }
        };
        $context = $this->context(['palletways', 'dpd']);
        $order = $this->order($router->quote([], [], $context)[0]);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $router->createLabel($order, $context);
                $this->fail('The second carrier must not be booked after a refund.');
            } catch (BookingNotCreated $exception) {
                $this->assertStringContainsString('paid, active delivery order', $exception->getMessage());
            }
            $metadata = $order->refresh()->shipping_metadata;
            $this->assertSame('cancelled', $order->status);
            $this->assertSame(['palletways' => 'complete'], $metadata['booking_attempts']);
            $this->assertSame(['palletways'], array_column($metadata['shipments'], 'provider'));
            $this->assertSame([$metadata['shipments'][0]['label_path']], Storage::disk('local')->allFiles());
        }
        Http::assertNothingSent();
    }

    public function test_portal_draft_cannot_book_a_mixed_order_or_a_different_carrier(): void
    {
        $this->admin();
        foreach ([['dpd'], ['tuffnells', 'palletways']] as $carriers) {
            $order = $this->order(app(DirectCarrierGateway::class)->quote([], [], $this->context($carriers))[0]);
            $this->postJson('/api/admin/orders/'.$order->id.'/shipping/label', ['palletways_draft' => true])->assertUnprocessable();
            $this->assertArrayNotHasKey('booking_attempts', $order->refresh()->shipping_metadata);
        }
        $this->assertSame([], Storage::disk('local')->allFiles());
        Http::assertNothingSent();
    }

    public function test_admin_books_all_groups_with_private_individual_labels_and_repeating_is_idempotent(): void
    {
        $order = $this->order($this->quote($this->mixedItems()));
        $this->admin();
        $created = $this->postJson('/api/admin/orders/'.$order->id.'/shipping/label')->assertOk()
            ->assertJsonPath('status', 'processing')->assertJsonPath('shipping_provider', 'direct_carriers');
        $records = $created->json('shipping_metadata.shipments');

        $this->assertCount(3, $records);
        $this->assertEqualsCanonicalizing(['dpd', 'tuffnells', 'palletways'], array_column($records, 'provider'));
        foreach ($records as $index => $record) {
            $this->assertSame('local', $record['label_disk']);
            Storage::disk('local')->assertExists($record['label_path']);
            Storage::disk('public')->assertMissing($record['label_path']);
            $this->get('/api/admin/orders/'.$order->id.'/shipping/label/download?shipment='.$index)
                ->assertOk()->assertDownload(basename($record['label_path']));
        }
        $this->get('/api/admin/orders/'.$order->id.'/shipping/label/download?shipment=99')->assertNotFound();
        $repeated = $this->postJson('/api/admin/orders/'.$order->id.'/shipping/label')->assertOk();
        $this->assertSame(array_column($records, 'shipment_id'), array_column($repeated->json('shipping_metadata.shipments'), 'shipment_id'));
        $this->assertCount(3, Storage::disk('local')->allFiles());
        $this->assertSame(['complete', 'complete', 'complete'], array_values($repeated->json('shipping_metadata.booking_attempts')));
        Http::assertNothingSent();
    }

    public function test_an_order_is_delivered_only_when_every_carrier_has_delivered(): void
    {
        $order = $this->order($this->quote($this->mixedItems()));
        $this->admin();
        $this->postJson('/api/admin/orders/'.$order->id.'/shipping/label')->assertOk();
        $metadata = $order->refresh()->shipping_metadata;
        foreach ($metadata['shipments'] as $index => &$shipment) {
            $shipment['status'] = $index === 2 ? 'in_transit' : 'delivered';
        }
        unset($shipment);
        $order->update(['shipping_metadata' => $metadata]);
        $this->postJson('/api/admin/orders/'.$order->id.'/shipping/track')->assertOk()
            ->assertJsonPath('shipping_status', 'in_transit')->assertJsonPath('status', 'shipped');

        $metadata = $order->refresh()->shipping_metadata;
        foreach ($metadata['shipments'] as &$shipment) {
            $shipment['status'] = 'delivered';
        }
        unset($shipment);
        $order->update(['shipping_metadata' => $metadata]);
        $this->postJson('/api/admin/orders/'.$order->id.'/shipping/track')->assertOk()
            ->assertJsonPath('shipping_status', 'delivered')->assertJsonPath('status', 'delivered');
    }

    #[DataProvider('changedEnvironment')]
    public function test_quote_cannot_be_booked_after_changing_environment_or_carrier_account(string $setting, mixed $value): void
    {
        $order = $this->order($this->quote([['product_id' => $this->product()->id, 'quantity' => 1]]));
        $this->admin();
        config([$setting => $value]);
        $response = $this->postJson('/api/admin/orders/'.$order->id.'/shipping/label')->assertUnprocessable();
        $this->assertStringContainsString('different shipping environment', $response->json('message'));
        $this->assertArrayNotHasKey('booking_attempts', $order->refresh()->shipping_metadata);
        Http::assertNothingSent();
    }

    public static function changedEnvironment(): array
    {
        return [
            'mock to live' => ['services.shipping.mock', false],
            'sandbox host changes' => ['services.shipping.carriers.dpd.base_url', 'https://api.customers.dpd.co.uk'],
            'account changes' => ['services.shipping.carriers.dpd.key', 'new-account-key'],
        ];
    }

    public function test_production_does_not_offer_mock_prices_even_when_mock_flag_is_enabled(): void
    {
        $product = $this->product();
        $previousEnvironment = app()->environment();
        app()->instance('env', 'production');
        try {
            $response = $this->postJson('/api/v1/shipping/options', $this->requestBody([['product_id' => $product->id, 'quantity' => 1]]))
                ->assertUnprocessable();
            $response->assertJsonPath('code', 'dpd_credentials_missing')->assertJsonPath('carrier', 'dpd');
            $this->assertNull($response->json('options'));
            Http::assertNothingSent();
        } finally {
            app()->instance('env', $previousEnvironment);
        }
    }

    #[DataProvider('unavailableCarrierPrices')]
    public function test_live_quotes_fail_without_carrier_access_or_tariff_enablement(string $shippingClass, string $carrier): void
    {
        config(['services.shipping.mock' => false, 'services.shipping.carriers.palletways.pricebook_enabled' => false]);
        $product = $this->product(['shipping_class' => $shippingClass, 'freight_delivery_price' => 0]);
        $response = $this->postJson('/api/v1/shipping/options', $this->requestBody([['product_id' => $product->id, 'quantity' => 1]]))
            ->assertUnprocessable();
        $response->assertJsonPath('carrier', strtolower($carrier));
        $response->assertJsonPath('code', $carrier === 'DPD' ? 'dpd_credentials_missing' : 'palletways_pricebook_disabled');
        $this->assertStringNotContainsString('API', $response->json('message'));
        $this->assertNull($response->json('options'));
        Http::assertNothingSent();
    }

    public static function unavailableCarrierPrices(): array
    {
        return ['DPD' => ['standard', 'DPD'], 'Palletways' => ['freight', 'Palletways']];
    }

    public function test_disabled_tuffnells_blocks_divider_bars_and_mixed_baskets_without_a_partial_price(): void
    {
        config(['services.shipping.mock' => false, 'services.shipping.carriers.tuffnells.enabled' => false]);
        $bar = $this->product(['shipping_length_cm' => 250, 'shipping_width_cm' => 3, 'shipping_height_cm' => 0.09]);
        $items = [['product_id' => $bar->id, 'quantity' => 1]];
        $small = $this->product(['shipping_length_cm' => 3, 'shipping_width_cm' => 3, 'shipping_height_cm' => 3]);
        foreach ([[], [['product_id' => $small->id, 'quantity' => 1]]] as $otherItems) {
            $this->postJson('/api/v1/shipping/options', $this->requestBody([...$items, ...$otherItems]))
                ->assertUnprocessable()
                ->assertJsonPath('code', 'tuffnells_disabled')
                ->assertJsonPath('carrier', 'tuffnells')
                ->assertJsonMissingPath('options');
        }
        Http::assertNothingSent();
    }

    public function test_changing_the_basket_rejects_a_previously_valid_quote_token(): void
    {
        $product = $this->product();
        $items = [['product_id' => $product->id, 'quantity' => 1]];
        $quote = $this->quote($items);
        $calculator = app(CheckoutCalculator::class);
        $address = ShippingManager::checkoutAddress($this->requestBody($items));
        $this->assertSame(10.0, $calculator->calculate($items, null, 'delivery', $quote['quote_token'], $address)['shipping']);
        $items[0]['quantity'] = 2;
        try {
            $calculator->calculate($items, null, 'delivery', $quote['quote_token'], $address);
            $this->fail('A changed basket must obtain a new carrier quote.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('shipping_option_token', $exception->errors());
            $this->assertStringContainsString('have changed', $exception->getMessage());
        }
    }

    public function test_quotes_accept_equivalent_address_formatting_but_reject_a_changed_destination(): void
    {
        $items = [['product_id' => $this->product()->id, 'quantity' => 1]];
        $quote = $this->quote($items);
        $address = ['street1' => ' 10   HIGH STREET ', 'city' => ' LONDON ', 'postcode' => 'ig63ug', 'country' => 'UK'];
        $calculator = app(CheckoutCalculator::class);
        $this->assertSame(10.0, $calculator->calculate($items, null, 'delivery', $quote['quote_token'], $address)['shipping']);
        $address['postcode'] = 'BT1 5GS';
        try {
            $calculator->calculate($items, null, 'delivery', $quote['quote_token'], $address);
            $this->fail('A changed delivery destination must obtain a new carrier quote.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('shipping_option_token', $exception->errors());
            $this->assertStringContainsString('delivery address has changed', $exception->getMessage());
        }
    }

    public function test_changing_an_unused_carrier_account_does_not_invalidate_the_order_quote(): void
    {
        $order = $this->order($this->quote([['product_id' => $this->product()->id, 'quantity' => 1]]));
        config(['services.shipping.carriers.tuffnells.api_key' => 'unrelated-new-account']);
        $this->admin();
        $response = $this->postJson('/api/admin/orders/'.$order->id.'/shipping/label')->assertOk();
        $this->assertSame(['dpd'], array_column($response->json('shipping_metadata.shipments'), 'provider'));
        Http::assertNothingSent();
    }

    public function test_a_retired_carrier_quote_cannot_be_reused_even_if_the_old_environment_matches(): void
    {
        // Model a cached quote created before a carrier was retired, with no API keys in mock mode.
        $identity = ['mock' => true, 'retired' => [
            'base_url' => null, 'key' => null, 'client_id' => null, 'account_number' => null, 'api_key' => null,
        ]];
        $quote = [
            'carrier_options' => ['retired' => ['service_code' => 'test_delivery']],
            'environment' => hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR)),
        ];
        $this->assertFalse(app(DirectCarrierGateway::class)->matchesEnvironment($quote));
        Http::assertNothingSent();
    }

    public function test_tuffnells_quote_rejects_an_outdated_collection_option_or_tax_basis_before_payment(): void
    {
        config([
            'services.shipping.mock' => false,
            'services.shipping.carriers.tuffnells.enabled' => true,
            'services.shipping.carriers.tuffnells.api_key' => 'test-key',
            'services.shipping.carriers.tuffnells.collection_option' => 'next_day',
        ]);
        Http::fake([
            'https://www.tuffnells.co.uk/api/v1/quotes' => Http::response(['quotes' => [[
                'service' => 'lengths', 'serviceLabel' => 'Tuffnells Lengths', 'available' => true,
                'subtotalPence' => 1200, 'vatPence' => 240, 'totalPence' => 1440,
            ]]]),
        ]);
        $items = [['product_id' => $this->product(['shipping_length_cm' => 130])->id, 'quantity' => 1]];
        $quote = $this->quote($items);
        $gateway = app(DirectCarrierGateway::class);
        $this->assertTrue($gateway->matchesEnvironment($quote));
        $this->assertEquals(12, $quote['rate']);
        $this->assertSame(1440, $quote['carrier_options']['tuffnells']['total_pence']);
        Http::assertSentCount(1);

        config(['services.shipping.carriers.tuffnells.collection_option' => 'area_day']);
        $this->assertFalse($gateway->matchesEnvironment($quote));
        $this->assertTrue($gateway->matchesAccountEnvironment($quote));
        config(['services.shipping.carriers.tuffnells.collection_option' => 'next_day']);

        $quote['carrier_options']['tuffnells']['tax_basis'] = 'carrier_net_freight_and_surcharges_plus_store_vat';
        $this->assertFalse($gateway->matchesEnvironment($quote));
        $this->assertTrue($gateway->matchesAccountEnvironment($quote));
    }

    #[DataProvider('changedEnvironment')]
    public function test_checkout_rejects_an_unexpired_quote_from_a_different_shipping_environment(string $setting, mixed $value): void
    {
        $items = [['product_id' => $this->product()->id, 'quantity' => 1]];
        $quote = $this->quote($items);
        $address = ShippingManager::checkoutAddress($this->requestBody($items));
        config([$setting => $value]);
        try {
            app(CheckoutCalculator::class)->calculate($items, null, 'delivery', $quote['quote_token'], $address);
            $this->fail('Checkout must not charge a stale mock price or a quote from a different account.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('shipping_option_token', $exception->errors());
            $this->assertStringContainsString('Shipping settings have changed', $exception->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_completed_groups_remain_saved_and_an_uncertain_group_is_never_booked_twice(): void
    {
        $router = new class extends DirectCarrierGateway
        {
            public array $bookingCalls = [];

            protected function gateway(string $carrier): ShippingGateway
            {
                return new class($carrier, $this) extends MockCarrierGateway
                {
                    public function __construct(private string $testCarrier, private DirectCarrierGateway $router)
                    {
                        parent::__construct($testCarrier);
                    }

                    public function createLabel(Order $order, array $context = []): array
                    {
                        $this->router->bookingCalls[] = $this->testCarrier;
                        if ($this->testCarrier === 'tuffnells') {
                            throw new RuntimeException('Carrier booking timed out.');
                        }

                        return parent::createLabel($order, $context);
                    }
                };
            }
        };
        $context = $this->context(['dpd', 'tuffnells', 'palletways']);
        $order = $this->order($router->quote([], [], $context)[0]);
        try {
            $router->createLabel($order, $context);
            $this->fail('The Tuffnells booking should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Carrier booking timed out.', $exception->getMessage());
        }
        $metadata = $order->refresh()->shipping_metadata;
        $this->assertSame('complete', $metadata['booking_attempts']['dpd']);
        $this->assertSame('pending', $metadata['booking_attempts']['tuffnells']);
        $this->assertArrayNotHasKey('palletways', $metadata['booking_attempts']);
        $this->assertCount(1, $metadata['shipments']);
        $this->assertSame('dpd', $metadata['shipments'][0]['provider']);
        Storage::disk('local')->assertExists($metadata['shipments'][0]['label_path']);
        try {
            $router->createLabel($order, $context);
            $this->fail('Pending carrier bookings must be reconciled before retrying.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('reconciliation', $exception->getMessage());
        }
        $this->assertSame(['dpd', 'tuffnells'], $router->bookingCalls);
    }

    public function test_router_preserves_confirmed_dpd_booking_and_recovers_a_failed_label_download(): void
    {
        config([
            'services.shipping.carriers.dpd.base_url' => 'https://developers.api.customers.dpd.co.uk',
            'services.shipping.carriers.dpd.key' => 'test-key', 'services.shipping.carriers.dpd.secret' => 'test-secret',
            'services.shipping.from_name' => 'Midia Metal', 'services.shipping.from_company' => 'Midia Metal',
            'services.shipping.from_address_line1' => 'Unit 8A Cromwell Centre', 'services.shipping.from_address_line2' => '',
            'services.shipping.from_city' => 'Ilford', 'services.shipping.from_county' => '',
            'services.shipping.from_postcode' => 'IG6 3UG', 'services.shipping.from_country' => 'GB',
        ]);
        $labelAttempts = 0;
        Http::fake(function (Request $request) use (&$labelAttempts) {
            if (str_ends_with($request->url(), '/auth/access')) {
                return Http::response(['data' => ['accessToken' => 'access-token']]);
            }
            if (str_ends_with($request->url(), '/reference/outboundservices')) {
                return Http::response(['data' => [['networkKey' => '1^12']]]);
            }
            if (str_ends_with($request->url(), '/shipments/domestic')) {
                return Http::response(['data' => ['shipmentId' => 'confirmed-dpd', 'consignments' => [['parcelNumber' => ['15501234567890']]]]]);
            }
            if (str_contains($request->url(), '/labels?')) {
                return ++$labelAttempts === 1 ? Http::response([], 503) : Http::response(['printString' => ['<html>Confirmed DPD label</html>']]);
            }
            throw new RuntimeException('Unexpected HTTP request.');
        });
        $context = $this->context(['dpd']);
        $quote = (new DirectCarrierGateway)->quote([], [], $context)[0];
        $quote['carrier_options']['dpd']['service_code'] = '1^12';
        $order = $this->order($quote);
        $router = new class extends DirectCarrierGateway
        {
            protected function gateway(string $carrier): ShippingGateway
            {
                return app(DpdGateway::class);
            }
        };
        try {
            $router->createLabel($order, $context);
            $this->fail('The initial label download should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('retrieve the label', $exception->getMessage());
        }
        $this->assertSame('confirmed-dpd', $order->refresh()->shipping_metadata['dpd_booking']['shipment_id']);
        $this->assertSame('pending', $order->shipping_metadata['booking_attempts']['dpd']);
        $result = $router->createLabel($order, $context);
        $this->assertSame('complete', $result['shipping_metadata']['booking_attempts']['dpd']);
        $this->assertSame('confirmed-dpd', $result['shipping_metadata']['dpd_booking']['shipment_id']);
        $this->assertCount(1, $result['shipping_metadata']['shipments']);
        Storage::disk('local')->assertExists($result['shipping_metadata']['shipments'][0]['label_path']);
        $this->assertSame(2, $labelAttempts);

        $label = $result['shipping_metadata']['shipments'][0]['label_path'];
        Storage::disk('local')->delete($label);
        $recovered = $router->createLabel($order, $context);
        Storage::disk('local')->assertExists($label);
        $this->assertSame($result['tracking_number'], $recovered['tracking_number']);
        $this->assertSame(3, $labelAttempts);
        $this->assertCount(1, Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/shipments/domestic')));
    }

    #[DataProvider('incompleteParcelConfirmations')]
    public function test_partial_parcel_confirmations_remain_pending_without_rebooking_or_false_delivery(bool $duplicateReferences): void
    {
        $router = new class($duplicateReferences) extends DirectCarrierGateway
        {
            public int $bookingCalls = 0;

            public function __construct(public bool $duplicateReferences) {}

            protected function gateway(string $carrier): ShippingGateway
            {
                return new class($carrier, $this) extends MockCarrierGateway
                {
                    public function __construct(string $carrier, private DirectCarrierGateway $router)
                    {
                        parent::__construct($carrier);
                    }

                    public function createLabel(Order $order, array $context = []): array
                    {
                        $this->router->bookingCalls++;
                        if (! $this->router->duplicateReferences) {
                            $context['parcels'] = array_slice($context['parcels'], 0, 1);
                        }
                        $payload = parent::createLabel($order, $context);
                        if ($this->router->duplicateReferences) {
                            $payload['shipping_metadata']['shipments'][1]['parcel_reference'] = $payload['shipping_metadata']['shipments'][0]['parcel_reference'];
                        }

                        return $payload;
                    }
                };
            }
        };
        $context = $this->context(['tuffnells', 'tuffnells']);
        $order = $this->order($router->quote([], [], $context)[0]);
        try {
            $router->createLabel($order, $context);
            $this->fail('Every expected parcel reference must be confirmed exactly once.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('confirmed only part', $exception->getMessage());
        }
        $metadata = $order->refresh()->shipping_metadata;
        $this->assertSame('pending', $metadata['booking_attempts']['tuffnells']);
        $this->assertCount($duplicateReferences ? 2 : 1, $metadata['shipments']);
        $confirmedIds = array_column($metadata['shipments'], 'shipment_id');
        foreach ($metadata['shipments'] as &$shipment) {
            Storage::disk('local')->assertExists($shipment['label_path']);
            $shipment['status'] = 'delivered';
        }
        unset($shipment);
        $order->update(['shipping_metadata' => $metadata]);
        $tracking = $router->track($order);
        $this->assertSame('pre_transit', $tracking['shipping_status']);
        $this->assertSame(['delivered'], array_values(array_unique(array_column($tracking['shipping_metadata']['shipments'], 'status'))));
        try {
            $router->createLabel($order, $context);
            $this->fail('A partial booking must be reconciled before any retry.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('reconciliation', $exception->getMessage());
        }
        $this->assertSame(1, $router->bookingCalls);
        $this->assertSame($confirmedIds, array_column($order->refresh()->shipping_metadata['shipments'], 'shipment_id'));
        Http::assertNothingSent();
    }

    public static function incompleteParcelConfirmations(): array
    {
        return ['only one of two parcels confirmed' => [false], 'duplicate reference leaves a parcel unconfirmed' => [true]];
    }

    public function test_partial_cancellation_retry_skips_carriers_that_already_confirmed_cancellation(): void
    {
        $router = new class extends DirectCarrierGateway
        {
            public array $cancellationCalls = [];

            public bool $failTuffnells = true;

            protected function gateway(string $carrier): ShippingGateway
            {
                return new class($carrier, $this) extends MockCarrierGateway
                {
                    public function __construct(private string $testCarrier, private DirectCarrierGateway $router)
                    {
                        parent::__construct($testCarrier);
                    }

                    public function voidShipment(Order $order): array
                    {
                        $this->router->cancellationCalls[] = $this->testCarrier;
                        if ($this->testCarrier === 'tuffnells' && $this->router->failTuffnells) {
                            throw new RuntimeException('Cancellation temporarily unavailable.');
                        }

                        return parent::voidShipment($order);
                    }
                };
            }
        };
        $context = $this->context(['dpd', 'tuffnells', 'palletways']);
        $order = $this->order($router->quote([], [], $context)[0]);
        $router->createLabel($order, $context);
        try {
            $router->voidShipment($order);
            $this->fail('The first Tuffnells cancellation should fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Cancellation temporarily unavailable.', $exception->getMessage());
        }
        $records = collect($order->refresh()->shipping_metadata['shipments'])->keyBy('provider');
        $this->assertSame('voided', $records['dpd']['status']);
        $this->assertSame('pre_transit', $records['tuffnells']['status']);
        $this->assertSame('pre_transit', $records['palletways']['status']);

        $router->failTuffnells = false;
        $result = $router->voidShipment($order);
        $this->assertSame('voided', $result['shipping_status']);
        $this->assertSame(['dpd', 'tuffnells', 'tuffnells', 'palletways'], $router->cancellationCalls);
        $this->assertSame(['voided'], array_values(array_unique(array_column($result['shipping_metadata']['shipments'], 'status'))));
        $router->voidShipment($order->refresh());
        $this->assertSame(['dpd', 'tuffnells', 'tuffnells', 'palletways'], $router->cancellationCalls);
        Http::assertNothingSent();
    }
}
