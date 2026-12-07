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

use tool_speedup\local\aggregator;
use tool_speedup\local\buffer;
use tool_speedup\local\stats;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\local\aggregator::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\local\stats::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\task\process_buffer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\task\cleanup::class)]
/**
 * Tests for folding measurements into statistics, and for the scheduled tasks.
 *
 * @package    tool_speedup
 * @category   test
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_speedup\local\aggregator
 * @covers     \tool_speedup\local\stats
 * @covers     \tool_speedup\task\process_buffer
 * @covers     \tool_speedup\task\cleanup
 */
final class aggregator_test extends \advanced_testcase {
    /**
     * A measurement record like the recorder writes.
     *
     * @param array $overrides Values to change.
     * @return array
     */
    protected function record(array $overrides = []): array {
        return $overrides + ['t' => time(), 'r' => '/course/view.php', 'g' => 'user', 'c' => 200, 'w' => 250.0, 'u' => 80,
            'b' => 40, 'q' => 30, 'qw' => 2, 'd' => 25.5, 'sw' => 1, 'sh' => 200, 'm' => 32768, 'o' => 120];
    }

    /**
     * A profile in which a block owns 40 ms of database time.
     *
     * @return array
     */
    protected function profile(): array {
        return ['pd' => 10, 'f' => ['lib/dml/moodle_database.php', 'blocks/html/block_html.php', 'course/view.php'],
            'fr' => [[0, 'moodle_database::get_records'], [1, 'block_html::get_content'], [2, '']],
            's' => ['0,1,2' => 4, '2' => 6]];
    }

    /**
     * Records become hourly page statistics, and a second batch is merged into the same rows.
     */
    public function test_route_statistics(): void {
        global $DB;
        $this->resetAfterTest();
        $aggregator = new aggregator();
        $aggregator->add($this->record());
        $aggregator->add($this->record(['w' => 3500.0, 'c' => 500, 'sw' => 900]));
        $aggregator->add($this->record(['r' => '/my/', 'g' => 'admin']));
        $aggregator->flush();

        $this->assertSame(2, $DB->count_records_select('tool_speedup_route', 'routehash <> ?', [aggregator::SITE_HASH]));
        $row = $DB->get_record('tool_speedup_route', ['routehash' => sha1('/course/view.php')]);
        $this->assertSame(2, (int) $row->requests);
        $this->assertSame(1, (int) $row->errors);
        $this->assertSame(1, (int) $row->sesswaitslow);
        $this->assertSame(3500, (int) $row->wallmax);
        $this->assertSame(64, (int) $row->dbqsum);

        $aggregator->add($this->record());
        $aggregator->flush();
        $row = $DB->get_record('tool_speedup_route', ['routehash' => sha1('/course/view.php')]);
        $this->assertSame(3, (int) $row->requests);

        // The slow request is kept as a sample.
        $this->assertSame(1, $DB->count_records('tool_speedup_sample'));
        $totals = stats::totals(time() - DAYSECS);
        $this->assertSame(4, (int) $totals->requests);
        $this->assertNotNull($totals->p95);
    }

    /**
     * Profiles are attributed to components and stored for the call tree view.
     */
    public function test_profile_statistics(): void {
        global $DB;
        $this->resetAfterTest();
        $aggregator = new aggregator();
        $aggregator->add($this->record(['p' => $this->profile()]));
        $aggregator->flush();

        $block = $DB->get_record('tool_speedup_comp', ['component' => 'block_html']);
        $this->assertSame(40, (int) $block->ownms);
        $this->assertSame(40, (int) $block->dbms);
        $total = $DB->get_record('tool_speedup_comp', ['component' => '_total']);
        $this->assertSame(100, (int) $total->ownms);
        $this->assertSame(1, $DB->count_records('tool_speedup_profile'));
        $this->assertSame(1, $DB->count_records_select('tool_speedup_sample', 'profileid IS NOT NULL'));

        $components = stats::components(time() - DAYSECS);
        $this->assertEqualsWithDelta(40, $components['components']['block_html']->perrequest, 0.01);
        $this->assertNotEmpty(stats::entries(time() - DAYSECS, 'block_html'));
        $routes = stats::component_routes(time() - DAYSECS, sha1('/course/view.php'));
        $this->assertArrayHasKey('block_html', $routes);
    }

    /**
     * A record kept at a lower recording rate counts for the requests it stands for.
     */
    public function test_sampling_weight(): void {
        global $DB;
        $this->resetAfterTest();
        $aggregator = new aggregator();
        $aggregator->add($this->record(['rr' => 0.25]));
        $aggregator->flush();
        $row = $DB->get_record('tool_speedup_route', ['routehash' => sha1('/course/view.php')]);
        $this->assertEquals(4, $row->requests);
        $this->assertEqualsWithDelta(1000, (float) $row->wallsum, 0.01);
    }

    /**
     * Unknown web service names and pages that do not exist are grouped, so made-up names cannot flood the tables.
     */
    public function test_route_normalisation(): void {
        global $DB;
        $this->resetAfterTest();
        $aggregator = new aggregator();
        $aggregator->add($this->record(['r' => '/lib/ajax/service.php?info=core_fetch_notifications']));
        $aggregator->add($this->record(['r' => '/lib/ajax/service.php?info=made_up_function']));
        $aggregator->add($this->record(['r' => '/missing.php?x=1', 'c' => 404]));
        $aggregator->add($this->record(['r' => '/course/view.php<script>']));
        $aggregator->flush();
        $routes = $DB->get_fieldset_select('tool_speedup_route', 'route', 'routehash <> ?', [aggregator::SITE_HASH]);
        sort($routes);
        $this->assertSame([
            '/course/view.phpscript',
            '/lib/ajax/service.php?info=core_fetch_notifications',
            '/lib/ajax/service.php?info=other',
            '/missing.php',
        ], $routes);
    }

    /**
     * The scheduled task processes buffer files in two runs and deletes them.
     */
    public function test_process_buffer_task(): void {
        global $DB;
        $this->resetAfterTest();
        buffer::append($this->record());
        buffer::append($this->record(['r' => '/my/']));
        $task = new \tool_speedup\task\process_buffer();
        ob_start();
        $task->execute();
        $this->assertSame(0, $DB->count_records_select('tool_speedup_route', 'routehash <> ?', [aggregator::SITE_HASH]));
        $task->execute();
        ob_end_clean();
        $this->assertSame(2, $DB->count_records_select('tool_speedup_route', 'routehash <> ?', [aggregator::SITE_HASH]));
        $this->assertSame([], glob(buffer::dir() . '/*.jsonl') ?: []);
        $this->assertNotEmpty(get_config('tool_speedup', 'lastprocess'));
    }

    /**
     * If the buffer outgrows its limit, the oldest data is discarded and recording pauses.
     */
    public function test_buffer_overflow_protection(): void {
        $this->resetAfterTest();
        set_config('maxbuffermb', 10, 'tool_speedup');
        $line = json_encode($this->record()) . "\n";
        make_temp_directory('tool_speedup/buffer');
        file_put_contents(buffer::dir() . '/buf-test-1.jsonl', str_repeat($line, (int) ceil(11 * 1048576 / strlen($line))));
        ob_start();
        (new \tool_speedup\task\process_buffer())->execute();
        ob_end_clean();
        $this->assertGreaterThan(time(), (int) get_config('tool_speedup', 'pauseduntil'));
        $this->assertGreaterThan(0, (int) get_config('tool_speedup', 'droppedbytes'));
        $this->assertLessThanOrEqual(10 * 1048576, buffer::size());
    }

    /**
     * Cleanup removes statistics older than the retention period.
     */
    public function test_cleanup_task(): void {
        global $DB;
        $this->resetAfterTest();
        $aggregator = new aggregator();
        $aggregator->add($this->record(['t' => time() - 400 * DAYSECS]));
        $aggregator->add($this->record());
        $aggregator->flush();
        $this->assertSame(2, $DB->count_records_select('tool_speedup_route', 'routehash <> ?', [aggregator::SITE_HASH]));
        (new \tool_speedup\task\cleanup())->execute();
        $this->assertSame(1, $DB->count_records_select('tool_speedup_route', 'routehash <> ?', [aggregator::SITE_HASH]));
    }

    /**
     * Every record also counts towards one site-wide row per hour, which the totals read.
     */
    public function test_site_rows(): void {
        global $DB;
        $this->resetAfterTest();
        $aggregator = new aggregator();
        $aggregator->add($this->record());
        $aggregator->add($this->record(['r' => '/my/', 'w' => 750.0]));
        $aggregator->flush();
        $site = $DB->get_record('tool_speedup_route', ['routehash' => aggregator::SITE_HASH]);
        $this->assertEquals(2, $site->requests);
        $this->assertEquals(1000, $site->wallsum);
        $totals = \tool_speedup\local\stats::totals(time() - DAYSECS);
        $this->assertEquals(2, $totals->requests);
        $this->assertEquals(2, $totals->routes);
    }

    /**
     * Page rows older than two days are merged into one row per page and day; site rows stay hourly.
     */
    public function test_rollup_days(): void {
        global $DB;
        $this->resetAfterTest();
        $day = time() - 4 * DAYSECS;
        $day -= $day % DAYSECS;
        $aggregator = new aggregator();
        $aggregator->add($this->record(['t' => $day + 3 * HOURSECS]));
        $aggregator->add($this->record(['t' => $day + 9 * HOURSECS, 'w' => 750.0]));
        $aggregator->flush();
        (new \tool_speedup\task\cleanup())->rollup_days();
        $rows = $DB->get_records_select('tool_speedup_route', 'routehash = ?', [sha1('/course/view.php')]);
        $this->assertCount(1, $rows);
        $row = reset($rows);
        $this->assertEquals($day, $row->period);
        $this->assertEquals(2, $row->requests);
        $this->assertEquals(1000, $row->wallsum);
        $this->assertSame(2, $DB->count_records('tool_speedup_route', ['routehash' => aggregator::SITE_HASH]));
    }

    /**
     * Start fresh removes all measurements, findings and the unprocessed buffer, and keeps settings.
     */
    public function test_reset(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('slowms', 1500, 'tool_speedup');
        $aggregator = new aggregator();
        $aggregator->add($this->record());
        $aggregator->flush();
        buffer::append($this->record());
        \tool_speedup\local\reset::all();
        $this->assertSame(0, $DB->count_records('tool_speedup_route'));
        $this->assertSame([], glob(buffer::dir() . '/*.jsonl') ?: []);
        $this->assertEquals(1500, get_config('tool_speedup', 'slowms'));
        $this->assertNotEmpty(get_config('tool_speedup', 'resettime'));
    }
}
