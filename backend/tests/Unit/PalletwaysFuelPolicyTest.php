<?php

namespace Tests\Unit;

use App\Shipping\PalletwaysFuelPolicy;
use App\Shipping\ShippingQuoteException;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PalletwaysFuelPolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-04 12:00:00', 'Europe/London'));
        config([
            'services.shipping.carriers.palletways.fuel_mode' => 'percentage',
            'services.shipping.carriers.palletways.fuel_percent' => '12.50',
            'services.shipping.carriers.palletways.fuel_basis' => 'base_carriage',
            'services.shipping.carriers.palletways.fuel_valid_from' => '2026-12-01',
            'services.shipping.carriers.palletways.fuel_valid_until' => '2026-12-31',
            'services.shipping.carriers.palletways.fuel_source' => '  Depot confirmation December 2026  ',
        ]);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_confirmed_policy_preserves_calculation_terms_without_exposing_source_text(): void
    {
        $policy = app(PalletwaysFuelPolicy::class)->current();
        $this->assertSame('percentage', $policy['mode']);
        $this->assertSame(12.5, $policy['percent']);
        $this->assertSame('base_carriage', $policy['basis']);
        $this->assertSame('2026-12-01', $policy['valid_from']);
        $this->assertSame('2026-12-31', $policy['valid_until']);
        $this->assertSame(hash('sha256', 'Depot confirmation December 2026'), $policy['evidence_fingerprint']);
        $this->assertArrayNotHasKey('source', $policy);
        $this->assertStringNotContainsString('Depot confirmation December 2026', json_encode($policy, JSON_THROW_ON_ERROR));

        config(['services.shipping.carriers.palletways.fuel_source' => 'Updated depot confirmation December 2026']);
        $this->assertNotSame($policy['evidence_fingerprint'], app(PalletwaysFuelPolicy::class)->current()['evidence_fingerprint']);
    }

    public function test_fuel_included_in_tariff_requires_explicit_zero_and_has_no_extra_charge_basis(): void
    {
        config([
            'services.shipping.carriers.palletways.fuel_mode' => 'included',
            'services.shipping.carriers.palletways.fuel_percent' => '0',
            'services.shipping.carriers.palletways.fuel_basis' => 'carriage_and_tail_lift',
        ]);
        $policy = app(PalletwaysFuelPolicy::class)->current();
        $this->assertSame('included', $policy['mode']);
        $this->assertSame(0.0, $policy['percent']);
        $this->assertSame('included', $policy['basis']);
    }

    public function test_a_carrier_confirmed_zero_percentage_is_distinct_from_an_unconfigured_rate(): void
    {
        config(['services.shipping.carriers.palletways.fuel_percent' => 0]);
        $policy = app(PalletwaysFuelPolicy::class)->current();
        $this->assertSame('percentage', $policy['mode']);
        $this->assertSame(0.0, $policy['percent']);
        $this->assertSame('base_carriage', $policy['basis']);

        config(['services.shipping.carriers.palletways.fuel_percent' => null]);
        $this->expectException(RuntimeException::class);
        app(PalletwaysFuelPolicy::class)->current();
    }

    #[DataProvider('diagnosticPolicies')]
    public function test_failure_identifies_the_fuel_problem_without_exposing_account_terms(array $changes, string $reason, string $messagePart): void
    {
        foreach ($changes as $key => $value) {
            config(['services.shipping.carriers.palletways.'.$key => $value]);
        }
        try {
            app(PalletwaysFuelPolicy::class)->current();
            $this->fail('Invalid fuel terms must not return a price.');
        } catch (ShippingQuoteException $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertSame('palletways', $e->carrier);
            $this->assertStringContainsString($messagePart, $e->getMessage());
            $this->assertStringNotContainsString('Depot confirmation December 2026', $e->getMessage());
        }
    }

    public static function diagnosticPolicies(): array
    {
        return [
            'missing confirmation' => [['fuel_mode' => null], 'palletways_fuel_unconfirmed', 'have not been confirmed'],
            'missing percentage basis' => [['fuel_basis' => null], 'palletways_fuel_unconfirmed', 'have not been confirmed'],
            'invalid rate' => [['fuel_percent' => 'unknown'], 'palletways_fuel_invalid', 'need correcting'],
            'missing merchant estimate' => [['fuel_mode' => 'merchant_estimate', 'fuel_percent' => null], 'palletways_fuel_invalid', 'need correcting'],
            'nonfinite merchant estimate' => [['fuel_mode' => 'merchant_estimate', 'fuel_percent' => INF], 'palletways_fuel_invalid', 'need correcting'],
            'invalid date range' => [['fuel_valid_from' => '2026-12-31', 'fuel_valid_until' => '2026-12-01'], 'palletways_fuel_invalid', 'need correcting'],
            'future terms' => [['fuel_valid_from' => '2026-12-05'], 'palletways_fuel_not_yet_valid', 'not yet valid'],
            'expired terms' => [['fuel_valid_until' => '2026-12-03'], 'palletways_fuel_expired', 'have expired'],
        ];
    }

    public function test_the_confirmed_basis_can_include_tail_lift_and_percentage_upper_bound_is_inclusive(): void
    {
        config([
            'services.shipping.carriers.palletways.fuel_basis' => 'carriage_and_tail_lift',
            'services.shipping.carriers.palletways.fuel_percent' => '100',
        ]);
        $policy = app(PalletwaysFuelPolicy::class)->current();
        $this->assertSame('carriage_and_tail_lift', $policy['basis']);
        $this->assertSame(100.0, $policy['percent']);
    }

    #[DataProvider('invalidPolicies')]
    public function test_unknown_incomplete_malformed_and_expired_policies_cannot_supply_a_price(array $changes): void
    {
        foreach ($changes as $key => $value) {
            config(['services.shipping.carriers.palletways.'.$key => $value]);
        }
        $this->expectException(RuntimeException::class);
        app(PalletwaysFuelPolicy::class)->current();
    }

    public static function invalidPolicies(): array
    {
        return [
            'missing mode' => [['fuel_mode' => null]],
            'blank mode' => [['fuel_mode' => '']],
            'unknown cost cannot be absorbed' => [['fuel_mode' => 'absorbed_by_merchant']],
            'unconfirmed mode' => [['fuel_mode' => 'unconfirmed']],
            'missing percent' => [['fuel_percent' => null]],
            'blank percent' => [['fuel_percent' => '']],
            'invalid percent text' => [['fuel_percent' => 'unknown']],
            'negative percent' => [['fuel_percent' => -0.01]],
            'percent over upper bound' => [['fuel_percent' => 100.01]],
            'nonfinite percent' => [['fuel_percent' => INF]],
            'nan percent' => [['fuel_percent' => NAN]],
            'boolean percent' => [['fuel_percent' => false]],
            'missing fuel basis' => [['fuel_basis' => null]],
            'unknown fuel basis' => [['fuel_basis' => 'total_with_vat']],
            'included is not a percentage basis' => [['fuel_basis' => 'included']],
            'included mode needs explicit zero' => [['fuel_mode' => 'included', 'fuel_percent' => null]],
            'included mode rejects extra fuel' => [['fuel_mode' => 'included', 'fuel_percent' => 1]],
            'missing source' => [['fuel_source' => null]],
            'blank source' => [['fuel_source' => " \n\t "]],
            'missing start date' => [['fuel_valid_from' => null]],
            'missing end date' => [['fuel_valid_until' => null]],
            'noncanonical start date' => [['fuel_valid_from' => '2026-12-1']],
            'noncanonical end date' => [['fuel_valid_until' => '2026-12-4']],
            'impossible start date' => [['fuel_valid_from' => '2026-02-30']],
            'impossible end date' => [['fuel_valid_until' => '2026-12-32']],
            'date time instead of date' => [['fuel_valid_until' => '2026-12-31T23:59:59Z']],
            'inverted date range' => [['fuel_valid_from' => '2026-12-31', 'fuel_valid_until' => '2026-12-01']],
            'not yet effective' => [['fuel_valid_from' => '2026-12-05']],
            'expired' => [['fuel_valid_until' => '2026-12-03']],
            'included fuel still needs current confirmation' => [['fuel_mode' => 'included', 'fuel_percent' => 0, 'fuel_valid_until' => '2026-12-03']],
        ];
    }

    public function test_a_policy_is_valid_for_the_entire_inclusive_confirmation_day(): void
    {
        config([
            'services.shipping.carriers.palletways.fuel_valid_from' => '2026-12-04',
            'services.shipping.carriers.palletways.fuel_valid_until' => '2026-12-04',
        ]);
        $this->travelTo(Carbon::parse('2026-12-04 00:00:00', 'Europe/London'));
        $this->assertSame(12.5, app(PalletwaysFuelPolicy::class)->current()['percent']);
        $this->travelTo(Carbon::parse('2026-12-04 23:59:59', 'Europe/London'));
        $this->assertSame(12.5, app(PalletwaysFuelPolicy::class)->current()['percent']);
    }

    public function test_validity_expires_at_london_midnight_even_while_utc_is_still_the_previous_day(): void
    {
        config([
            'app.timezone' => 'UTC',
            'services.shipping.carriers.palletways.fuel_valid_from' => '2026-06-01',
            'services.shipping.carriers.palletways.fuel_valid_until' => '2026-06-30',
        ]);
        $this->travelTo(Carbon::parse('2026-06-30 22:59:59', 'UTC'));
        $this->assertSame(12.5, app(PalletwaysFuelPolicy::class)->current()['percent']);
        $this->travelTo(Carbon::parse('2026-06-30 23:00:00', 'UTC'));
        $this->expectException(RuntimeException::class);
        app(PalletwaysFuelPolicy::class)->current();
    }

    public function test_a_new_policy_starts_on_its_london_date_during_british_summer_time(): void
    {
        config([
            'app.timezone' => 'UTC',
            'services.shipping.carriers.palletways.fuel_valid_from' => '2026-07-01',
            'services.shipping.carriers.palletways.fuel_valid_until' => '2026-07-31',
        ]);
        $this->travelTo(Carbon::parse('2026-06-30 23:00:00', 'UTC'));
        $this->assertSame('2026-07-01', app(PalletwaysFuelPolicy::class)->current()['valid_from']);
    }
}
