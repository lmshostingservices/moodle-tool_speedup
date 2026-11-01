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

namespace tool_speedup\local;

/**
 * Starts Speed Up's measurements again from nothing, for example after fixing problems or removing plugins.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reset {
    /** @var string[] Tables holding measurements and findings. Settings and security data are kept. */
    public const TABLES = ['tool_speedup_route', 'tool_speedup_comp', 'tool_speedup_comproute', 'tool_speedup_sample',
        'tool_speedup_profile', 'tool_speedup_finding', 'tool_speedup_qcrun'];

    /**
     * Delete all measurements, findings and Quick Check results, and the unprocessed buffer.
     *
     * @return void
     */
    public static function all(): void {
        global $DB;
        foreach (self::TABLES as $table) {
            $DB->delete_records($table);
        }
        foreach (glob(buffer::dir() . '/*.jsonl') ?: [] as $file) {
            @unlink($file);
        }
        foreach (['planhidden', 'droppedbytes', 'pauseduntil', 'lastanalysis'] as $name) {
            unset_config($name, 'tool_speedup');
        }
        set_config('resettime', time(), 'tool_speedup');
        set_config('lastprocess', time(), 'tool_speedup');
    }

    /**
     * After plugins are installed or removed, analyse again so findings about removed plugins disappear at once.
     *
     * Called from Speed Up's own admin pages only.
     *
     * @return void
     */
    public static function refresh_after_plugin_changes(): void {
        global $CFG;
        $hash = (string) ($CFG->allversionshash ?? '');
        if ($hash === '' || $hash === (string) get_config('tool_speedup', 'pluginshash')) {
            return;
        }
        set_config('pluginshash', $hash, 'tool_speedup');
        (new analyser())->run(0);
    }
}
