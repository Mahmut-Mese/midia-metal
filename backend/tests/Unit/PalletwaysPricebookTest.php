<?php

namespace Tests\Unit;

use App\Shipping\PalletwaysPricebook;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PalletwaysPricebookTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.shipping.carriers.palletways.pricebook_enabled' => true,
            'services.shipping.carriers.palletways.fuel_mode' => 'percentage',
            'services.shipping.carriers.palletways.fuel_percent' => 0,
            'services.shipping.carriers.palletways.fuel_basis' => 'base_carriage',
            'services.shipping.carriers.palletways.fuel_valid_from' => now('Europe/London')->toDateString(),
            'services.shipping.carriers.palletways.fuel_valid_until' => now('Europe/London')->addMonth()->toDateString(),
            'services.shipping.carriers.palletways.fuel_source' => 'Test fixture only: explicitly confirmed zero surcharge',
        ]);
    }

    private function pallet(array $overrides = []): array
    {
        return array_replace(['reference' => 'p1', 'carrier' => 'palletways', 'distance_unit' => 'cm', 'mass_unit' => 'kg',
            'length' => 120, 'width' => 120, 'height' => 220, 'weight' => 750], $overrides);
    }

    #[DataProvider('postcodeExamples')]
    public function test_postcode_zones_match_the_supplied_sheet(string $postcode, int $zone): void
    {
        $this->assertSame($zone, (new PalletwaysPricebook)->zone(['postcode' => $postcode]));
    }

    public static function postcodeExamples(): array
    {
        return [['IG6 3UG', 36], ['ig1 1aa', 37], ['SW1A2AA', 38], ['E1W 1AA', 38],
            ['W1D 3QU', 29], ['W1F 0AA', 29], ['W1T 1AA', 29], ['W1A 1AA', 38], ['W14 8AA', 38],
            ['W2 1AA', 37], ['W3 1AA', 36], ['B1 1AA', 101], ['B10 0AA', 1], ['BD1 1AA', 103],
            ['NE1 1AA', 104], ['OX1 1AA', 105], ['BA1 1AA', 131], ['BS1 1AA', 132], ['PO1 1AA', 132],
            ['CB1 1AA', 31], ['CB4 1AA', 5], ['CB8 1AA', 32], ['HP18 1AA', 32], ['HP19 1AA', 5],
            ['AB10 1AA', 9], ['EC1A 1BB', 29], ['L1 1AA', 1], ['G1 1AA', 7], ['LS1 1AA', 32]];
    }

    #[DataProvider('manualPostcodes')]
    public function test_ambiguous_offshore_incomplete_and_unlisted_destinations_need_a_quote(string $postcode): void
    {
        $this->expectException(RuntimeException::class);
        (new PalletwaysPricebook)->zone(['postcode' => $postcode]);
    }

    public static function manualPostcodes(): array
    {
        return array_map(fn ($value) => [$value], ['CB2 1AA', 'CB3 0AA', 'TR21 0AA', 'TR25 0AA', 'HS1 1AA',
            'IV40 1AA', 'PA21 1AA', 'PO30 1AA', 'JE1 1AA', 'IM1 1AA', 'BT1 1AA', 'GIR 0AA', 'ZZ1 1AA', 'IG6', '', 'IG6 3UG junk']);
    }

    public function test_tariff_amounts_tail_lift_and_vat_are_calculated_once_without_inventing_fuel(): void
    {
        $options = (new PalletwaysPricebook)->quote(['postcode' => 'IG6 3UG'], [$this->pallet()]);
        $economy = $options[0];
        // Zone 36 light pallet: £68.00 + £5 tail lift, then £14.60 VAT.
        $this->assertSame(87.6, $economy['rate']);
        $this->assertEquals(73, $economy['net_rate']);
        $this->assertSame(14.6, $economy['vat_amount']);
        $this->assertEquals(68, $economy['price_breakdown']['base_rate']);
        $this->assertSame('confirmed_carrier_percentage', $economy['price_breakdown']['fuel_policy']);
        $this->assertSame('LP', $economy['pallets'][0]['type']);
        $this->assertSame('B', $economy['service_code']);
        $this->assertSame(98.4, $options[1]['rate']);
    }

    public function test_configured_fuel_uses_base_carriage_and_rounds_before_vat(): void
    {
        config(['services.shipping.carriers.palletways.fuel_percent' => '12.5']);
        $option = (new PalletwaysPricebook)->quote(['postcode' => 'L1 1AA'], [$this->pallet(['height' => 60, 'weight' => 150])])[0];
        // £47.75 + £5 + round(£47.75 * 12.5%) = £58.72, VAT £11.74.
        $this->assertEquals(5.97, $option['price_breakdown']['fuel']);
        $this->assertSame(70.46, $option['rate']);
    }

    public function test_confirmed_basis_can_include_tail_lift_without_double_charging_vat(): void
    {
        config(['services.shipping.carriers.palletways.fuel_percent' => '12.5',
            'services.shipping.carriers.palletways.fuel_basis' => 'carriage_and_tail_lift']);
        $option = (new PalletwaysPricebook)->quote(['postcode' => 'L1 1AA'], [$this->pallet(['height' => 60, 'weight' => 150])])[0];
        // Test-only rate: (47.75 + 5) + round(52.75 * 12.5%) = 59.34 net.
        $this->assertEquals(52.75, $option['price_breakdown']['fuel_basis_amount']);
        $this->assertEquals(6.59, $option['price_breakdown']['fuel']);
        $this->assertEquals(11.87, $option['vat_amount']);
        $this->assertSame(71.21, $option['rate']);
    }

    public function test_merchant_estimate_prices_carriage_only_without_depot_terms(): void
    {
        config([
            'services.shipping.carriers.palletways.fuel_mode' => 'merchant_estimate',
            'services.shipping.carriers.palletways.fuel_percent' => '12.5',
            'services.shipping.carriers.palletways.fuel_basis' => 'carriage_and_tail_lift',
            'services.shipping.carriers.palletways.fuel_valid_from' => null,
            'services.shipping.carriers.palletways.fuel_valid_until' => null,
            'services.shipping.carriers.palletways.fuel_source' => null,
        ]);
        $option = (new PalletwaysPricebook)->quote(['postcode' => 'L1 1AA'], [$this->pallet(['height' => 60, 'weight' => 150])])[0];
        $this->assertSame(['mode' => 'merchant_estimate', 'percent' => 12.5, 'basis' => 'base_carriage'], $option['fuel_terms']);
        $this->assertSame('merchant_estimate', $option['price_breakdown']['fuel_policy']);
        $this->assertSame(47.75, $option['price_breakdown']['fuel_basis_amount']);
        $this->assertSame(5.97, $option['price_breakdown']['fuel']);
        $this->assertSame(70.46, $option['rate']);
    }

    public function test_confirmed_included_fuel_is_never_added_again(): void
    {
        config(['services.shipping.carriers.palletways.fuel_mode' => 'included']);
        $option = (new PalletwaysPricebook)->quote(['postcode' => 'IG6 3UG'], [$this->pallet()])[0];
        $this->assertSame(87.6, $option['rate']);
        $this->assertSame('included_in_tariff', $option['price_breakdown']['fuel_policy']);
        $this->assertEquals(0, $option['price_breakdown']['fuel']);
        $this->assertStringNotContainsString('Test fixture', json_encode($option));
    }

    public function test_each_pallet_has_its_own_class_rate_and_tail_lift_fee(): void
    {
        $pallets = [$this->pallet(['height' => 60, 'weight' => 150]), $this->pallet(['reference' => 'p2', 'height' => 80, 'weight' => 250])];
        $option = (new PalletwaysPricebook)->quote(['postcode' => 'L1 1AA'], $pallets)[0];
        $this->assertSame(['MQP', 'QP'], array_column($option['pallets'], 'type'));
        $this->assertEquals(10, $option['price_breakdown']['tail_lift']);
        $this->assertSame(128.4, $option['rate']); // (47.75 + 49.25 + 10) * 1.2
    }

    #[DataProvider('palletExamples')]
    public function test_weight_height_and_rotated_bases_determine_the_billing_unit(array $dimensions, string $type): void
    {
        $this->assertSame($type, (new PalletwaysPricebook)->classify([$this->pallet($dimensions)])[0]['type']);
    }

    public static function palletExamples(): array
    {
        return [[['height' => 60, 'weight' => 150], 'MQP'], [['height' => 60, 'weight' => 150.001], 'QP'],
            [['height' => 80, 'weight' => 250], 'QP'], [['height' => 80.001, 'weight' => 250], 'HP'],
            [['height' => 110, 'weight' => 500], 'HP'], [['height' => 110.001, 'weight' => 500], 'LP'],
            [['length' => 80, 'width' => 120, 'height' => 220, 'weight' => 500], 'EPL'],
            [['length' => 80.001, 'width' => 120, 'height' => 220, 'weight' => 500], 'LP']];
    }

    #[DataProvider('invalidPallets')]
    public function test_invalid_or_oversized_pallets_are_never_quoted(array $overrides): void
    {
        $this->expectException(RuntimeException::class);
        (new PalletwaysPricebook)->classify([$this->pallet($overrides)]);
    }

    public static function invalidPallets(): array
    {
        return [[['length' => 120.001]], [['width' => 120.001]], [['height' => 220.001]], [['weight' => 750.001]],
            [['weight' => NAN]], [['weight' => INF]], [['height' => 0]], [['weight' => 'invalid']], [['carrier' => 'fedex']], [['mass_unit' => 'lb']]];
    }

    public function test_combined_tail_lift_consignment_must_not_exceed_750kg(): void
    {
        $book = new PalletwaysPricebook;
        $parcels = [$this->pallet(['weight' => 375]), $this->pallet(['reference' => 'p2', 'weight' => 375])];
        $this->assertCount(2, $book->classify($parcels));
        $parcels[1]['weight'] = 375.001;
        $this->expectExceptionMessage('750 kg in total');
        $book->classify($parcels);
    }

    public function test_pricebook_contains_all_source_rates_and_each_mapped_zone_exists(): void
    {
        $data = json_decode(file_get_contents(resource_path('shipping/palletways/v4-j25.json')), true);
        $this->assertCount(36, $data['rates']);
        $this->assertCount(234, $data['zone_rules']);
        $count = 0;
        foreach ($data['rates'] as $zone => $types) {
            $this->assertCount(6, $types);
            foreach ($types as $rates) {
                foreach ($rates as $amount) {
                    $this->assertIsInt($amount);
                    $this->assertGreaterThan(0, $amount);
                    $count++;
                }
            }
        }
        $this->assertSame(432, $count);
        foreach ($data['zone_rules'] as $rule) {
            $this->assertArrayHasKey($rule['zone'], $data['rates']);
        }
        $this->assertSame(5225, $data['rates'][1]['FP']['economy']);
        $this->assertSame(6020, $data['rates'][32]['LP']['premium']);
        $this->assertSame(5425, $data['rates'][132]['MQP']['economy']);
    }
}
