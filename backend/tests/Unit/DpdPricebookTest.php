<?php

namespace Tests\Unit;

use App\Shipping\DpdPricebook;
use App\Shipping\ShippingQuoteException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DpdPricebookTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.shipping.carriers.dpd.pricebook_enabled' => true,
            'services.shipping.carriers.dpd.fuel_percent' => null,
            'services.shipping.carriers.dpd.service_code' => '',
            'services.shipping.carriers.dpd.limits' => ['max_weight_kg' => 30, 'max_dimensions_cm' => [100, 70, 60]],
        ]);
    }

    private function parcel(float $weight = 2.15, array $extra = []): array
    {
        return array_replace(['carrier' => 'dpd', 'weight' => $weight, 'length' => 32, 'width' => 22, 'height' => 12,
            'distance_unit' => 'cm', 'mass_unit' => 'kg'], $extra);
    }

    #[DataProvider('agreedPrices')]
    public function test_consignment_allowance_fuel_carriage_and_vat_are_applied_once(array $weights, float $total, float $net, int $extraKg): void
    {
        $price = app(DpdPricebook::class)->price(['postcode' => 'ig6 3ug', 'country' => 'United Kingdom'], array_map(fn ($w) => $this->parcel($w), $weights));
        $this->assertEquals($total, $price['rate']);
        $this->assertEquals($net, $price['net_rate']);
        $this->assertEquals(round($total - $net, 2), $price['vat_amount']);
        $this->assertSame($extraKg, $price['price_breakdown']['additional_weight_kg']);
        $this->assertEquals(16.5, $price['price_breakdown']['fuel_percent']);
        $this->assertEquals(count($weights) * 0.2, $price['price_breakdown']['carriage_charge']);
        $this->assertSame('approved_pricebook', $price['price_source']);
    }

    public static function agreedPrices(): array
    {
        return [
            'small parcel' => [[2.15], 7.24, 6.03, 0],
            'inclusive 20kg boundary' => [[20], 7.24, 6.03, 0],
            'one gram starts next kg' => [[20.001], 7.64, 6.37, 1],
            'five extra kg' => [[25], 9.32, 7.77, 5],
            'two parcels share allowance' => [[10, 10], 7.48, 6.23, 0],
            'extra kg applies to combined weight' => [[15, 15], 11.66, 9.72, 10],
        ];
    }

    #[DataProvider('saturdayPrices')]
    public function test_saturday_uses_its_own_consignment_allowance_and_extra_weight_rate(array $weights, int $extraKg, float $net, float $total): void
    {
        $parcels = array_map(fn ($weight) => $this->parcel($weight), $weights);
        $price = app(DpdPricebook::class)->price(['postcode' => 'IG6 3UG'], $parcels, 'saturday');
        $this->assertSame('saturday', $price['dpd_tariff_service']);
        $this->assertSame($extraKg, $price['price_breakdown']['additional_weight_kg']);
        $this->assertEquals($net, $price['net_rate']);
        $this->assertEquals($total, $price['rate']);
    }

    public static function saturdayPrices(): array
    {
        return [
            'up to 10kg' => [[10], 0, 11.85, 14.22],
            'first excess gram' => [[10.001], 1, 12.49, 14.99],
            'two parcels share the 10kg allowance' => [[5.5, 5.5], 1, 12.69, 15.23],
        ];
    }

    public function test_an_unpriced_service_cannot_get_a_weekday_or_saturday_price(): void
    {
        $this->expectException(ShippingQuoteException::class);
        app(DpdPricebook::class)->price(['postcode' => 'IG6 3UG'], [$this->parcel()], 'sunday');
    }

    #[DataProvider('manualDestinations')]
    public function test_unpriced_destinations_have_specific_reasons(string $postcode, string $country, string $reason): void
    {
        try {
            app(DpdPricebook::class)->price(compact('postcode', 'country'), [$this->parcel()]);
            $this->fail('This destination needs a manual quote.');
        } catch (ShippingQuoteException $exception) {
            $this->assertSame($reason, $exception->reason);
            $this->assertSame('dpd', $exception->carrier);
        }
    }

    public static function manualDestinations(): array
    {
        return [
            ['IG6', 'GB', 'dpd_postcode_invalid'],
            ['SW1A 1AA', 'GB', 'dpd_congestion_check_required'],
            ['EC1A 1BB', 'GB', 'dpd_congestion_check_required'],
            ['BT1 5GS', 'GB', 'dpd_destination_unsupported'],
            ['PO30 1AA', 'GB', 'dpd_destination_unsupported'],
            ['TR21 0AA', 'GB', 'dpd_destination_unsupported'],
            ['HS1 2AA', 'GB', 'dpd_destination_unsupported'],
            ['D02 X285', 'IE', 'dpd_destination_unsupported'],
        ];
    }

    #[DataProvider('unpricedParcels')]
    public function test_ineligible_parcels_do_not_receive_an_underpriced_quote(array $extra, string $reason): void
    {
        try {
            app(DpdPricebook::class)->price(['postcode' => 'IG6 3UG'], [$this->parcel(2.15, $extra)]);
            $this->fail('This parcel must not use the ordinary tariff.');
        } catch (ShippingQuoteException $exception) {
            $this->assertSame($reason, $exception->reason);
        }
    }

    public static function unpricedParcels(): array
    {
        return [
            [['weight' => 30.001], 'dpd_parcel_limits_exceeded'],
            [['length' => 101], 'dpd_parcel_limits_exceeded'],
            [['length' => 100, 'width' => 70, 'height' => 60], 'dpd_special_handling_required'],
            [['non_compatible' => true], 'dpd_special_handling_required'],
            [['mass_unit' => 'lb'], 'dpd_parcel_limits_exceeded'],
            [['width' => 0], 'dpd_parcel_limits_exceeded'],
        ];
    }

    public function test_disabled_or_invalid_pricing_never_defaults_to_a_free_delivery(): void
    {
        foreach ([['pricebook_enabled', false, 'dpd_pricebook_disabled'], ['fuel_percent', '', 'dpd_fuel_invalid'],
            ['fuel_percent', -1, 'dpd_fuel_invalid'], ['fuel_percent', '16.555', 'dpd_fuel_invalid']] as [$setting, $value, $reason]) {
            config(['services.shipping.carriers.dpd.pricebook_enabled' => true, 'services.shipping.carriers.dpd.'.$setting => $value]);
            try {
                app(DpdPricebook::class)->price(['postcode' => 'IG6 3UG'], [$this->parcel()]);
                $this->fail('Invalid pricing must block checkout.');
            } catch (ShippingQuoteException $exception) {
                $this->assertSame($reason, $exception->reason);
            }
        }
    }

    public function test_zero_fuel_is_explicit_and_changes_the_quote_fingerprint(): void
    {
        $book = app(DpdPricebook::class);
        $before = $book->fingerprint();
        config(['services.shipping.carriers.dpd.fuel_percent' => 0]);
        $this->assertNotSame($before, $book->fingerprint());
        $this->assertEquals(6.24, $book->price(['postcode' => 'IG6 3UG'], [$this->parcel()])['rate']);
    }
}
