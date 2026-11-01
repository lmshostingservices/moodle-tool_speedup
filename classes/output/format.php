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

namespace tool_speedup\output;

/**
 * Number formatting helpers for the reports.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class format {
    /**
     * Format a duration in milliseconds as "850 ms" or "2.4 s".
     *
     * @param float|null $ms Milliseconds.
     * @return string
     */
    public static function ms(?float $ms): string {
        if ($ms === null) {
            return '–';
        }
        if ($ms >= 10000) {
            return get_string('unit_s', 'tool_speedup', format_float($ms / 1000, 0));
        }
        if ($ms >= 1000) {
            return get_string('unit_s', 'tool_speedup', format_float($ms / 1000, 1));
        }
        if ($ms >= 10) {
            return get_string('unit_ms', 'tool_speedup', format_float($ms, 0));
        }
        return get_string('unit_ms', 'tool_speedup', format_float($ms, $ms >= 1 ? 1 : 2));
    }

    /**
     * Format a fraction as a percentage.
     *
     * @param float|null $fraction Value between 0 and 1.
     * @param int $decimals Decimal places.
     * @return string
     */
    public static function pct(?float $fraction, int $decimals = 0): string {
        if ($fraction === null) {
            return '–';
        }
        return get_string('unit_pct', 'tool_speedup', format_float($fraction * 100, $decimals));
    }

    /**
     * Format a whole number with thousands separators.
     *
     * @param float|int|null $value Number.
     * @return string
     */
    public static function number($value): string {
        if ($value === null) {
            return '–';
        }
        return format_float((float) $value, 0, true);
    }

    /**
     * Format user waiting time in seconds per day as hours or minutes per day.
     *
     * @param int $seconds Seconds per day.
     * @return string
     */
    public static function impact(int $seconds): string {
        if ($seconds <= 0) {
            return '';
        }
        if ($seconds >= HOURSECS) {
            return get_string('impact_hours', 'tool_speedup', format_float($seconds / HOURSECS, 1));
        }
        return get_string('impact_minutes', 'tool_speedup', max(1, (int) round($seconds / MINSECS)));
    }

    /**
     * Width for a bar, as a percentage between 0 and 100.
     *
     * @param float $value Value.
     * @param float $max Largest value.
     * @return int
     */
    public static function bar(float $value, float $max): int {
        if ($max <= 0 || $value <= 0) {
            return 0;
        }
        return (int) max(1, min(100, round($value / $max * 100)));
    }

    /**
     * Rating name for a page time.
     *
     * @param float|null $ms Milliseconds.
     * @return string good, fair or poor.
     */
    public static function rating(?float $ms): string {
        if ($ms === null) {
            return 'none';
        }
        if ($ms < 1000) {
            return 'good';
        }
        return $ms < 3000 ? 'fair' : 'poor';
    }
}
