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

namespace tool_speedup;

use tool_speedup\local\histogram;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\local\histogram::class)]
/**
 * Tests for the response time histogram.
 *
 * @package    tool_speedup
 * @category   test
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_speedup\local\histogram
 */
final class histogram_test extends \basic_testcase {
    /**
     * Values land in the right bucket.
     */
    public function test_bucket(): void {
        $this->assertSame(0, histogram::bucket(0));
        $this->assertSame(0, histogram::bucket(49.9));
        $this->assertSame(1, histogram::bucket(50));
        $this->assertSame(6, histogram::bucket(999));
        $this->assertSame(count(histogram::BOUNDS), histogram::bucket(1000000));
    }

    /**
     * Histograms survive storage and merge correctly.
     */
    public function test_format_parse_merge(): void {
        $a = histogram::empty();
        $a[2] = 5;
        $b = histogram::parse(histogram::format($a));
        $this->assertSame($a, $b);
        $merged = histogram::merge($a, $b);
        $this->assertSame(10, $merged[2]);
        $this->assertSame(10, array_sum($merged));
        $this->assertSame(histogram::empty(), histogram::parse('garbage'));
    }

    /**
     * Percentiles are interpolated within the bucket and bounded by the maximum.
     */
    public function test_percentile(): void {
        $this->assertNull(histogram::percentile(histogram::empty(), 50));
        $counts = histogram::empty();
        $counts[histogram::bucket(120)] = 100;
        $p50 = histogram::percentile($counts, 50);
        $this->assertGreaterThanOrEqual(100, $p50);
        $this->assertLessThanOrEqual(200, $p50);

        $counts = histogram::empty();
        $counts[0] = 95;
        $counts[histogram::bucket(60000)] = 5;
        $this->assertLessThan(50, histogram::percentile($counts, 50));
        $this->assertLessThanOrEqual(60000, histogram::percentile($counts, 99, 60000));
        $this->assertGreaterThanOrEqual(34000, histogram::percentile($counts, 99, 60000));
    }
}
