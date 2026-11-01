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
 * Converts absolute code paths into paths relative to the Moodle code.
 *
 * Paths inside the web root become "mod/forum/lib.php". From Moodle 5.1 some code (for example the
 * Composer vendor folder) lives one level above the web root; those paths are prefixed with "^".
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class paths {
    /** @var array|null Cached prefixes: [webroot, parent]. */
    protected static $prefixes = null;

    /**
     * Make a path relative to the Moodle code base.
     *
     * @param string $path Absolute path.
     * @return string Relative path, "^" prefixed path for code above the web root, or "?" for anything else.
     */
    public static function relative(string $path): string {
        if ($path === '') {
            return '';
        }
        if (self::$prefixes === null) {
            global $CFG;
            $root = rtrim(str_replace('\\', '/', $CFG->dirroot), '/') . '/';
            $parent = rtrim(str_replace('\\', '/', dirname($CFG->dirroot)), '/') . '/';
            self::$prefixes = [$root, $parent];
        }
        $path = str_replace('\\', '/', $path);
        [$root, $parent] = self::$prefixes;
        if (strpos($path, $root) === 0) {
            return substr($path, strlen($root));
        }
        if (strpos($path, $parent) === 0) {
            return '^' . substr($path, strlen($parent));
        }
        return '?';
    }

    /**
     * Forget cached prefixes (used by unit tests).
     *
     * @return void
     */
    public static function reset(): void {
        self::$prefixes = null;
    }
}
