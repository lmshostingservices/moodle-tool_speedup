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

/**
 * Checks for development settings that slow down a production site and are not covered by core checks.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class productionsettings extends check {
    /**
     * Check name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('check_production', 'tool_speedup');
    }

    /**
     * Link to the development settings.
     *
     * @return \action_link|null
     */
    public function get_action_link(): ?\action_link {
        return new \action_link(
            new \moodle_url('/admin/category.php', ['category' => 'development']),
            get_string('development', 'admin')
        );
    }

    /**
     * Result.
     *
     * @return result
     */
    public function get_result(): result {
        global $CFG;
        $problems = [];
        if (empty($CFG->cachetemplates)) {
            $problems[] = get_string('check_production_cachetemplates', 'tool_speedup');
        }
        if (empty($CFG->langstringcache)) {
            $problems[] = get_string('check_production_langstringcache', 'tool_speedup');
        }
        if (!empty($CFG->perfdebug) && $CFG->perfdebug > 7) {
            $problems[] = get_string('check_production_perfdebug', 'tool_speedup');
        }
        if (!empty($CFG->debugsqltrace)) {
            $problems[] = get_string('check_production_debugsqltrace', 'tool_speedup');
        }
        if (!empty($CFG->dboptions['logall'])) {
            $problems[] = get_string('check_production_logall', 'tool_speedup');
        }
        if (!empty($CFG->profilingenabled) && !empty($CFG->profilingautofrequency)) {
            $problems[] = get_string('check_production_autoprofiling', 'tool_speedup');
        }
        if (!empty($CFG->debugpageinfo)) {
            $problems[] = get_string('check_production_debugpageinfo', 'tool_speedup');
        }
        if ($problems) {
            return new result(
                result::WARNING,
                get_string('check_production_problems', 'tool_speedup', count($problems)),
                \html_writer::alist($problems)
            );
        }
        return new result(result::OK, get_string('check_production_ok', 'tool_speedup'));
    }
}
