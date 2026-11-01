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
use tool_speedup\local\security;
use tool_speedup\local\settings;

/**
 * Reports PHP security releases the site is missing and software past its end of life.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class software extends check {
    /**
     * Check name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('check_software', 'tool_speedup');
    }

    /**
     * Link to the Speed Up security page.
     *
     * @return \action_link|null
     */
    public function get_action_link(): ?\action_link {
        return new \action_link(
            new \moodle_url('/admin/tool/speedup/index.php', ['view' => 'security']),
            get_string('pluginname', 'tool_speedup')
        );
    }

    /**
     * Result.
     *
     * @return result
     */
    public function get_result(): result {
        if (empty(settings::get('securitycheck'))) {
            return new result(result::NA, get_string('check_software_off', 'tool_speedup'));
        }
        if (security::stale()) {
            return new result(result::UNKNOWN, get_string('check_software_nodata', 'tool_speedup'));
        }
        $problems = [];
        $unknown = [];
        $status = result::OK;
        foreach (security::evaluate() as $item) {
            $a = (object) ['name' => $item['name'], 'version' => $item['version'], 'eol' => $item['eol'] ?? '',
                'fixes' => implode(', ', $item['securityfixes'] ?? []), 'distro' => $item['distro'] ?? ''];
            if ($item['status'] === 'vulnerable') {
                $problems[] = get_string(
                    !empty($item['distro']) ? 'check_software_vulnerable_distro' : 'check_software_vulnerable',
                    'tool_speedup',
                    $a
                );
                $status = empty($item['distro']) ? result::CRITICAL : ($status === result::CRITICAL ? $status : result::WARNING);
            } else if ($item['status'] === 'eol') {
                $problems[] = get_string('check_software_eol', 'tool_speedup', $a);
                $status = result::CRITICAL;
            } else if ($item['status'] === 'unknown') {
                $unknown[] = get_string('check_software_unknownitem', 'tool_speedup', $a);
            } else if ($item['status'] === 'eolsoon') {
                $problems[] = get_string('check_software_eolsoon', 'tool_speedup', $a);
                if ($status === result::OK) {
                    $status = result::WARNING;
                }
            }
        }
        if (!$problems && $unknown) {
            return new result(
                result::UNKNOWN,
                get_string('check_software_unknown', 'tool_speedup', count($unknown)),
                \html_writer::alist($unknown)
            );
        }
        if (!$problems) {
            return new result(result::OK, get_string('check_software_ok', 'tool_speedup'));
        }
        $problems = array_merge($problems, $unknown);
        return new result(
            $status,
            get_string('check_software_problems', 'tool_speedup', count($problems)),
            \html_writer::alist($problems)
        );
    }
}
