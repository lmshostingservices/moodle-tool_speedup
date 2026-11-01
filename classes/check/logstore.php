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
 * Checks the size and retention of the standard log table, a common cause of slow pages and reports.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class logstore extends check {
    /** @var int Rows above which a log with no retention limit is flagged. */
    public const LARGE_ROWS = 20000000;

    /**
     * Check name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('check_logstore', 'tool_speedup');
    }

    /**
     * Link to the standard log settings.
     *
     * @return \action_link|null
     */
    public function get_action_link(): ?\action_link {
        return new \action_link(
            new \moodle_url('/admin/settings.php', ['section' => 'logsettingstandard']),
            get_string('pluginname', 'logstore_standard')
        );
    }

    /**
     * Result.
     *
     * @return result
     */
    public function get_result(): result {
        $rows = self::estimate_rows('logstore_standard_log');
        $lifetime = (int) get_config('logstore_standard', 'loglifetime');
        $a = ['rows' => $rows === null ? '?' : number_format($rows), 'days' => $lifetime];
        if ($rows !== null && $rows >= self::LARGE_ROWS && $lifetime === 0) {
            return new result(
                result::WARNING,
                get_string('check_logstore_large', 'tool_speedup', $a),
                get_string('check_logstore_details', 'tool_speedup')
            );
        }
        if ($lifetime === 0) {
            return new result(
                result::INFO,
                get_string('check_logstore_forever', 'tool_speedup', $a),
                get_string('check_logstore_details', 'tool_speedup')
            );
        }
        return new result(result::OK, get_string('check_logstore_ok', 'tool_speedup', $a));
    }

    /**
     * Estimated row count from database statistics, without scanning the table.
     *
     * @param string $table Table name without prefix.
     * @return int|null Null when no estimate is available.
     */
    public static function estimate_rows(string $table): ?int {
        global $DB;
        $name = $DB->get_prefix() . $table;
        try {
            switch ($DB->get_dbfamily()) {
                case 'postgres':
                    $value = $DB->get_field_sql(
                        'SELECT c.reltuples FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                          WHERE c.relname = ? AND c.relkind = ? AND n.nspname = current_schema()',
                        [$name, 'r']
                    );
                    break;
                case 'mysql':
                    $sql = 'SELECT table_rows FROM information_schema.tables
                        WHERE table_schema = DATABASE() AND table_name = ?';
                    $value = $DB->get_field_sql($sql, [$name]);
                    break;
                default:
                    return null;
            }
        } catch (\dml_exception $e) {
            return null;
        }
        return ($value === false || $value === null) ? null : max(0, (int) $value);
    }
}
