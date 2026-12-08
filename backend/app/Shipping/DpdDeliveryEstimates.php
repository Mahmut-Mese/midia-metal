<?php

namespace App\Shipping;

use Carbon\CarbonImmutable;

class DpdDeliveryEstimates
{
    public function __construct(private DpdCollectionHours $collectionHours) {}

    public function notes(CarbonImmutable $now): array
    {
        $holidays = require resource_path('shipping/dpd/bank-holidays.php');
        $workingDays = collect();
        $collections = [];
        $saturdays = [];
        $today = $now->startOfDay();
        $limit = $today->addWeeks(3);
        for ($day = $today; $day->lte($limit) && isset($holidays[$day->year]); $day = $day->addDay()) {
            $monthDay = $day->format('m-d');
            // Keep the actual Christmas, Boxing Day and New Year's dates closed as well as their substitute holidays.
            if (in_array($monthDay, ['12-25', '12-26', '01-01'], true) || in_array($monthDay, $holidays[$day->year], true)) {
                continue;
            }
            if ($day->isWeekday()) {
                $workingDays->push($day);
                if (! $this->collectionHours->hasEnded($day->equalTo($today) ? $now : $day)) {
                    $collections[] = $day;
                }
            } elseif ($day->isSaturday() && $collections !== []) {
                $saturdays[] = ['delivery' => $day, 'last_collection' => end($collections)];
            }
        }

        // Show the service and price on their own when the calendar provides no date.
        $notes = ['weekday' => null, 'saturday' => null];
        $collection = $collections[0] ?? null;
        if ($collection === null) {
            return $notes;
        }
        $arrival = $workingDays->first(fn ($day) => $day->gt($collection));
        if ($arrival !== null) {
            $nextArrival = null;
            if ($collection->equalTo($today) && isset($collections[1])) {
                $nextArrival = $workingDays->first(fn ($day) => $day->gt($collections[1]));
            }
            $notes['weekday'] = $this->expected($arrival, $nextArrival, 'to');
        }

        if ($saturdays !== []) {
            $alternative = $saturdays[0]['last_collection']->equalTo($today) ? ($saturdays[1]['delivery'] ?? null) : null;
            $notes['saturday'] = $this->expected($saturdays[0]['delivery'], $alternative, 'or');
        }

        return $notes;
    }

    private function expected(CarbonImmutable $date, ?CarbonImmutable $alternative, string $join): string
    {
        if ($alternative === null) {
            return 'Expected '.$date->format('l j F');
        }

        $firstFormat = $date->isSameMonth($alternative) ? 'l j' : 'l j F';

        return 'Expected '.$date->format($firstFormat).' '.$join.' '.$alternative->format('l j F');
    }
}
