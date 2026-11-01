<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace tool_speedup\local;

/**
 * Fixed-bucket histogram of request times, so percentiles can be merged across hours and pages.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class histogram {
    /** @var int[] Upper bound of each bucket in ms; the last bucket is open-ended. */
    public const BOUNDS = [50, 100, 200, 300, 500, 750, 1000, 1500, 2000, 3000, 5000, 8000, 13000, 21000, 34000];

    /**
     * Empty histogram.
     *
     * @return int[]
     */
    public static function empty(): array {
        return array_fill(0, count(self::BOUNDS) + 1, 0);
    }

    /**
     * Index of the bucket a value falls into.
     *
     * @param float $ms Request time in ms.
     * @return int
     */
    public static function bucket(float $ms): int {
        foreach (self::BOUNDS as $index => $bound) {
            if ($ms < $bound) {
                return $index;
            }
        }
        return count(self::BOUNDS);
    }

    /**
     * Parse a stored histogram.
     *
     * @param string $text Comma separated counts.
     * @return int[]
     */
    public static function parse(string $text): array {
        $counts = self::empty();
        foreach (explode(',', $text) as $index => $value) {
            if (isset($counts[$index])) {
                $counts[$index] = (int) $value;
            }
        }
        return $counts;
    }

    /**
     * Store a histogram as text.
     *
     * @param int[] $counts Bucket counts.
     * @return string
     */
    public static function format(array $counts): string {
        return implode(',', array_map('intval', $counts));
    }

    /**
     * Add two histograms.
     *
     * @param int[] $a First histogram.
     * @param int[] $b Second histogram.
     * @return int[]
     */
    public static function merge(array $a, array $b): array {
        $result = self::empty();
        foreach ($result as $index => $unused) {
            $result[$index] = ($a[$index] ?? 0) + ($b[$index] ?? 0);
        }
        return $result;
    }

    /**
     * Estimate a percentile by linear interpolation inside the bucket that contains it.
     *
     * @param int[] $counts Bucket counts.
     * @param float $percentile Between 0 and 100.
     * @param float|null $max Largest value seen, used to bound the open-ended bucket.
     * @return float|null Null when there is no data.
     */
    public static function percentile(array $counts, float $percentile, ?float $max = null): ?float {
        $total = array_sum($counts);
        if ($total <= 0) {
            return null;
        }
        $target = $total * $percentile / 100;
        $seen = 0;
        foreach ($counts as $index => $count) {
            if ($count <= 0) {
                continue;
            }
            if ($seen + $count >= $target) {
                $lower = $index === 0 ? 0 : self::BOUNDS[$index - 1];
                if ($index < count(self::BOUNDS)) {
                    $upper = self::BOUNDS[$index];
                } else {
                    $upper = max($lower, (float) ($max ?? $lower * 1.5));
                }
                if ($max !== null) {
                    $upper = min($upper, max($lower, $max));
                }
                $fraction = ($target - $seen) / $count;
                return round($lower + ($upper - $lower) * $fraction, 1);
            }
            $seen += $count;
        }
        return (float) ($max ?? end(self::BOUNDS));
    }
}
