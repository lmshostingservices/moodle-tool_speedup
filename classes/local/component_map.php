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
 * Maps a code file to the Moodle component (plugin or core subsystem) that owns it.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class component_map {
    /** @var int Deepest plugin directory nesting (for example mod/assign/submission/file). */
    protected const MAX_SEGMENTS = 5;

    /** @var array Relative directory => component. */
    protected $dirs = [];

    /** @var array Relative file => component, cached lookups. */
    protected $cache = [];

    /**
     * Build the map from the installed plugins and core subsystems.
     *
     * @param array|null $dirs Optional relative directory => component map (used by unit tests).
     */
    public function __construct(?array $dirs = null) {
        if ($dirs !== null) {
            $this->dirs = $dirs;
            return;
        }
        foreach (\core_component::get_plugin_types() as $type => $unused) {
            foreach (\core_component::get_plugin_list($type) as $name => $dir) {
                $relative = paths::relative((string) $dir);
                if ($relative !== '' && $relative !== '?') {
                    $this->dirs[rtrim($relative, '/')] = $type . '_' . $name;
                }
            }
        }
        foreach (\core_component::get_core_subsystems() as $name => $dir) {
            if (empty($dir)) {
                continue;
            }
            $relative = paths::relative((string) $dir);
            if ($relative !== '' && $relative !== '?' && !isset($this->dirs[rtrim($relative, '/')])) {
                $this->dirs[rtrim($relative, '/')] = 'core_' . $name;
            }
        }
    }

    /**
     * Component owning a relative file path.
     *
     * @param string $file Relative path as produced by {@see paths::relative()}.
     * @return string Component name, or "core" for code that belongs to no plugin.
     */
    public function component(string $file): string {
        if (isset($this->cache[$file])) {
            return $this->cache[$file];
        }
        $component = 'core';
        if ($file !== '' && $file[0] !== '^' && $file[0] !== '?') {
            $segments = explode('/', $file);
            $max = min(self::MAX_SEGMENTS, count($segments) - 1);
            for ($length = $max; $length >= 1; $length--) {
                $prefix = implode('/', array_slice($segments, 0, $length));
                if (isset($this->dirs[$prefix])) {
                    $component = $this->dirs[$prefix];
                    break;
                }
            }
        }
        $this->cache[$file] = $component;
        return $component;
    }

    /**
     * Whether a component is part of Moodle core rather than a plugin.
     *
     * @param string $component Component name.
     * @return bool
     */
    public static function is_core(string $component): bool {
        return $component === 'core' || strpos($component, 'core_') === 0;
    }

    /** @var string[] Components treated as installed add-ons (used by unit tests, which cannot install plugins). */
    public static $assumeinstalled = [];

    /**
     * Whether a component is still installed. Statistics for plugins that have been removed are hidden.
     *
     * @param string $component Component name.
     * @return bool
     */
    public static function is_installed(string $component): bool {
        if ($component === '_total' || self::is_core($component) || in_array($component, self::$assumeinstalled, true)) {
            return true;
        }
        return \core_component::get_component_directory($component) !== null
            && \core_plugin_manager::instance()->get_plugin_info($component) !== null;
    }

    /**
     * Whether a task class can still run (its plugin is installed and the class exists).
     *
     * @param string $classname Task class name.
     * @return bool
     */
    public static function task_exists(string $classname): bool {
        try {
            return class_exists($classname);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Whether a component is infrastructure that works on behalf of its caller.
     *
     * Cache stores, cache locks and log stores only do what the calling code asks, so their time is
     * charged to the caller (with the resource type recorded), never to the store itself.
     *
     * @param string $component Component name.
     * @return bool
     */
    public static function is_transparent(string $component): bool {
        return strpos($component, 'cachestore_') === 0 || strpos($component, 'cachelock_') === 0
            || strpos($component, 'logstore_') === 0;
    }
}
