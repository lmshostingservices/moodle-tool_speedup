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

namespace tool_speedup\task;

use tool_speedup\local\aggregator;
use tool_speedup\local\buffer;
use tool_speedup\local\settings;

/**
 * Moves buffered request measurements into the statistics tables.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class process_buffer extends \core\task\scheduled_task {
    /** @var int Most bytes of buffer processed in one run. */
    public const MAX_BYTES_PER_RUN = 67108864;

    /** @var int Records per database transaction. */
    public const MAX_RECORDS_PER_FLUSH = 50000;

    /** @var int How often the "last processed" time is saved (seconds). */
    public const LASTPROCESS_EVERY = 600;

    /** @var int How long recording pauses after the buffer overflows (seconds). */
    public const PAUSE_SECONDS = 900;

    /**
     * Task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_processbuffer', 'tool_speedup');
    }

    /**
     * Run the task.
     *
     * @return void
     */
    public function execute(): void {
        $this->protect_disk();
        $files = buffer::rotate();
        $aggregator = new aggregator();
        $processed = 0;
        $records = 0;

        // All ready files go into one aggregator and one database transaction, so the number of queries
        // depends on the number of distinct pages, not on the number of files or web servers.
        $done = [];
        foreach ($files as $file) {
            if ($processed > self::MAX_BYTES_PER_RUN) {
                break;
            }
            $size = (int) @filesize($file);
            foreach (buffer::read($file) as $record) {
                $aggregator->add($record);
                $records++;
            }
            $done[] = $file;
            $processed += $size;
            if ($aggregator->pending() >= self::MAX_RECORDS_PER_FLUSH) {
                $aggregator->flush();
                array_map(function ($f) {
                    @unlink($f);
                }, $done);
                $done = [];
            }
        }
        $aggregator->flush();
        // Files are deleted only after their data is committed, so a database error never loses or double counts data.
        array_map(function ($f) {
            @unlink($f);
        }, $done);

        // Written at most every ten minutes: every write clears Moodle's plugin settings cache on all servers.
        if ((int) get_config('tool_speedup', 'lastprocess') < time() - self::LASTPROCESS_EVERY) {
            set_config('lastprocess', time(), 'tool_speedup');
        }
        $this->update_cpu_count();
        mtrace(get_string('task_processed', 'tool_speedup', ['records' => $records, 'files' => count($files)]));
    }

    /**
     * Drop the oldest buffer files and pause recording if the buffer grows beyond its limit.
     *
     * This only happens if scheduled tasks stop running; it keeps disk use bounded.
     *
     * @return void
     */
    protected function protect_disk(): void {
        $limit = (int) settings::number('maxbuffermb', 10, 10000) * 1048576;
        $size = buffer::size();
        if ($size <= $limit) {
            return;
        }
        $files = glob(buffer::dir() . '/*.jsonl') ?: [];
        usort($files, function (string $a, string $b): int {
            return filemtime($a) <=> filemtime($b);
        });
        $dropped = 0;
        foreach ($files as $file) {
            if ($size <= $limit / 2) {
                break;
            }
            $bytes = (int) @filesize($file);
            if (@unlink($file)) {
                $size -= $bytes;
                $dropped += $bytes;
            }
        }
        set_config('droppedbytes', (int) get_config('tool_speedup', 'droppedbytes') + $dropped, 'tool_speedup');
        set_config('pauseduntil', time() + self::PAUSE_SECONDS, 'tool_speedup');
        mtrace(get_string('task_overflow', 'tool_speedup', display_size($dropped)));
    }

    /**
     * Remember how many CPUs the server has, used to judge when it is too busy to profile.
     *
     * @return void
     */
    protected function update_cpu_count(): void {
        $count = 0;
        if (is_readable('/proc/cpuinfo')) {
            $count = preg_match_all('~^processor\s*:~m', (string) @file_get_contents('/proc/cpuinfo'));
        }
        // In containers, a CPU quota (cgroup v2 cpu.max, for example "200000 100000" for two CPUs) is the real limit.
        if (is_readable('/sys/fs/cgroup/cpu.max')) {
            $parts = preg_split('~\s+~', trim((string) @file_get_contents('/sys/fs/cgroup/cpu.max')));
            if (count($parts) === 2 && ctype_digit($parts[0]) && (int) $parts[1] > 0) {
                $quota = (int) max(1, ceil((int) $parts[0] / (int) $parts[1]));
                $count = $count > 0 ? min($count, $quota) : $quota;
            }
        }
        if ($count > 0 && (int) get_config('tool_speedup', 'cpucount') !== $count) {
            set_config('cpucount', $count, 'tool_speedup');
        }
    }
}
