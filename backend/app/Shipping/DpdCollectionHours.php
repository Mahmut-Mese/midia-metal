<?php

namespace App\Shipping;

use App\Models\SiteSetting;
use Carbon\CarbonInterface;

class DpdCollectionHours
{
    private ?string $publishedHours = null;

    public function hasEnded(CarbonInterface $localTime): bool
    {
        $now = $localTime->format('H:i');
        $cutoff = (string) config('services.shipping.carriers.dpd.collection_cutoff');
        if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $cutoff) && $now >= $cutoff) {
            return true;
        }

        $windows = $this->openingWindows($localTime);

        return $windows !== null && ($windows === [] || $now >= max(array_column($windows, 1)));
    }

    /** @return list<array{string, string}>|null Empty on a closed day, null when hours are unknown. */
    public function openingWindows(CarbonInterface $localTime): ?array
    {
        if ($this->publishedHours === null) {
            $setting = SiteSetting::where('key', 'footer_working_hours')->first(['value']);
            // Match the storefront's published fallback only when no hours have been set.
            $this->publishedHours = $setting === null ? 'Mon-Fri: 9 AM — 6 PM' : (string) $setting->value;
        }
        $day = $localTime->isoWeekday();
        $windows = null;
        $matchedSpan = 7;
        foreach (preg_split('/[\r\n;]+/', $this->publishedHours) as $line) {
            if (! preg_match('/^\s*([a-z]+)(?:\s*(?:[-–—]|\bto\b)\s*([a-z]+))?\s*:\s*(.+?)\s*$/iu', $line, $range)) {
                continue;
            }
            $start = $this->dayNumber($range[1]);
            $end = $range[2] === '' ? $start : $this->dayNumber($range[2]);
            if ($start === null || $end === null || $day < $start || $day > $end) {
                continue;
            }

            // A single day's entry can override a range. Split shifts end at the latest close.
            $span = $end - $start;
            if ($span > $matchedSpan) {
                continue;
            }
            if ($span < $matchedSpan) {
                $matchedSpan = $span;
                $windows = null;
            }
            if (strcasecmp($range[3], 'closed') === 0) {
                $windows ??= [];

                continue;
            }

            $times = preg_split('/\s*[-–—]\s*|\s+to\s+/iu', $range[3]);
            if (count($times) !== 2) {
                continue;
            }
            $opens = $this->clockTime($times[0]);
            $closes = $this->clockTime($times[1]);
            if ($opens !== null && $closes !== null && $opens < $closes) {
                $windows[] = [$opens, $closes];
            }
        }

        return $windows;
    }

    private function dayNumber(string $name): ?int
    {
        foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'] as $index => $weekday) {
            if (strlen($name) >= 3 && str_starts_with(strtolower($weekday), strtolower($name))) {
                return $index + 1;
            }
        }

        return strtolower($name) === 'weds' ? 3 : null;
    }

    private function clockTime(string $time): ?string
    {
        if (! preg_match('/^(\d{1,2})(?:[:.]([0-5]\d))?\s*(am|pm)?$/iD', trim($time), $match)) {
            return null;
        }
        $hour = (int) $match[1];
        $minute = (int) ($match[2] ?? 0);
        if (isset($match[3])) {
            if ($hour < 1 || $hour > 12) {
                return null;
            }
            $hour = $hour % 12 + (strtolower($match[3]) === 'pm' ? 12 : 0);
        }

        return $hour < 24 || ($hour === 24 && $minute === 0) ? sprintf('%02d:%02d', $hour, $minute) : null;
    }
}
