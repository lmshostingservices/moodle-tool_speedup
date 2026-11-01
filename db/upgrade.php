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
 * Upgrade steps for Speed Up.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrade Speed Up.
 *
 * @param int $oldversion Version before the upgrade.
 * @return bool
 */
function xmldb_tool_speedup_upgrade($oldversion) {
    global $DB;

    if ($oldversion < 2026110101) {
        // Build the site-wide hourly rows (used for totals and trends) from statistics recorded before they existed.
        $site = \tool_speedup\local\aggregator::SITE_HASH;
        if (!$DB->record_exists('tool_speedup_route', ['routehash' => $site])) {
            $sums = \tool_speedup\local\stats::ROUTE_SUMS;
            $rows = [];
            $rs = $DB->get_recordset('tool_speedup_route', null, 'period');
            foreach ($rs as $row) {
                $p = (int) $row->period;
                if (!isset($rows[$p])) {
                    $rows[$p] = (object) ['period' => $p, 'routehash' => $site, 'route' => '_site', 'usergroup' => 'site',
                        'wallmax' => 0, 'memmax' => 0, 'hist' => \tool_speedup\local\histogram::empty()];
                    foreach ($sums as $field) {
                        $rows[$p]->$field = 0;
                    }
                }
                foreach ($sums as $field) {
                    $rows[$p]->$field += (int) $row->$field;
                }
                $rows[$p]->wallmax = max($rows[$p]->wallmax, (int) $row->wallmax);
                $rows[$p]->memmax = max($rows[$p]->memmax, (int) $row->memmax);
                $rows[$p]->hist = \tool_speedup\local\histogram::merge(
                    $rows[$p]->hist,
                    \tool_speedup\local\histogram::parse((string) $row->hist)
                );
            }
            $rs->close();
            foreach ($rows as $row) {
                $row->hist = \tool_speedup\local\histogram::format($row->hist);
            }
            $DB->insert_records('tool_speedup_route', array_values($rows));
        }
        upgrade_plugin_savepoint(true, 2026110101, 'tool', 'speedup');
    }

    return true;
}
