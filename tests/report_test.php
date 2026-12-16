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

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\check\opcache::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\check\cachestores::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\check\sessions::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\check\productionsettings::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\check\logstore::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\check\recorder::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\output\report::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\output\promo::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_speedup\output\calltree::class)]
/**
 * Tests for the Check API checks and the report pages.
 *
 * @package    tool_speedup
 * @category   test
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_speedup\check\opcache
 * @covers     \tool_speedup\check\cachestores
 * @covers     \tool_speedup\check\sessions
 * @covers     \tool_speedup\check\productionsettings
 * @covers     \tool_speedup\check\logstore
 * @covers     \tool_speedup\check\recorder
 * @covers     \tool_speedup\output\report
 * @covers     \tool_speedup\output\promo
 * @covers     \tool_speedup\output\calltree
 */
final class report_test extends \advanced_testcase {
    /**
     * Every check returns a valid result and appears in the performance overview.
     */
    public function test_checks(): void {
        $this->resetAfterTest();
        $checks = \core\check\manager::get_performance_checks();
        $ours = array_filter($checks, function ($check) {
            return $check->get_component() === 'tool_speedup';
        });
        $this->assertCount(6, $ours);
        foreach ($ours as $check) {
            $result = $check->get_result();
            $this->assertNotEmpty($result->get_summary());
            $this->assertNotEmpty($check->get_name());
        }
        $security = array_filter(\core\check\manager::get_security_checks(), function ($check) {
            return $check->get_component() === 'tool_speedup';
        });
        $this->assertCount(1, $security);
    }

    /**
     * Development settings that slow a site are reported.
     */
    public function test_production_settings(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->cachetemplates = 0;
        $result = (new \tool_speedup\check\productionsettings())->get_result();
        $this->assertSame(\core\check\result::WARNING, $result->get_status());
        $CFG->cachetemplates = 1;
        $CFG->langstringcache = 1;
        $CFG->perfdebug = 7;
        $this->assertSame(\core\check\result::OK, (new \tool_speedup\check\productionsettings())->get_result()->get_status());
    }

    /**
     * Every report page renders, with and without data, without errors.
     */
    public function test_pages_render(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $PAGE->set_url('/admin/tool/speedup/index.php');
        $PAGE->set_context(\context_system::instance());
        $output = $PAGE->get_renderer('core');

        $aggregator = new \tool_speedup\local\aggregator();
        $profile = ['pd' => 10, 'f' => ['lib/dml/moodle_database.php', 'blocks/html/block_html.php', 'course/view.php'],
            'fr' => [[0, 'moodle_database::get_records'], [1, 'block_html::get_content'], [2, '']], 's' => ['0,1,2' => 400]];
        foreach ([false, true] as $withdata) {
            if ($withdata) {
                for ($i = 0; $i < 3; $i++) {
                    $aggregator->add([
                        't' => time() - $i * HOURSECS * 7, 'r' => '/course/view.php', 'g' => 'user', 'c' => 200,
                        'w' => 4100, 'q' => 10, 'd' => 5, 'o' => 100, 'p' => $profile,
                    ]);
                }
                $aggregator->flush();
                (new \tool_speedup\local\analyser())->run();
            }
            foreach (['24h', '7d', '30d'] as $period) {
                $report = new \tool_speedup\output\report('overview', $period, $output);
                $pages = [
                    'shell' => $report->shell('overview'),
                    'overview' => $report->overview(),
                    'plan' => $report->plan(null, 1),
                    'plugins' => $report->plugins(),
                    'plugin' => $report->plugin('block_html'),
                    'pages' => $report->pages(),
                    'route' => $report->route(sha1('/course/view.php')),
                    'tasks' => $report->tasks(),
                    'security' => $report->security(),
                    'findings' => $report->findings(),
                    'quickcheck' => $report->quickcheck(null),
                ];
                foreach ([1, 2, 3, 4] as $step) {
                    $html = $output->render_from_template('tool_speedup/plan', $report->plan($step, 1));
                    $this->assertStringContainsString(get_string('plan_stepof', 'tool_speedup', $step), $html);
                }
                foreach ($pages as $template => $context) {
                    if ($template === 'shell') {
                        $context['content'] = '';
                    }
                    $html = $output->render_from_template('tool_speedup/' . $template, $context);
                    $this->assertNotEmpty($html, $template);
                }
            }
        }
        $profileid = $GLOBALS['DB']->get_field_sql('SELECT MIN(id) FROM {tool_speedup_profile}');
        $report = new \tool_speedup\output\report('profile', '7d', $output);
        $html = $output->render_from_template('tool_speedup/profile', $report->profile((int) $profileid));
        $this->assertStringContainsString('block_html::get_content', $html);
        $this->assertStringContainsString('block_html::get_content', \tool_speedup\output\calltree::folded(
            \tool_speedup\output\report::decode_profile($GLOBALS['DB']->get_field(
                'tool_speedup_profile',
                'data',
                ['id' => $profileid]
            ))
        ));
    }

    /**
     * Only administrators can view Speed Up by default.
     */
    public function test_capabilities(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $context = \context_system::instance();
        $this->assertFalse(has_capability('tool/speedup:view', $context, $user));
        $this->assertFalse(has_capability('tool/speedup:manage', $context, $user));
        $this->assertTrue(has_capability('tool/speedup:view', $context, get_admin()));
    }

    /**
     * The banner is off by default and can be switched on, and it never links to a vendor sales page.
     */
    public function test_banner_setting(): void {
        global $PAGE;
        $this->resetAfterTest();
        $PAGE->set_url('/admin/tool/speedup/index.php');
        $output = $PAGE->get_renderer('core');
        $report = new \tool_speedup\output\report('overview', '7d', $output);
        $this->assertNull($report->shell('overview')['banner']);
        set_config('showbanner', 1, 'tool_speedup');
        $banner = $report->shell('overview')['banner'];
        $this->assertNotEmpty($banner);
        $links = json_encode(\tool_speedup\output\promo::banner($output, true), JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString('lms-labs.com/pricing', $links);
        $this->assertStringNotContainsString('lms-labs.com/plugins', $links);
    }

    /**
     * Fix instructions split into plain steps, with technical detail and commands kept apart.
     */
    public function test_steps(): void {
        $steps = \tool_speedup\output\report::steps("Ask your host.||In php.ini: ;; opcache.enable=1\nReload this page.");
        $this->assertCount(2, $steps);
        $this->assertSame('Ask your host.', $steps[0]['text']);
        $this->assertTrue($steps[0]['hasdetail']);
        $this->assertFalse($steps[0]['detail'][0]['code']);
        $this->assertTrue($steps[0]['detail'][1]['code']);
        $this->assertSame(2, $steps[1]['n']);
        $this->assertFalse($steps[1]['hasdetail']);
    }
}
