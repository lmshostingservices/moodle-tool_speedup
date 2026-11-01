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

/**
 * Speed Up reports.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use tool_speedup\output\calltree;
use tool_speedup\output\report;

$view = optional_param('view', 'plan', PARAM_ALPHA);
$period = optional_param('period', '7d', PARAM_ALPHANUM);
$action = optional_param('action', '', PARAM_ALPHA);

$views = ['plan', 'overview', 'plugins', 'plugin', 'pages', 'route', 'profile', 'tasks', 'security', 'findings', 'quickcheck'];
if (!in_array($view, $views, true)) {
    $view = 'plan';
}

require_login(null, false);
admin_externalpage_setup('tool_speedup', '', ['view' => $view, 'period' => $period], '', ['pagelayout' => 'admin']);
$context = context_system::instance();
require_capability('tool/speedup:view', $context);

$report = new report($view, $period, $OUTPUT);

// Remember which PHP serves web pages, so security checks use it rather than command line PHP.
\tool_speedup\local\security::remember_web_php();
// If plugins were installed or removed since the last visit, refresh the findings so removed plugins disappear.
if (has_capability('tool/speedup:manage', $context)) {
    \tool_speedup\local\reset::refresh_after_plugin_changes();
}

// Actions change data, so they need a POST with a valid session key and the manage capability.
if ($action !== '') {
    require_sesskey();
    require_capability('tool/speedup:manage', $context);
    if (!data_submitted()) {
        throw new moodle_exception('invalidrequest');
    }
    if ($action === 'runquickcheck') {
        $factory = \core\lock\lock_config::get_lock_factory('tool_speedup');
        $lock = $factory->get_lock('quickcheck', 0);
        if (!$lock) {
            redirect($report->url('quickcheck', ['busy' => 1]));
        }
        // Release the session so the administrator's other tabs are not blocked while the check runs.
        \core\session\manager::write_close();
        try {
            $results = (new \tool_speedup\local\quickcheck())->run();
            $DB->insert_record('tool_speedup_qcrun', (object) ['timecreated' => time(), 'data' => json_encode($results)]);
        } finally {
            $lock->release();
        }
        $toplan = optional_param('returnto', '', PARAM_ALPHA) === 'plan';
        redirect($toplan ? $report->url('plan', ['step' => 2]) : $report->url('quickcheck'));
    }
    if ($action === 'reset') {
        if (!optional_param('confirm', 0, PARAM_BOOL)) {
            echo $OUTPUT->header();
            echo $OUTPUT->confirm(
                get_string('reset_confirm', 'tool_speedup'),
                new single_button(
                    $report->url('plan', ['action' => 'reset', 'confirm' => 1, 'sesskey' => sesskey()]),
                    get_string('reset_button', 'tool_speedup'),
                    'post',
                    single_button::BUTTON_DANGER
                ),
                $report->url('plan')
            );
            echo $OUTPUT->footer();
            die();
        }
        \tool_speedup\local\reset::all();
        redirect($report->url('plan'), get_string('reset_done', 'tool_speedup'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    if ($action === 'hidefix') {
        $key = optional_param('key', '', PARAM_TEXT);
        if (preg_match('~^[cq]:[a-z0-9_:]{1,60}$~', $key)) {
            $hidden = report::hidden_fixes();
            $hidden[$key] = time();
            set_config('planhidden', json_encode($hidden), 'tool_speedup');
        }
        redirect($report->url('plan', ['step' => 4, 'fix' => optional_param('fix', 1, PARAM_INT)]));
    }
    if ($action === 'refreshsecurity') {
        \core\session\manager::write_close();
        try {
            \tool_speedup\local\security::fetch();
        } catch (\Throwable $e) {
            // Download problems are recorded in the data; a storage problem leaves the previous data in place.
            debugging($e->getMessage(), DEBUG_DEVELOPER);
        }
        (new \tool_speedup\local\analyser())->run(0);
        redirect($report->url('security'));
    }
    if ($action === 'dismiss' || $action === 'restore') {
        $id = required_param('id', PARAM_INT);
        $finding = $DB->get_record('tool_speedup_finding', ['id' => $id], '*', MUST_EXIST);
        $finding->status = $action === 'dismiss' ? 'dismissed' : 'open';
        $finding->timemodified = time();
        $DB->update_record('tool_speedup_finding', $finding);
        if (optional_param('returnto', '', PARAM_ALPHA) === 'plan') {
            redirect($report->url('plan', ['step' => 4, 'fix' => optional_param('fix', 1, PARAM_INT)]));
        }
        redirect($report->url('findings'));
    }
    throw new moodle_exception('invalidrequest');
}

if ($view === 'profile' && optional_param('download', 0, PARAM_BOOL)) {
    $id = required_param('id', PARAM_INT);
    $record = $DB->get_record('tool_speedup_profile', ['id' => $id], '*', MUST_EXIST);
    $text = calltree::folded(report::decode_profile($record->data));
    send_file($text, 'speedup-profile-' . $id . '.txt', 0, 0, true, true, 'text/plain');
}

$active = ['plugin' => 'plugins', 'route' => 'pages', 'profile' => 'pages'][$view] ?? $view;
switch ($view) {
    case 'plugins':
        $data = $report->plugins();
        break;
    case 'plugin':
        $data = $report->plugin(required_param('component', PARAM_COMPONENT));
        break;
    case 'pages':
        $data = $report->pages();
        break;
    case 'route':
        $data = $report->route(required_param('route', PARAM_ALPHANUM));
        break;
    case 'profile':
        $data = $report->profile(required_param('id', PARAM_INT));
        break;
    case 'tasks':
        $data = $report->tasks();
        break;
    case 'security':
        $data = $report->security();
        break;
    case 'findings':
        $data = $report->findings();
        break;
    case 'quickcheck':
        $data = $report->quickcheck(null);
        $data['busy'] = optional_param('busy', 0, PARAM_BOOL);
        break;
    case 'overview':
        $data = $report->overview();
        break;
    default:
        $step = optional_param('step', 0, PARAM_INT);
        $data = $report->plan($step ?: null, optional_param('fix', 1, PARAM_INT));
}

$PAGE->set_title(get_string('pagetitle', 'tool_speedup', get_string('view_' . $active, 'tool_speedup')));
$PAGE->add_body_class('tool-speedup-page');
// Bring Speed Up's own navigation to the top of the screen on every page, below Moodle's fixed header,
// so administrators never have to scroll past the admin menus to see the step they opened.
$PAGE->requires->js_init_code("(function() {
    if (window.location.hash) {
        return;
    }
    var target = document.getElementById('tool-speedup');
    if (!target) {
        return;
    }
    var bar = document.querySelector('nav.navbar.fixed-top, .navbar.fixed-top');
    var offset = (bar ? bar.getBoundingClientRect().height : 0) + 12;
    window.scrollTo(0, Math.max(0, target.getBoundingClientRect().top + window.pageYOffset - offset));
})();", true);

echo $OUTPUT->header();
$shell = $report->shell($active);
$shell['content'] = $OUTPUT->render_from_template('tool_speedup/' . $view, $data);
echo $OUTPUT->render_from_template('tool_speedup/shell', $shell);
echo $OUTPUT->footer();
