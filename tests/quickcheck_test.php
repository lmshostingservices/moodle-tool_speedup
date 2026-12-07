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

use tool_speedup\local\quickcheck;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\local\quickcheck::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\local\environment::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\local\cachestats::class)]
/**
 * Tests for Quick Check.
 *
 * @package    tool_speedup
 * @category   test
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_speedup\local\quickcheck
 * @covers     \tool_speedup\local\environment
 * @covers     \tool_speedup\local\cachestats
 */
final class quickcheck_test extends \advanced_testcase {
    /**
     * Medians and 95th percentiles are reported in milliseconds per operation.
     */
    public function test_summarise_and_rate(): void {
        $summary = quickcheck::summarise([0.001, 0.002, 0.003, 0.010]);
        $this->assertEqualsWithDelta(2.5, $summary['median'], 0.001);
        $this->assertEqualsWithDelta(10, $summary['p95'], 0.001);
        $this->assertSame(4, $summary['count']);
        $this->assertNull(quickcheck::summarise([])['median']);
        $this->assertSame('good', quickcheck::rate('dbread', 0.2));
        $this->assertSame('fair', quickcheck::rate('dbread', 1));
        $this->assertSame('poor', quickcheck::rate('dbread', 5));
        $this->assertSame('unknown', quickcheck::rate('dbread', null));
    }

    /**
     * A full run completes, leaves nothing behind and rates every probe.
     */
    public function test_run(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        \curl::mock_response('<html>login</html>');
        \curl::mock_response('<html>login</html>');
        \curl::mock_response('<html>login</html>');
        $results = (new quickcheck())->run();
        $keys = array_column($results['probes'], 'key');
        $this->assertContains('dbread', $keys);
        $this->assertContains('dbwrite', $keys);
        $this->assertContains('storage', $keys);
        $this->assertContains('cache', $keys);
        $this->assertContains('http', $keys);
        foreach ($results['probes'] as $probe) {
            $this->assertContains($probe['rating'], ['good', 'fair', 'poor', 'unknown']);
        }
        $this->assertSame(0, $DB->count_records('tool_speedup_probe'));
        $this->assertSame([], glob($CFG->dataroot . '/tool_speedup_probe_*') ?: []);
        $this->assertSame([], glob($CFG->tempdir . '/tool_speedup_probe_*') ?: []);
        $this->assertArrayHasKey('php', $results['environment']);
    }

    /**
     * File system types are classified as network or local.
     */
    public function test_network_filesystems(): void {
        $this->assertTrue(\tool_speedup\local\environment::is_network_fs('nfs4'));
        $this->assertTrue(\tool_speedup\local\environment::is_network_fs('fuse.s3fs'));
        $this->assertFalse(\tool_speedup\local\environment::is_network_fs('ext4'));
        $this->assertFalse(\tool_speedup\local\environment::is_network_fs(null));
    }
}
