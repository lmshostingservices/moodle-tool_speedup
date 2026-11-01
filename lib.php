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

/**
 * Library callbacks for Speed Up.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Start measuring the request as soon as Moodle's configuration is loaded.
 *
 * Used by Moodle 4.4. From Moodle 4.5 the \core\hook\after_config hook is used instead
 * (see db/hooks.php) and Moodle skips this function automatically.
 *
 * @return void
 */
function tool_speedup_after_config() {
    \tool_speedup\hook_callbacks::after_config();
}

/**
 * Add Speed Up's checks to Site administration > Reports > Performance overview.
 *
 * @return \core\check\check[]
 */
function tool_speedup_performance_checks(): array {
    return [
        new \tool_speedup\check\recorder(),
        new \tool_speedup\check\opcache(),
        new \tool_speedup\check\cachestores(),
        new \tool_speedup\check\sessions(),
        new \tool_speedup\check\productionsettings(),
        new \tool_speedup\check\logstore(),
    ];
}

/**
 * Add Speed Up's software support check to Site administration > Reports > Security checks.
 *
 * @return \core\check\check[]
 */
function tool_speedup_security_checks(): array {
    return [new \tool_speedup\check\software()];
}
