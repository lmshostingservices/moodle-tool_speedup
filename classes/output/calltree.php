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

namespace tool_speedup\output;

use tool_speedup\local\component_map;

/**
 * Builds a top-down call tree from a sampled profile.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class calltree {
    /** @var float Nodes below this share of the total are hidden. */
    public const MIN_SHARE = 0.01;

    /** @var int Deepest level shown. */
    public const MAX_DEPTH = 60;

    /**
     * Build the tree.
     *
     * @param array $profile Compacted profile.
     * @param component_map $map Component lookups.
     * @return array Root node: ['label', 'component', 'ms', 'self', 'children'].
     */
    public static function build(array $profile, component_map $map): array {
        $period = (float) ($profile['pd'] ?? 10);
        $files = $profile['f'] ?? [];
        $frames = $profile['fr'] ?? [];
        $root = ['label' => '', 'component' => '', 'ms' => 0.0, 'self' => 0.0, 'children' => []];
        foreach (($profile['s'] ?? []) as $stack => $count) {
            $ms = $period * (int) $count;
            $ids = array_reverse(explode(',', (string) $stack));
            $root['ms'] += $ms;
            $node = &$root;
            foreach ($ids as $id) {
                if (!isset($frames[(int) $id])) {
                    continue;
                }
                [$fileid, $function] = $frames[(int) $id];
                $file = (string) ($files[$fileid] ?? '');
                $label = $function !== '' ? $function : $file;
                $key = $label . '|' . $file;
                if (!isset($node['children'][$key])) {
                    $node['children'][$key] = ['label' => $label, 'file' => $file, 'component' => $map->component($file),
                        'ms' => 0.0, 'self' => 0.0, 'children' => []];
                }
                $node = &$node['children'][$key];
                $node['ms'] += $ms;
            }
            $node['self'] += $ms;
            unset($node);
        }
        return $root;
    }

    /**
     * Convert a node's children into template data, pruning small branches.
     *
     * @param array $node Node.
     * @param float $total Total ms of the profile.
     * @param int $depth Current depth.
     * @return array
     */
    public static function export(array $node, float $total, int $depth = 0): array {
        if ($total <= 0 || $depth > self::MAX_DEPTH) {
            return [];
        }
        $children = $node['children'];
        uasort($children, function ($a, $b) {
            return $b['ms'] <=> $a['ms'];
        });
        $result = [];
        foreach ($children as $child) {
            $share = $child['ms'] / $total;
            if ($share < self::MIN_SHARE) {
                continue;
            }
            $sub = self::export($child, $total, $depth + 1);
            $result[] = [
                'label' => $child['label'],
                'file' => $child['file'],
                'component' => $child['component'],
                'isplugin' => !component_map::is_core($child['component']),
                'ms' => format::ms($child['ms']),
                'self' => $child['self'] > 0 ? format::ms($child['self']) : '',
                'share' => format::pct($share, 1),
                'width' => max(1, (int) round($share * 100)),
                'children' => $sub,
                'haschildren' => !empty($sub),
                'open' => $share >= 0.2,
            ];
        }
        return $result;
    }

    /**
     * Export a profile in the "folded stacks" text format used by flame graph tools.
     *
     * @param array $profile Compacted profile.
     * @return string
     */
    public static function folded(array $profile): string {
        $files = $profile['f'] ?? [];
        $frames = $profile['fr'] ?? [];
        $lines = [];
        foreach (($profile['s'] ?? []) as $stack => $count) {
            $names = [];
            foreach (array_reverse(explode(',', (string) $stack)) as $id) {
                if (isset($frames[(int) $id])) {
                    [$fileid, $function] = $frames[(int) $id];
                    $names[] = str_replace(';', ':', $function !== '' ? $function : (string) ($files[$fileid] ?? ''));
                }
            }
            $lines[] = implode(';', $names) . ' ' . (int) $count;
        }
        return implode("\n", $lines) . "\n";
    }
}
