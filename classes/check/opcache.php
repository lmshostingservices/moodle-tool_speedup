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

namespace tool_speedup\check;

use core\check\check;
use core\check\result;
use tool_speedup\local\environment;

/**
 * Checks the health of OPcache for the web server's PHP.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class opcache extends check {
    /**
     * Check name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('check_opcache', 'tool_speedup');
    }

    /**
     * Link to Speed Up.
     *
     * @return \action_link|null
     */
    public function get_action_link(): ?\action_link {
        return new \action_link(
            new \moodle_url('/admin/tool/speedup/index.php', ['view' => 'quickcheck']),
            get_string('pluginname', 'tool_speedup')
        );
    }

    /**
     * Result.
     *
     * @return result
     */
    public function get_result(): result {
        if (PHP_SAPI === 'cli') {
            return new result(result::UNKNOWN, get_string('check_opcache_cli', 'tool_speedup'));
        }
        $status = environment::opcache();
        if ($status === null || empty($status['enabled'])) {
            return new result(
                result::CRITICAL,
                get_string('check_opcache_disabled', 'tool_speedup'),
                get_string('check_opcache_disabled_details', 'tool_speedup')
            );
        }
        $problems = [];
        if (!empty($status['full']) || $status['oomrestarts'] > 0) {
            $problems[] = get_string('check_opcache_full', 'tool_speedup', $status);
        }
        if ($status['maxkeys'] > 0 && $status['keys'] >= 0.9 * $status['maxkeys']) {
            $problems[] = get_string('check_opcache_keys', 'tool_speedup', $status);
        }
        if ($status['stringsused'] !== null && $status['stringsused'] >= 95) {
            $problems[] = get_string('check_opcache_strings', 'tool_speedup', $status);
        }
        $notes = [];
        if ($status['hitrate'] !== null && $status['hitrate'] < 99 && $status['scripts'] > 1000) {
            $notes[] = get_string('check_opcache_hitrate', 'tool_speedup', $status);
        }
        if (!empty($status['jit'])) {
            $notes[] = get_string('check_opcache_jit', 'tool_speedup');
        }
        if (empty($status['validatetimestamps'])) {
            $notes[] = get_string('check_opcache_timestamps', 'tool_speedup');
        }
        $details = \html_writer::alist(array_merge($problems, $notes));
        if ($problems) {
            return new result(result::WARNING, get_string('check_opcache_problems', 'tool_speedup', count($problems)), $details);
        }
        return new result(result::OK, get_string('check_opcache_ok', 'tool_speedup', $status), $notes ? $details : '');
    }
}
