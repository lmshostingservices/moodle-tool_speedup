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
 * Checks where sessions are stored and whether locking can be a bottleneck.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sessions extends check {
    /**
     * Check name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('check_sessions', 'tool_speedup');
    }

    /**
     * Result.
     *
     * @return result
     */
    public function get_result(): result {
        global $CFG;
        $handler = environment::session_handler();
        if ($handler === 'core\session\file') {
            $path = !empty($CFG->session_file_save_path) ? $CFG->session_file_save_path : $CFG->dataroot . '/sessions';
            $fs = environment::filesystem(is_dir($path) ? $path : $CFG->dataroot);
            if (environment::is_network_fs($fs)) {
                return new result(
                    result::WARNING,
                    get_string('check_sessions_filenetwork', 'tool_speedup', $fs),
                    get_string('check_sessions_details', 'tool_speedup')
                );
            }
            return new result(
                result::INFO,
                get_string('check_sessions_file', 'tool_speedup'),
                get_string('check_sessions_details', 'tool_speedup')
            );
        }
        return new result(result::OK, get_string('check_sessions_ok', 'tool_speedup', $handler));
    }
}
