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

use tool_speedup\local\aggregator;
use tool_speedup\local\analyser;
use tool_speedup\local\histogram;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\local\analyser::class)]
/**
 * Tests for the analyser rules.
 *
 * @package    tool_speedup
 * @category   test
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_speedup\local\analyser
 */
final class analyser_test extends \advanced_testcase {
    /**
     * Treat the fake add-on used in these tests as installed.
     */
    protected function setUp(): void {
        parent::setUp();
        \tool_speedup\local\component_map::$assumeinstalled = ['local_fakeslow'];
    }

    /**
     * Restore the default.
     */
    protected function tearDown(): void {
        \tool_speedup\local\component_map::$assumeinstalled = [];
        parent::tearDown();
    }

    /**
     * Plugins that have been uninstalled no longer produce findings, even if their old measurements remain.
     */
    public function test_uninstalled_plugin_is_hidden(): void {
        $this->resetAfterTest();
        $this->route('/course/view.php', 1000, 400);
        $this->comp('local_removedplugin', 500, 60000);
        $findings = array_filter((new analyser())->run(), function ($f) {
            return $f->rulename === 'plugin_cost';
        });
        $this->assertCount(0, $findings);
    }

    /**
     * Insert hourly page statistics.
     *
     * @param string $route Page.
     * @param int $requests Requests.
     * @param float $avgms Average time.
     * @param array $extra Extra fields.
     * @return void
     */
    protected function route(string $route, int $requests, float $avgms, array $extra = []): void {
        global $DB;
        $hist = histogram::empty();
        $hist[histogram::bucket($avgms)] = $requests;
        $DB->insert_record('tool_speedup_route', (object) ($extra + [
            'period' => time() - (time() % HOURSECS), 'routehash' => sha1($route), 'route' => $route, 'usergroup' => 'user',
            'requests' => $requests, 'errors' => 0, 'wallsum' => (int) ($avgms * $requests), 'wallmax' => (int) ($avgms * 2),
            'cpusum' => 0, 'bootsum' => 50 * $requests, 'dbqsum' => 20 * $requests, 'dbwsum' => 0, 'dbmssum' => 10 * $requests,
            'sesswaitsum' => 0, 'sesswaitslow' => 0, 'sessheldsum' => 0, 'memmax' => 32768, 'memsum' => 32768 * $requests,
            'queuesum' => 0, 'queuecount' => 0, 'overheadsum' => 100 * $requests, 'hist' => histogram::format($hist),
        ]));
        // Keep the site-wide row in step, as the aggregator does.
        $row = $DB->get_record('tool_speedup_route', ['routehash' => sha1($route), 'period' => time() - (time() % HOURSECS)]);
        $site = $DB->get_record('tool_speedup_route', ['routehash' => aggregator::SITE_HASH, 'period' => $row->period]);
        if (!$site) {
            $site = clone $row;
            unset($site->id);
            $site->routehash = aggregator::SITE_HASH;
            $site->route = aggregator::SITE_ROUTE;
            $site->usergroup = aggregator::SITE_GROUP;
            $DB->insert_record('tool_speedup_route', $site);
            return;
        }
        foreach (\tool_speedup\local\stats::ROUTE_SUMS as $field) {
            $site->$field += $row->$field;
        }
        $site->wallmax = max($site->wallmax, $row->wallmax);
        $site->hist = histogram::format(histogram::merge(histogram::parse($site->hist), histogram::parse($row->hist)));
        $DB->update_record('tool_speedup_route', $site);
    }

    /**
     * Insert hourly component time.
     *
     * @param string $component Component.
     * @param int $profiled Profiled requests.
     * @param int $ownms Owned time.
     * @param int $httpms External call time.
     * @return void
     */
    protected function comp(string $component, int $profiled, int $ownms, int $httpms = 0): void {
        global $DB;
        $record = (object) [
            'period' => time() - (time() % HOURSECS), 'component' => $component,
            'profiled' => $profiled, 'ownms' => $ownms, 'inclms' => $ownms, 'dbms' => 0, 'httpms' => $httpms, 'cachems' => 0,
            'filems' => 0, 'sessms' => 0, 'cpums' => $ownms - $httpms,
            'entries' => json_encode(['core_renderer::footer → x' => $ownms]),
        ];
        $DB->insert_record('tool_speedup_comp', $record);
    }

    /**
     * Findings for a rule.
     *
     * @param string $rule Rule name.
     * @return array
     */
    protected function findings(string $rule): array {
        global $DB;
        return $DB->get_records('tool_speedup_finding', ['rulename' => $rule]);
    }

    /**
     * A non-standard plugin that adds time to every request is flagged with strong evidence, and the
     * finding is marked resolved once the problem disappears.
     */
    public function test_plugin_cost_lifecycle(): void {
        global $DB;
        $this->resetAfterTest();
        $this->route('/course/view.php', 1000, 400);
        $this->comp('_total', 500, 200000);
        $this->comp('local_fakeslow', 500, 60000);
        $this->comp('mod_forum', 500, 80000);

        (new analyser())->run();
        $findings = $this->findings('plugin_cost');
        $this->assertCount(1, $findings, 'Only the add-on plugin is flagged, not the standard one.');
        $finding = reset($findings);
        $this->assertSame('local_fakeslow', $finding->scope);
        $this->assertSame('strong', $finding->grade);
        $this->assertSame('warning', $finding->severity);
        $this->assertGreaterThan(0, (int) $finding->impact);

        $DB->delete_records('tool_speedup_comp', ['component' => 'local_fakeslow']);
        (new analyser())->run();
        $this->assertSame('resolved', $DB->get_field('tool_speedup_finding', 'status', ['id' => $finding->id]));
    }

    /**
     * Dismissed findings stay dismissed when found again.
     */
    public function test_dismissed_stays_dismissed(): void {
        global $DB;
        $this->resetAfterTest();
        $this->route('/course/view.php', 1000, 400);
        $this->comp('_total', 500, 200000);
        $this->comp('local_fakeslow', 500, 60000);
        (new analyser())->run();
        $DB->set_field('tool_speedup_finding', 'status', 'dismissed', ['rulename' => 'plugin_cost']);
        (new analyser())->run();
        $this->assertSame('dismissed', $DB->get_field('tool_speedup_finding', 'status', ['rulename' => 'plugin_cost']));
    }

    /**
     * Too few profiled requests produce no plugin finding.
     */
    public function test_insufficient_evidence(): void {
        $this->resetAfterTest();
        $this->route('/course/view.php', 1000, 400);
        $this->comp('_total', 10, 4000);
        $this->comp('local_fakeslow', 10, 3000);
        (new analyser())->run();
        $this->assertCount(0, $this->findings('plugin_cost'));
    }

    /**
     * Slow pages, pages with many queries, server errors and session waiting are detected.
     */
    public function test_page_rules(): void {
        $this->resetAfterTest();
        $this->route('/report/slow.php', 200, 9000, ['dbqsum' => 200 * 500, 'errors' => 10]);
        $this->route('/my/', 1000, 300, ['sesswaitslow' => 100, 'sesswaitsum' => 100 * 1500]);
        (new analyser())->run();
        $this->assertCount(1, $this->findings('slow_page'));
        $this->assertCount(1, $this->findings('heavy_queries'));
        $this->assertCount(1, $this->findings('server_errors'));
        $this->assertCount(1, $this->findings('session_wait'));
        $slow = current($this->findings('slow_page'));
        $this->assertSame('critical', $slow->severity);
        $this->assertSame('observed', $slow->grade);
    }

    /**
     * A quiet site produces no findings at all.
     */
    public function test_quiet_site(): void {
        global $DB;
        $this->resetAfterTest();
        $DB->delete_records('task_adhoc');
        $this->route('/index.php', 20, 6000);
        (new analyser())->run();
        $this->assertSame(0, $DB->count_records('tool_speedup_finding'));
    }

    /**
     * A growing ad hoc task backlog is reported.
     */
    public function test_adhoc_backlog(): void {
        global $DB;
        $this->resetAfterTest();
        for ($i = 0; $i < 3; $i++) {
            $task = (object) [
                'component' => 'core', 'classname' => '\core\task\file_temp_cleanup_task',
                'nextruntime' => time() - 2 * HOURSECS, 'timecreated' => time() - 2 * HOURSECS, 'faildelay' => 0,
                'blocking' => 0, 'customdata' => '',
            ];
            $DB->insert_record('task_adhoc', $task);
        }
        (new analyser())->run();
        $this->assertCount(1, $this->findings('adhoc_backlog'));
    }
}
