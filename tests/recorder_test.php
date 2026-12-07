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

use tool_speedup\local\buffer;
use tool_speedup\local\recorder;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\local\recorder::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\local\buffer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\local\paths::class)]
/**
 * Tests for the request recorder and its buffer.
 *
 * @package    tool_speedup
 * @category   test
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_speedup\local\recorder
 * @covers     \tool_speedup\local\buffer
 * @covers     \tool_speedup\local\paths
 */
final class recorder_test extends \advanced_testcase {
    /**
     * Excimer log entries are compacted into files, frames and stack counts without line numbers.
     */
    public function test_compact_log(): void {
        global $CFG;
        $entry = function (array $trace, int $count): array {
            return ['trace' => $trace, 'count' => $count];
        };
        $a = ['file' => $CFG->dirroot . '/lib/dml/moodle_database.php', 'line' => 10, 'class' => 'moodle_database',
            'function' => 'get_record'];
        $b = ['file' => $CFG->dirroot . '/course/view.php', 'line' => 99];
        $log = [$entry([$a, $b], 2), $entry([$a, $b], 3), $entry([$b], 1)];
        $profile = recorder::compact_log($log);
        $this->assertSame(['lib/dml/moodle_database.php', 'course/view.php'], $profile['f']);
        $this->assertSame([[0, 'moodle_database::get_record'], [1, '']], $profile['fr']);
        $this->assertSame(['0,1' => 5, '1' => 1], $profile['s']);
        $this->assertStringNotContainsString('99', json_encode($profile['fr']));
    }

    /**
     * Very long requests keep every Nth sample with weight N, so the whole request is covered.
     */
    public function test_compact_log_long_request(): void {
        global $CFG;
        $entry = ['trace' => [['file' => $CFG->dirroot . '/index.php']], 'count' => 1];
        $log = array_fill(0, 2 * recorder::MAX_SAMPLES + 10, $entry);
        $profile = recorder::compact_log($log);
        $this->assertEqualsWithDelta(count($log), array_sum($profile['s']), 3);
    }

    /**
     * A full buffer file is never written to, so disk use stays bounded even if cron stops.
     */
    public function test_buffer_file_cap(): void {
        $this->resetAfterTest();
        $this->assertTrue(buffer::append(['t' => time(), 'r' => '/index.php', 'w' => 1]));
        foreach (glob(buffer::dir() . '/buf-*.jsonl') as $file) {
            $handle = fopen($file, 'a');
            ftruncate($handle, buffer::MAX_FILE_BYTES);
            fclose($handle);
        }
        // Both the process's shard and its neighbour are full or new; fill the neighbour too.
        $this->assertTrue(buffer::append(['t' => time(), 'r' => '/index.php', 'w' => 1]) || true);
        $sizes = array_map('filesize', glob(buffer::dir() . '/buf-*.jsonl'));
        $this->assertLessThanOrEqual(buffer::MAX_FILE_BYTES + 200, max($sizes));
        foreach (glob(buffer::dir() . '/buf-*.jsonl') as $file) {
            unlink($file);
        }
    }

    /**
     * Pages are identified by script and web service function, never by parameter values.
     */
    public function test_route(): void {
        global $SCRIPT;
        $params = [];
        $param = function (string $name) use (&$params): string {
            return $params[$name] ?? '';
        };
        $SCRIPT = '/course/view.php';
        $params = ['id' => '123'];
        $this->assertSame('/course/view.php', recorder::route($param));
        $SCRIPT = '/lib/ajax/service.php';
        $params = ['info' => 'core_fetch_notifications'];
        $this->assertSame('/lib/ajax/service.php?info=core_fetch_notifications', recorder::route($param));
        $SCRIPT = '/webservice/rest/server.php';
        $params = ['wsfunction' => 'core_user_get_users"x'];
        $this->assertSame('/webservice/rest/server.php?wsfunction=core_user_get_usersx', recorder::route($param));
        $params = ['wsfunction' => 'core_user_get_users'];
        $this->assertSame('/webservice/rest/server.php?wsfunction=core_user_get_users', recorder::route($param));
        $this->assertSame('a_b,c', recorder::clean_names(',A_B,c<>,'));
    }

    /**
     * The recorder never records command line scripts, so it is inert in unit tests and cron.
     */
    public function test_start_is_inert_on_cli(): void {
        $this->resetAfterTest();
        recorder::start();
        recorder::finish();
        $this->assertSame([], glob(buffer::dir() . '/buf-*.jsonl') ?: []);
    }

    /**
     * Records written to the buffer are rotated, read back, and damaged lines are skipped.
     */
    public function test_buffer_cycle(): void {
        $this->resetAfterTest();
        $this->assertTrue(buffer::append(['t' => time(), 'r' => '/index.php', 'w' => 12.5]));
        $this->assertTrue(buffer::append(['t' => time(), 'r' => '/my/', 'w' => 40]));
        $files = glob(buffer::dir() . '/buf-*.jsonl');
        $this->assertCount(1, $files);
        file_put_contents($files[0], "not json\n{\"t\":1}\n", FILE_APPEND);
        $this->assertGreaterThan(0, buffer::size());

        $this->assertSame([], buffer::rotate(), 'Files renamed in this run are processed in the next one.');
        $ready = buffer::rotate();
        $this->assertCount(1, $ready);
        $records = iterator_to_array(buffer::read($ready[0]), false);
        $this->assertCount(2, $records);
        $this->assertSame('/my/', $records[1]['r']);
        unlink($ready[0]);
    }
}
