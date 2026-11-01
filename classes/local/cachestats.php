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
 * Read-only view of the Moodle Universal Cache configuration, compatible with Moodle 4.4 to 5.x.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cachestats {
    /** @var string[] Busy definitions that benefit most from a fast shared store. */
    public const KEY_DEFINITIONS = ['core/config', 'core/coursemodinfo', 'core/string', 'core/databasemeta',
        'core/plugin_functions', 'core/htmlpurifier', 'core/eventinvalidation', 'core/groupdata', 'core/navigation_cache',
        'core/coursecat', 'core/langmenu', 'core/roledefs'];

    /** @var string[] Store plugins that are local or shared in-memory stores, faster than files. */
    public const FAST_STORES = ['redis', 'memcached', 'apcu', 'mongodb'];

    /**
     * Cache configuration object.
     *
     * @return object
     */
    protected static function config() {
        if (class_exists('\core_cache\config')) {
            return \core_cache\config::instance();
        }
        return \cache_config::instance();
    }

    /**
     * Configured store instances.
     *
     * @return array name => settings including 'plugin'.
     */
    public static function stores(): array {
        return self::config()->get_all_stores();
    }

    /**
     * Default store for each cache mode.
     *
     * @return array mode => store name.
     */
    public static function mode_mappings(): array {
        $result = [];
        foreach (self::config()->get_mode_mappings() as $mapping) {
            if (!isset($result[(int) $mapping['mode']])) {
                $result[(int) $mapping['mode']] = $mapping['store'];
            }
        }
        return $result;
    }

    /**
     * Stores explicitly mapped to each definition.
     *
     * @return array definition id => store names.
     */
    public static function definition_mappings(): array {
        $result = [];
        foreach (self::config()->get_definition_mappings() as $mapping) {
            $result[$mapping['definition']][] = $mapping['store'];
        }
        return $result;
    }

    /**
     * Known definitions and their mode.
     *
     * @return array definition id => mode.
     */
    public static function definitions(): array {
        $result = [];
        foreach (self::config()->get_definitions() as $id => $definition) {
            $result[$id] = (int) ($definition['mode'] ?? 1);
        }
        return $result;
    }

    /**
     * Plugin type of the store a definition actually uses.
     *
     * @param string $definition Definition id.
     * @return string|null
     */
    public static function store_for(string $definition): ?string {
        $stores = self::stores();
        $explicit = self::definition_mappings();
        $modes = self::mode_mappings();
        $definitions = self::definitions();
        if (!isset($definitions[$definition])) {
            return null;
        }
        $name = $explicit[$definition][0] ?? ($modes[$definitions[$definition]] ?? null);
        return $name !== null ? ($stores[$name]['plugin'] ?? null) : null;
    }

    /**
     * Configured store instances that use a fast plugin (Redis, Memcached, APCu).
     *
     * @return string[] Store names.
     */
    public static function fast_stores(): array {
        $result = [];
        foreach (self::stores() as $name => $store) {
            if (in_array($store['plugin'] ?? '', self::FAST_STORES, true)) {
                $result[] = $name;
            }
        }
        return $result;
    }
}
