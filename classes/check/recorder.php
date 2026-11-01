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
use tool_speedup\local\settings;

/**
 * Reports whether Speed Up itself is collecting and processing data.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recorder extends check {
    /** @var int Seconds after which unprocessed data means scheduled tasks are not running. */
    public const STALE = 1800;

    /**
     * Check name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('check_recorder', 'tool_speedup');
    }

    /**
     * Link to the dashboard.
     *
     * @return \action_link|null
     */
    public function get_action_link(): ?\action_link {
        return new \action_link(new \moodle_url('/admin/tool/speedup/index.php'), get_string('pluginname', 'tool_speedup'));
    }

    /**
     * Result.
     *
     * @return result
     */
    public function get_result(): result {
        if (empty(settings::get('enabled'))) {
            return new result(result::INFO, get_string('check_recorder_disabled', 'tool_speedup'));
        }
        if ((int) get_config('tool_speedup', 'pauseduntil') > time()) {
            return new result(result::WARNING, get_string('check_recorder_paused', 'tool_speedup'));
        }
        $last = (int) get_config('tool_speedup', 'lastprocess');
        if ($last && $last < time() - self::STALE) {
            return new result(result::WARNING, get_string('check_recorder_stale', 'tool_speedup', userdate($last)));
        }
        if (!class_exists('\ExcimerProfiler', false)) {
            return new result(
                result::INFO,
                get_string('check_recorder_noexcimer', 'tool_speedup'),
                get_string('check_recorder_noexcimer_details', 'tool_speedup')
            );
        }
        return new result(result::OK, get_string('check_recorder_ok', 'tool_speedup'));
    }
}
