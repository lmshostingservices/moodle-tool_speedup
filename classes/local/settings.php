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
 * Typed access to Speed Up settings with safe defaults.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class settings {
    /** @var array Default value for every setting. */
    public const DEFAULTS = [
        'enabled' => 1,
        'recordrate' => 100,
        'profilerate' => 5,
        'profileperiod' => 10,
        'slowms' => 2000,
        'maxloadpercpu' => 4,
        'maxbuffermb' => 100,
        'retentiondays' => 35,
        'sampledays' => 7,
        'showbanner' => 1,
        'securitycheck' => 1,
    ];

    /**
     * Get a setting, falling back to its default.
     *
     * @param string $name Setting name.
     * @return mixed
     */
    public static function get(string $name) {
        $value = get_config('tool_speedup', $name);
        if ($value === false || $value === null || $value === '') {
            return self::DEFAULTS[$name] ?? null;
        }
        return $value;
    }

    /**
     * Get a setting as a number clamped to a range.
     *
     * @param string $name Setting name.
     * @param float $min Minimum allowed value.
     * @param float $max Maximum allowed value.
     * @return float
     */
    public static function number(string $name, float $min, float $max): float {
        $value = (float) self::get($name);
        return max($min, min($max, $value));
    }
}
