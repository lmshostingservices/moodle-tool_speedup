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
use tool_speedup\local\cachestats;
use tool_speedup\local\environment;

/**
 * Checks whether busy caches use the fastest store available.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cachestores extends check {
    /**
     * Check name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('check_cachestores', 'tool_speedup');
    }

    /**
     * Link to cache administration.
     *
     * @return \action_link|null
     */
    public function get_action_link(): ?\action_link {
        return new \action_link(new \moodle_url('/cache/admin.php'), get_string('cacheconfig', 'cache'));
    }

    /**
     * Result.
     *
     * @return result
     */
    public function get_result(): result {
        global $CFG;
        $details = [];
        $cachefs = environment::filesystem($CFG->cachedir);
        $localfs = environment::filesystem($CFG->localcachedir);
        if (environment::is_network_fs($localfs)) {
            $details[] = get_string('check_cachestores_localnetwork', 'tool_speedup', $localfs);
        }

        $fast = cachestats::fast_stores();
        $onfile = [];
        foreach (cachestats::KEY_DEFINITIONS as $definition) {
            if (cachestats::store_for($definition) === 'file') {
                $onfile[] = $definition;
            }
        }
        if ($fast && $onfile) {
            $details[] = get_string(
                'check_cachestores_unused',
                'tool_speedup',
                ['stores' => implode(', ', $fast), 'definitions' => implode(', ', $onfile)]
            );
            return new result(
                result::WARNING,
                get_string('check_cachestores_unused_summary', 'tool_speedup', count($onfile)),
                \html_writer::alist($details)
            );
        }
        if ($details) {
            return new result(
                result::WARNING,
                get_string('check_cachestores_network_summary', 'tool_speedup'),
                \html_writer::alist($details)
            );
        }
        if (!$fast && environment::is_network_fs($cachefs)) {
            return new result(result::INFO, get_string('check_cachestores_filenetwork', 'tool_speedup', $cachefs));
        }
        return new result(result::OK, get_string('check_cachestores_ok', 'tool_speedup', environment::application_store()));
    }
}
