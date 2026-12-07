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

namespace tool_speedup;

use tool_speedup\local\attribution;
use tool_speedup\local\component_map;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\local\attribution::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\local\component_map::class)]
/**
 * Tests for component mapping and time attribution.
 *
 * @package    tool_speedup
 * @category   test
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_speedup\local\attribution
 * @covers     \tool_speedup\local\component_map
 */
final class attribution_test extends \advanced_testcase {
    /**
     * A small hand-made directory map.
     *
     * @return component_map
     */
    protected function map(): component_map {
        return new component_map([
            'blocks/slow' => 'block_slow',
            'mod/assign' => 'mod_assign',
            'mod/assign/submission/file' => 'assignsubmission_file',
            'cache/stores/redis' => 'cachestore_redis',
            'cache' => 'core_cache',
            'course' => 'core_course',
        ]);
    }

    /**
     * Files resolve to the deepest matching component.
     */
    public function test_component_lookup(): void {
        $map = $this->map();
        $this->assertSame('block_slow', $map->component('blocks/slow/block_slow.php'));
        $this->assertSame('assignsubmission_file', $map->component('mod/assign/submission/file/locallib.php'));
        $this->assertSame('mod_assign', $map->component('mod/assign/locallib.php'));
        $this->assertSame('core_course', $map->component('course/lib.php'));
        $this->assertSame('core', $map->component('lib/moodlelib.php'));
        $this->assertSame('core', $map->component('^vendor/guzzlehttp/guzzle/src/Client.php'));
        $this->assertSame('core', $map->component('?'));
        $this->assertSame('core', $map->component(''));
        $this->assertTrue(component_map::is_core('core_course'));
        $this->assertFalse(component_map::is_core('block_slow'));
        $this->assertTrue(component_map::is_transparent('cachestore_redis'));
    }

    /**
     * The real map built from the installed plugins finds this plugin and a core plugin.
     */
    public function test_real_map(): void {
        $map = new component_map();
        $this->assertSame('tool_speedup', $map->component('admin/tool/speedup/index.php'));
        $this->assertSame('mod_forum', $map->component('mod/forum/lib.php'));
    }

    /**
     * Database time requested by a plugin is charged to the plugin; time with no plugin goes to core.
     */
    public function test_attribute(): void {
        $profile = [
            'pd' => 10,
            'f' => ['lib/dml/pgsql_native_moodle_database.php', 'blocks/slow/block_slow.php', 'lib/blocklib.php',
                'course/view.php', 'lib/outputrenderers.php', 'lib/filelib.php', 'cache/stores/redis/lib.php',
                'cache/classes/cache.php'],
            'fr' => [
                [0, 'pgsql_native_moodle_database::get_records_sql'],
                [1, 'block_slow::get_content'],
                [2, 'block_manager::create_all_block_instances'],
                [3, ''],
                [4, 'core_renderer::footer'],
                [5, 'curl::request'],
                [6, 'cachestore_redis::get'],
                [7, 'core_cache\cache::get'],
            ],
            's' => [
                '0,1,2,3' => 30,
                '5,1,2,3' => 20,
                '4,3' => 10,
                '6,7,1,2,3' => 5,
            ],
        ];
        $result = (new attribution($this->map()))->attribute($profile);
        $this->assertEqualsWithDelta(650, $result['_total'], 0.01);
        $this->assertEqualsWithDelta(550, $result['block_slow']['own'], 0.01);
        $this->assertEqualsWithDelta(300, $result['block_slow']['db'], 0.01);
        $this->assertEqualsWithDelta(200, $result['block_slow']['http'], 0.01);
        $this->assertEqualsWithDelta(50, $result['block_slow']['cache'], 0.01);
        $this->assertEqualsWithDelta(100, $result['core']['own'], 0.01);
        $this->assertEqualsWithDelta(0, $result['cachestore_redis']['own'], 0.01);
        $this->assertEqualsWithDelta(50, $result['cachestore_redis']['incl'], 0.01);
        $this->assertEqualsWithDelta(650, $result['core']['incl'], 0.01);
        $entry = array_key_first($result['block_slow']['entries']);
        $this->assertSame('block_manager::create_all_block_instances → block_slow::get_content', $entry);
    }

    /**
     * Resource classification of the innermost frame.
     */
    public function test_classify(): void {
        $this->assertSame('db', attribution::classify('lib/dml/moodle_database.php', 'x'));
        $this->assertSame('http', attribution::classify('lib/filelib.php', 'curl::get'));
        $this->assertSame('http', attribution::classify('^vendor/guzzlehttp/guzzle/src/Client.php', 'x'));
        $this->assertSame('cache', attribution::classify('cache/classes/cache.php', 'x'));
        $this->assertSame('sess', attribution::classify('lib/classes/session/manager.php', 'x'));
        $this->assertSame('file', attribution::classify('lib/filestorage/file_storage.php', 'x'));
        $this->assertSame('cpu', attribution::classify('mod/forum/lib.php', 'x'));
    }
}
