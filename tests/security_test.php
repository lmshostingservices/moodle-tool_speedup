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

use tool_speedup\local\security;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\local\security::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\check\software::class)]
/**
 * Tests for the PHP security and end-of-life check.
 *
 * @package    tool_speedup
 * @category   test
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_speedup\local\security
 * @covers     \tool_speedup\check\software
 */
final class security_test extends \advanced_testcase {
    /**
     * Stored data as the scheduled task would save it.
     *
     * @return array
     */
    protected function data(): array {
        return [
            'time' => time(),
            'errors' => [],
            'php' => ['8.2' => security::parse_php_releases([
                '8.2.30' => ['tags' => ['security'], 'date' => '1 Oct 2026'],
                '8.2.25' => ['tags' => [''], 'date' => '1 Jun 2026'],
                '8.2.20' => ['tags' => [], 'date' => '1 Jan 2026'],
                'junk' => ['tags' => ['security']],
            ])],
            'eol' => ['php' => security::parse_eol([
                ['cycle' => '8.2', 'eol' => '2026-12-31', 'support' => '2024-12-31', 'latest' => '8.2.30'],
                ['cycle' => '8.0', 'eol' => '2023-11-26', 'support' => false, 'latest' => '8.0.30'],
            ])],
        ];
    }

    /**
     * Release data is stored in a file, and data for a source that has not been refreshed for over a week is not trusted.
     */
    public function test_storage_and_staleness(): void {
        $this->resetAfterTest();
        $data = $this->data();
        $data['fetched'] = ['php:8.2' => time() - 30 * DAYSECS, 'eol:php' => time()];
        security::save($data);
        $this->assertSame($data, security::load());
        $build = ['version' => '8.2.20', 'branch' => '8.2', 'sapi' => 'fpm-fcgi', 'distro' => ''];
        $item = security::evaluate_php($build, security::load(), time());
        // The php.net list is too old to rely on, so no vulnerability is claimed from it...
        $this->assertSame([], $item['securityfixes']);
        // ...but the fresh end-of-life data is still used.
        $this->assertSame('2026-12-31', $item['eol']);
        $this->assertFalse(security::stale());
    }

    /**
     * php.net release lists are parsed with their security tags and sorted by version.
     */
    public function test_parse_php_releases(): void {
        $releases = $this->data()['php']['8.2'];
        $this->assertSame(['8.2.20', '8.2.25', '8.2.30'], array_keys($releases));
        $this->assertTrue($releases['8.2.30']['security']);
        $this->assertFalse($releases['8.2.25']['security']);
        $single = security::parse_php_releases(['version' => '8.4.1', 'tags' => ['security']]);
        $this->assertTrue($single['8.4.1']['security']);
        $this->expectException(\Exception::class);
        security::parse_php_releases(['error' => 'Unknown version']);
    }

    /**
     * Both endoflife.date formats are understood; "false" dates become null.
     */
    public function test_parse_eol(): void {
        $classic = $this->data()['eol']['php'];
        $this->assertSame('2026-12-31', $classic['8.2']['eol']);
        $this->assertNull($classic['8.0']['support']);
        $release = ['name' => '5.0', 'eolFrom' => '2026-10-05', 'eoasFrom' => '2026-04-20', 'latest' => ['name' => '5.0.4']];
        $v1 = security::parse_eol(['result' => ['releases' => [$release]]]);
        $this->assertSame('2026-10-05', $v1['5.0']['eol']);
        $this->assertSame('5.0.4', $v1['5.0']['latest']);
    }

    /**
     * Missing security releases make an upstream build vulnerable with strong evidence.
     */
    public function test_vulnerable_upstream_build(): void {
        $item = security::evaluate_php(
            ['version' => '8.2.20', 'branch' => '8.2', 'sapi' => 'fpm-fcgi', 'distro' => ''],
            $this->data(),
            strtotime('2026-06-01')
        );
        $this->assertSame('vulnerable', $item['status']);
        $this->assertSame('strong', $item['grade']);
        $this->assertSame(['8.2.30'], $item['securityfixes']);
    }

    /**
     * A distribution build is only "possibly" affected, because distributions backport fixes.
     */
    public function test_distribution_build(): void {
        $item = security::evaluate_php(
            ['version' => '8.2.20', 'branch' => '8.2', 'sapi' => 'fpm-fcgi', 'distro' => 'Ubuntu 24.04'],
            $this->data(),
            strtotime('2026-06-01')
        );
        $this->assertSame('vulnerable', $item['status']);
        $this->assertSame('possible', $item['grade']);
    }

    /**
     * An up-to-date build is fine; one that is behind on non-security releases only is "outdated".
     */
    public function test_current_and_outdated(): void {
        $now = strtotime('2026-06-01');
        $current = security::evaluate_php(['version' => '8.2.30', 'branch' => '8.2', 'distro' => ''], $this->data(), $now);
        $this->assertSame('ok', $current['status']);
        $data = $this->data();
        $data['php']['8.2']['8.2.30']['security'] = false;
        $behind = security::evaluate_php(['version' => '8.2.25', 'branch' => '8.2', 'distro' => ''], $data, $now);
        $this->assertSame('outdated', $behind['status']);
    }

    /**
     * End-of-life dates produce "eol soon" and "eol" statuses; unknown cycles stay "unknown".
     */
    public function test_eol_status(): void {
        $data = $this->data();
        // Pretend the data was downloaded shortly before the dates being tested.
        $data['time'] = strtotime('2026-11-10');
        $soon = security::evaluate_eol('php', 'PHP', '8.2.30', '8.2', $data, strtotime('2026-11-15'));
        $this->assertSame('eolsoon', $soon['status']);
        $this->assertSame('eol', security::evaluate_eol('php', 'PHP', '8.0.30', '8.0', $data, strtotime('2026-11-15'))['status']);
        $this->assertSame('ok', security::evaluate_eol('php', 'PHP', '8.2.30', '8.2', $data, strtotime('2026-01-15'))['status']);
        $this->assertSame('unknown', security::evaluate_eol('php', 'PHP', '7.4.1', '7.4', $data, time())['status']);
    }

    /**
     * The security check reports missing data honestly instead of claiming everything is fine.
     */
    public function test_check_without_data(): void {
        $this->resetAfterTest();
        $result = (new \tool_speedup\check\software())->get_result();
        $this->assertSame(\core\check\result::UNKNOWN, $result->get_status());
        set_config('securitycheck', 0, 'tool_speedup');
        $this->assertSame(\core\check\result::NA, (new \tool_speedup\check\software())->get_result()->get_status());
    }

    /**
     * Web PHP builds are remembered only from web requests.
     */
    public function test_remember_web_php_ignores_cli(): void {
        $this->resetAfterTest();
        security::remember_web_php();
        $this->assertSame([], security::web_builds());
        $build = security::php_build();
        $this->assertSame(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $build['branch']);
    }
}
