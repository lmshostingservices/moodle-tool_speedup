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

use tool_speedup\local\security;
use tool_speedup\local\settings;

/**
 * Downloads public PHP release and end-of-life data once a day.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class security_check extends \core\task\scheduled_task {
    /**
     * Task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_securitycheck', 'tool_speedup');
    }

    /**
     * Run the task.
     *
     * @return void
     */
    public function execute(): void {
        if (empty(settings::get('securitycheck'))) {
            mtrace(get_string('task_securitycheck_off', 'tool_speedup'));
            return;
        }
        $data = security::fetch();
        foreach ($data['errors'] as $error) {
            mtrace($error);
        }
        mtrace(get_string('task_securitycheck_done', 'tool_speedup', count($data['php']) + count($data['eol'])));
    }
}
