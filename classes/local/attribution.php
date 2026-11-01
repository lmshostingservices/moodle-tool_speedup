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
 * Turns sampled call stacks into time per component.
 *
 * For every sample the owning component is the plugin closest to the running code: when a block
 * calls a core database function, the database time is charged to the block that asked for it.
 * Samples with no plugin in the stack are charged to core. "Inclusive" time counts every
 * component that appears anywhere in the stack, which shows plugins that trigger work in others.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class attribution {
    /** @var string[] Resource types time can be split into. */
    public const RESOURCES = ['db', 'http', 'cache', 'file', 'sess', 'cpu'];

    /** @var component_map Component lookups. */
    protected $map;

    /**
     * Constructor.
     *
     * @param component_map $map Component lookups.
     */
    public function __construct(component_map $map) {
        $this->map = $map;
    }

    /**
     * Attribute one compacted profile.
     *
     * @param array $profile Profile as produced by {@see recorder::compact_log()}.
     * @return array component => [own, incl, db, http, cache, file, sess, cpu, entries => [label => ms]],
     *               plus '_total' => total sampled ms.
     */
    public function attribute(array $profile): array {
        $period = (float) ($profile['pd'] ?? 10);
        $files = $profile['f'] ?? [];
        $frames = $profile['fr'] ?? [];
        $result = [];
        $total = 0.0;

        foreach (($profile['s'] ?? []) as $stack => $count) {
            $ms = $period * (int) $count;
            if ($ms <= 0) {
                continue;
            }
            $total += $ms;
            $chain = [];
            foreach (explode(',', (string) $stack) as $id) {
                if (!isset($frames[(int) $id])) {
                    continue;
                }
                [$fileid, $function] = $frames[(int) $id];
                $file = (string) ($files[$fileid] ?? '');
                $chain[] = [$file, (string) $function, $this->map->component($file)];
            }
            if (!$chain) {
                continue;
            }

            $owner = 'core';
            foreach ($chain as $frame) {
                if (!component_map::is_core($frame[2]) && !component_map::is_transparent($frame[2])) {
                    $owner = $frame[2];
                    break;
                }
            }
            $resource = self::classify($chain[0][0], $chain[0][1]);
            $this->add($result, $owner, 'own', $ms);
            $this->add($result, $owner, $resource, $ms);

            $seen = [];
            foreach ($chain as $frame) {
                if (!isset($seen[$frame[2]])) {
                    $seen[$frame[2]] = true;
                    $this->add($result, $frame[2], 'incl', $ms);
                }
            }

            if ($owner !== 'core') {
                $label = self::entry_label($chain, $owner);
                $result[$owner]['entries'][$label] = ($result[$owner]['entries'][$label] ?? 0) + $ms;
            }
        }
        $result['_total'] = $total;
        return $result;
    }

    /**
     * Decide what kind of work the innermost frame was doing.
     *
     * @param string $file Relative file of the innermost frame.
     * @param string $function Function of the innermost frame.
     * @return string One of {@see self::RESOURCES}.
     */
    public static function classify(string $file, string $function): string {
        if (strpos($file, 'lib/dml/') === 0) {
            return 'db';
        }
        if (
            strpos($function, 'curl::') === 0 || stripos($file, 'guzzlehttp/') !== false
                || strpos($file, 'lib/classes/http_client') === 0
        ) {
            return 'http';
        }
        if (
            strpos($file, 'cache/') === 0 || strpos($file, 'lib/classes/cache/') === 0
                || stripos($file, 'predis/') !== false
        ) {
            return 'cache';
        }
        if (strpos($file, 'lib/classes/session/') === 0) {
            return 'sess';
        }
        if (strpos($file, 'lib/filestorage/') === 0) {
            return 'file';
        }
        return 'cpu';
    }

    /**
     * Describe where execution entered the owning component, for example "core\hook\manager::dispatch → x".
     *
     * @param array $chain Frames from innermost to outermost: [file, function, component].
     * @param string $owner Owning component.
     * @return string
     */
    protected static function entry_label(array $chain, string $owner): string {
        $index = null;
        foreach ($chain as $position => $frame) {
            if ($frame[2] === $owner) {
                $index = $position;
            }
        }
        $entry = $chain[$index][1] !== '' ? $chain[$index][1] : $chain[$index][0];
        $caller = isset($chain[$index + 1]) ? ($chain[$index + 1][1] !== '' ? $chain[$index + 1][1] : $chain[$index + 1][0]) : '';
        $label = $caller !== '' ? $caller . ' → ' . $entry : $entry;
        return \core_text::substr($label, 0, 200);
    }

    /**
     * Add time to a component bucket.
     *
     * @param array $result Result being built.
     * @param string $component Component.
     * @param string $field Field name.
     * @param float $ms Milliseconds.
     * @return void
     */
    protected function add(array &$result, string $component, string $field, float $ms): void {
        if (!isset($result[$component])) {
            $result[$component] = ['own' => 0.0, 'incl' => 0.0, 'db' => 0.0, 'http' => 0.0, 'cache' => 0.0,
                'file' => 0.0, 'sess' => 0.0, 'cpu' => 0.0, 'entries' => []];
        }
        $result[$component][$field] += $ms;
    }
}
