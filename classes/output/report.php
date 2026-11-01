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

use moodle_url;
use tool_speedup\local\aggregator;
use tool_speedup\local\analyser;
use tool_speedup\local\attribution;
use tool_speedup\local\component_map;
use tool_speedup\local\environment;
use tool_speedup\local\histogram;
use tool_speedup\local\settings;
use tool_speedup\local\stats;

/**
 * Builds the template data for each Speed Up report page.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report {
    /** @var string[] Report views and their language string keys. */
    public const VIEWS = ['plan', 'overview', 'plugins', 'pages', 'tasks', 'security', 'findings', 'quickcheck'];

    /** @var string[] Views shown as tabs in the Reports area. */
    public const TABS = ['overview', 'plugins', 'pages', 'tasks', 'security', 'findings', 'quickcheck'];

    /** @var array Periods offered, in seconds. */
    public const PERIODS = ['24h' => DAYSECS, '7d' => 7 * DAYSECS, '30d' => 30 * DAYSECS];

    /** @var string Selected view. */
    protected $view;

    /** @var string Selected period key. */
    protected $period;

    /** @var int Start of the selected period. */
    protected $since;

    /** @var \renderer_base Renderer. */
    protected $output;

    /**
     * Constructor.
     *
     * @param string $view View name.
     * @param string $period Period key.
     * @param \renderer_base $output Renderer.
     */
    public function __construct(string $view, string $period, \renderer_base $output) {
        $this->view = $view;
        $this->period = isset(self::PERIODS[$period]) ? $period : '7d';
        $this->since = time() - self::PERIODS[$this->period];
        $this->output = $output;
    }

    /**
     * URL for a view keeping the selected period.
     *
     * @param string $view View name.
     * @param array $params Extra parameters.
     * @return moodle_url
     */
    public function url(string $view, array $params = []): moodle_url {
        return new moodle_url('/admin/tool/speedup/index.php', ['view' => $view, 'period' => $this->period] + $params);
    }

    /**
     * Data for the page shell: brand header, navigation, period selector and banner.
     *
     * @param string $active Active tab.
     * @return array
     */
    public function shell(string $active): array {
        $tabs = [];
        foreach (self::TABS as $view) {
            $tabs[] = ['name' => get_string('view_' . $view, 'tool_speedup'), 'url' => $this->url($view)->out(false),
                'active' => $view === $active, 'key' => $view];
        }
        $periods = [];
        foreach (self::PERIODS as $key => $unused) {
            $periods[] = ['name' => get_string('period_' . $key, 'tool_speedup'), 'active' => $key === $this->period,
                'url' => $this->period_url($key)];
        }
        $openfindings = $this->count_open_findings();
        foreach ($tabs as $i => $tab) {
            if ($tab['key'] === 'findings' && $openfindings) {
                $tabs[$i]['badge'] = $openfindings;
            }
        }
        return [
            'logourl' => $this->output->image_url('lmslabs', 'tool_speedup')->out(false),
            'isplan' => $active === 'plan',
            'planurl' => $this->url('plan')->out(false),
            'reportsurl' => $this->url('overview')->out(false),
            'tabs' => $tabs,
            'periods' => $periods,
            'showperiods' => !in_array($active, ['quickcheck', 'tasks', 'security'], true),
            'status' => $this->status(),
            'excimer' => class_exists('\\ExcimerProfiler', false)
                ? ['class' => 'on', 'text' => get_string('pill_excimer_on', 'tool_speedup'),
                    'title' => get_string('pill_excimer_on_title', 'tool_speedup')]
                : ['class' => 'warn', 'text' => get_string('pill_excimer_off', 'tool_speedup'),
                    'title' => get_string('pill_excimer_off_title', 'tool_speedup'),
                    'url' => $this->url('plan', ['step' => 1])->out(false)],
            'settingsurl' => (new moodle_url('/admin/settings.php', ['section' => 'tool_speedup_settings']))->out(false),
            'banner' => !empty(settings::get('showbanner')) ? promo::banner($this->output, false) : null,
        ];
    }

    /**
     * URL for the current page with a different period.
     *
     * @param string $key Period key.
     * @return string
     */
    protected function period_url(string $key): string {
        $params = ['view' => $this->view, 'period' => $key];
        foreach (['route', 'component'] as $name) {
            $value = optional_param($name, '', $name === 'route' ? PARAM_ALPHANUM : PARAM_COMPONENT);
            if ($value !== '') {
                $params[$name] = $value;
            }
        }
        return (new moodle_url('/admin/tool/speedup/index.php', $params))->out(false);
    }

    /**
     * Recorder status pill.
     *
     * @return array
     */
    protected function status(): array {
        if (empty(settings::get('enabled'))) {
            return ['class' => 'off', 'text' => get_string('status_off', 'tool_speedup')];
        }
        if ((int) get_config('tool_speedup', 'pauseduntil') > time()) {
            return ['class' => 'warn', 'text' => get_string('status_paused', 'tool_speedup')];
        }
        $last = (int) get_config('tool_speedup', 'lastprocess');
        if ($last && $last < time() - 1800) {
            return ['class' => 'warn', 'text' => get_string('status_stale', 'tool_speedup')];
        }
        return ['class' => 'on', 'text' => get_string('status_on', 'tool_speedup')];
    }

    /**
     * Number of open findings.
     *
     * @return int
     */
    protected function count_open_findings(): int {
        global $DB;
        return $DB->count_records('tool_speedup_finding', ['status' => 'open']);
    }

    /**
     * Overview page.
     *
     * @return array
     */
    public function overview(): array {
        $totals = stats::totals($this->since);
        $hasdata = $totals->requests > 0;
        $components = stats::components($this->since);
        $plugins = [];
        $max = 0;
        foreach ($components['components'] as $component => $row) {
            if (component_map::is_core($component) || $component === 'tool_speedup') {
                continue;
            }
            $plugin = $this->plugin_row($component, $row);
            if ($plugin['standard']) {
                continue;
            }
            $max = max($max, $row->perrequest);
            $plugins[] = $plugin;
            if (count($plugins) >= 5) {
                break;
            }
        }
        foreach ($plugins as $i => $plugin) {
            $plugins[$i]['bar'] = format::bar($plugin['perrequestraw'], $max);
        }

        $pages = [];
        $routes = stats::routes($this->since, 5);
        $maxwall = $routes ? max(array_map(function ($r) {
            return (float) $r->wallsum;
        }, $routes)) : 0;
        foreach ($routes as $hash => $route) {
            $pages[] = $this->page_row($hash, $route, $maxwall, (float) $totals->wallsum);
        }

        return [
            'hasdata' => $hasdata,
            'kpis' => $hasdata ? $this->kpis($totals) : [],
            'chart' => $hasdata ? $this->trend_chart(null) : '',
            'findings' => $this->findings_list('open', 4),
            'findingsurl' => $this->url('findings')->out(false),
            'plugins' => $plugins,
            'hasplugins' => !empty($plugins),
            'profiled' => $components['total'] ? format::number($components['total']->profiled) : 0,
            'pluginsurl' => $this->url('plugins')->out(false),
            'pages' => $pages,
            'pagesurl' => $this->url('pages')->out(false),
            'health' => $this->health($totals),
            'blindspots' => $this->blind_spots($totals),
            'quickcheckurl' => $this->url('quickcheck')->out(false),
            'excimer' => class_exists('\ExcimerProfiler', false),
            'gettingstarted' => !$hasdata ? $this->getting_started() : [],
        ];
    }

    /** @var string[] Speed Up\'s own performance checks that can become items on the fix list. */
    public const PLAN_CHECKS = ['opcache', 'cachestores', 'sessions', 'productionsettings', 'logstore'];

    /** @var int Hours of data before results are considered reliable. */
    public const PLAN_HOURS = 24;

    /** @var int Requests before results are considered reliable. */
    public const PLAN_REQUESTS = 500;

    /**
     * The guided plan: one step on screen at a time, ending with one fix at a time.
     *
     * @param int|null $step Requested step (1 to 4), or null for the first step that needs attention.
     * @param int $fixnumber Fix shown on step 4 (1-based).
     * @return array
     */
    public function plan(?int $step, int $fixnumber): array {
        global $DB;
        $manage = has_capability('tool/speedup:manage', \context_system::instance());
        $totals = stats::totals($this->since);

        // Step 1: can Speed Up measure the site, and name plugins?
        $last = (int) get_config('tool_speedup', 'lastprocess');
        $enabled = !empty(settings::get('enabled')) && (int) get_config('tool_speedup', 'pauseduntil') <= time();
        $cron = $last && $last > time() - 1800 && $DB->record_exists('tool_speedup_route', ['routehash' => aggregator::SITE_HASH]);
        $excimer = class_exists('\ExcimerProfiler', false);
        $setup = [$this->plan_item('recording', $enabled), $this->plan_item('cron', $cron), $this->plan_item('excimer', $excimer)];
        $setupdone = $enabled && $cron && $excimer;

        // Step 2: the latest Quick Check.
        $run = $DB->get_records('tool_speedup_qcrun', null, 'timecreated DESC', '*', 0, 1);
        $run = $run ? reset($run) : null;
        $qc = $run ? (json_decode($run->data, true) ?: []) : [];
        $probes = [];
        foreach (($qc['probes'] ?? []) as $probe) {
            $rating = in_array($probe['rating'] ?? '', ['good', 'fair', 'poor'], true) ? $probe['rating'] : 'unknown';
            $probes[] = ['name' => $this->probe_name($probe), 'rating' => $rating,
                'ratingname' => get_string('rating_' . $rating, 'tool_speedup'),
                'value' => isset($probe['median']) && $probe['median'] !== null ? format::ms((float) $probe['median']) : '–',
                ] + $this->probe_fix($probe, $rating);
        }
        $qcdone = $run && $run->timecreated > time() - 7 * DAYSECS;

        // Step 3: enough real traffic for reliable results.
        $hours = (int) $DB->count_records_select(
            'tool_speedup_route',
            'routehash = ? AND period >= ?',
            [aggregator::SITE_HASH, $this->since]
        );
        $requests = (int) $totals->requests;
        $progress = (int) min(100, round(min($hours / self::PLAN_HOURS, $requests / self::PLAN_REQUESTS) * 100));
        $collectdone = $progress >= 100;

        // Step 4: fixes, most important first, without the ones marked as done.
        $fixes = $this->plan_fixes($manage, $qc);
        $done = [1 => $setupdone, 2 => (bool) $qcdone, 3 => $collectdone, 4 => $collectdone && !$fixes];
        if ($step === null || $step < 1 || $step > 4) {
            $step = !$setupdone && !($enabled && $cron && $DB->record_exists('tool_speedup_finding', ['status' => 'open']))
                ? 1 : (!$run ? 2 : (!$collectdone && !$fixes ? 3 : 4));
        }

        $names = [1 => 'plan_step1', 2 => 'plan_step2', 3 => 'plan_step3', 4 => 'plan_step4'];
        $stepper = [];
        foreach ($names as $n => $name) {
            $stepper[] = ['number' => $n, 'name' => get_string($name, 'tool_speedup'), 'done' => $done[$n] && $n !== $step,
                'current' => $n === $step, 'url' => $this->url('plan', ['step' => $n])->out(false),
                'count' => $n === 4 && $fixes ? count($fixes) : 0];
        }
        $next = function (int $n) {
            return ['url' => $this->url('plan', ['step' => $n])->out(false),
                'label' => get_string('plan_next' . $n, 'tool_speedup')];
        };

        $data = ['stepper' => $stepper, 'step' => $step, 'sesskey' => sesskey(), 'canmanage' => $manage,
            'actionurl' => $this->url('plan')->out(false), 'reportsurl' => $this->url('overview')->out(false),
            'stepof' => get_string('plan_stepof', 'tool_speedup', $step)];
        if ($step === 1) {
            $data['setup'] = ['items' => $setup, 'done' => $setupdone,
                'text' => get_string($setupdone ? 'plan_step1_done' : 'plan_step1_todo', 'tool_speedup'),
                'checkurl' => $this->url('plan', ['step' => 1])->out(false), 'next' => $next(2),
                'canskip' => $enabled && $cron && !$excimer];
        } else if ($step === 2) {
            $data['quickcheck'] = ['hasrun' => (bool) $run, 'probes' => $probes, 'next' => $next(3),
                'when' => $run ? userdate($run->timecreated, get_string('strftimedatetimeshort', 'langconfig')) : '',
                'resultsurl' => $this->url('quickcheck')->out(false),
                'donetext' => $run ? get_string(
                    'plan_step2_done',
                    'tool_speedup',
                    userdate($run->timecreated, get_string('strftimedatetimeshort', 'langconfig'))
                ) : ''];
        } else if ($step === 3) {
            $data['collect'] = ['progress' => $progress, 'done' => $collectdone, 'hours' => $hours,
                'requests' => format::number($requests), 'needhours' => self::PLAN_HOURS,
                'needrequests' => format::number(self::PLAN_REQUESTS), 'next' => $next(4),
                'hourstext' => get_string(
                    'plan_step3_hours',
                    'tool_speedup',
                    (object) ['hours' => $hours, 'need' => self::PLAN_HOURS]
                ),
                'requeststext' => get_string(
                    'plan_step3_requests',
                    'tool_speedup',
                    (object) ['requests' => format::number($requests), 'need' => format::number(self::PLAN_REQUESTS)]
                ),
                'text' => get_string($collectdone ? 'plan_step3_done' : 'plan_step3_todo', 'tool_speedup')];
        } else {
            $total = count($fixes);
            $index = max(1, min($total, $fixnumber));
            $fix = $fixes ? $fixes[$index - 1] : null;
            $data['fix'] = $fix;
            $data['fixes'] = ['total' => $total, 'has' => $total > 0, 'index' => $index, 'early' => !$collectdone,
                'of' => get_string('plan_fixof', 'tool_speedup', (object) ['n' => $index, 'total' => $total]),
                'prevurl' => $index > 1 ? $this->url('plan', ['step' => 4, 'fix' => $index - 1])->out(false) : '',
                'nexturl' => $index < $total ? $this->url('plan', ['step' => 4, 'fix' => $index + 1])->out(false) : '',
                'dots' => array_map(function ($i) use ($index) {
                    return ['n' => $i, 'current' => $i === $index,
                        'url' => $this->url('plan', ['step' => 4, 'fix' => $i])->out(false)];
                }, range(1, max(1, $total))),
                'donecount' => count(self::hidden_fixes()) + $DB->count_records('tool_speedup_finding', ['status' => 'dismissed']),
                'doneurl' => $this->url('findings')->out(false), 'fixnumber' => $index];
        }
        return $data;
    }

    /**
     * Keys of fixes (configuration checks and Quick Check results) an administrator marked as done.
     *
     * @return array key => time
     */
    public static function hidden_fixes(): array {
        $hidden = json_decode((string) get_config('tool_speedup', 'planhidden'), true);
        return is_array($hidden) ? $hidden : [];
    }

    /**
     * One setup check with its fix steps.
     *
     * @param string $key Item key.
     * @param bool $ok Whether it is fine.
     * @param bool $required Whether Speed Up cannot work without it.
     * @return array
     */
    protected function plan_item(string $key, bool $ok): array {
        $links = [];
        if ($key === 'excimer') {
            $links = [
                ['url' => 'https://www.mediawiki.org/wiki/Excimer', 'label' => get_string('plan_link_excimer', 'tool_speedup')],
                ['url' => 'https://pecl.php.net/package/excimer', 'label' => get_string('plan_link_pecl', 'tool_speedup')]];
        } else if ($key === 'cron') {
            $links = [['url' => 'https://docs.moodle.org/en/Cron', 'label' => get_string('plan_link_cron', 'tool_speedup')]];
        }
        return ['key' => $key, 'ok' => $ok, 'label' => get_string('plan_item_' . $key, 'tool_speedup'),
            'why' => get_string('plan_item_' . $key . '_why', 'tool_speedup'),
            'status' => get_string('plan_item_' . $key . ($ok ? '_ok' : '_no'), 'tool_speedup'),
            'steps' => $ok ? [] : self::steps(get_string('plan_item_' . $key . '_steps', 'tool_speedup')),
            'links' => $ok ? [] : $links, 'haslinks' => !$ok && $links];
    }

    /**
     * Split a multi-line language string into numbered steps.
     *
     * @param string $text One step per line.
     * @return array
     */
    public static function steps(string $text): array {
        $steps = [];
        foreach (preg_split('~\R~', trim($text)) as $line) {
            if (trim($line) === '') {
                continue;
            }
            // Format: plain instruction, then || and technical detail split by ;; (shown in a "Show me how" dropdown).
            $parts = explode('||', $line, 2);
            $detail = [];
            foreach (isset($parts[1]) ? explode(' ;; ', $parts[1]) : [] as $piece) {
                $piece = trim($piece);
                if ($piece !== '') {
                    $detail[] = ['text' => $piece,
                        'code' => (bool) preg_match('~^(sudo |\$CFG|\* \* |opcache\.|php |extension=)~', $piece)];
                }
            }
            $steps[] = ['n' => count($steps) + 1, 'text' => trim($parts[0]), 'detail' => $detail, 'hasdetail' => !empty($detail)];
        }
        return $steps;
    }

    /**
     * Every open problem as one ranked fix list: findings, configuration checks and slow Quick Check results.
     *
     * @param bool $manage Whether the user can mark fixes as done.
     * @param array $qc Latest Quick Check results.
     * @return array
     */
    protected function plan_fixes(bool $manage, array $qc): array {
        global $DB;
        $rank = ['critical' => 0, 'warning' => 1, 'info' => 2];
        $fixes = [];
        foreach ($DB->get_records('tool_speedup_finding', ['status' => 'open']) as $record) {
            $finding = $this->finding($record, $manage);
            $rule = clean_param($record->rulename, PARAM_ALPHANUMEXT);
            $a = (object) ((json_decode((string) $record->data, true) ?: [])['a'] ?? []);
            $id = 'rule_' . $rule . '_steps';
            $steps = get_string_manager()->string_exists($id, 'tool_speedup')
                ? self::steps(get_string($id, 'tool_speedup', $a)) : [['n' => 1, 'text' => $finding['fix']]];
            $fixes[] = $finding + ['steps' => $steps, 'sort' => [$rank[$record->severity] ?? 2, -(int) $record->impact],
                'key' => 'f' . $record->id,
                'fixtext' => $finding['fix'],
                'source' => get_string('plan_source_measured', 'tool_speedup'), 'isfinding' => true];
        }
        $hidden = self::hidden_fixes();
        foreach (self::PLAN_CHECKS as $name) {
            if (isset($hidden['c:' . $name]) && $hidden['c:' . $name] > time() - 30 * DAYSECS) {
                continue;
            }
            $class = '\\tool_speedup\\check\\' . $name;
            try {
                $result = (new $class())->get_result();
            } catch (\Throwable $e) {
                continue;
            }
            $status = $result->get_status();
            if (!in_array($status, [\core\check\result::WARNING, \core\check\result::ERROR, \core\check\result::CRITICAL], true)) {
                continue;
            }
            $severity = $status === \core\check\result::WARNING ? 'warning' : 'critical';
            $fixes[] = ['severity' => $severity, 'severityname' => get_string('severity_' . $severity, 'tool_speedup'),
                'title' => $result->get_summary(), 'summary' => get_string('plan_check_' . $name . '_why', 'tool_speedup'),
                'details' => $result->get_details(),
                'steps' => self::steps(get_string('plan_check_' . $name . '_steps', 'tool_speedup')),
                'verify' => get_string('plan_check_verify', 'tool_speedup'), 'link' => '', 'impact' => '',
                'sort' => [$rank[$severity], 0], 'source' => get_string('plan_source_config', 'tool_speedup'), 'ischeck' => true,
                'key' => 'c:' . $name];
        }
        foreach (($qc['probes'] ?? []) as $probe) {
            if (($probe['rating'] ?? '') !== 'poor') {
                continue;
            }
            $key = clean_param($probe['key'] ?? '', PARAM_ALPHANUMEXT);
            $fixkey = 'q:' . $key . ':' . clean_param($probe['location'] ?? '', PARAM_ALPHANUMEXT);
            if (isset($hidden[$fixkey]) && $hidden[$fixkey] > time() - 30 * DAYSECS) {
                continue;
            }
            $id = 'plan_qc_' . $key . '_steps';
            if (!get_string_manager()->string_exists($id, 'tool_speedup')) {
                continue;
            }
            $a = (object) ['name' => $this->probe_name($probe),
                'ms' => isset($probe['median']) ? format::ms((float) $probe['median']) : '?'];
            $fixes[] = ['severity' => 'warning', 'severityname' => get_string('severity_warning', 'tool_speedup'),
                'title' => get_string('plan_qc_title', 'tool_speedup', $a),
                'summary' => get_string('plan_qc_' . $key . '_why', 'tool_speedup'),
                'steps' => self::steps(get_string($id, 'tool_speedup')),
                'verify' => get_string('plan_qc_verify', 'tool_speedup'), 'link' => $this->url('quickcheck')->out(false),
                'impact' => '', 'sort' => [1, 0], 'source' => get_string('plan_source_quickcheck', 'tool_speedup'), 'isqc' => true,
                'key' => $fixkey];
        }
        usort($fixes, function ($x, $y) {
            return $x['sort'] <=> $y['sort'];
        });
        foreach ($fixes as $i => $fix) {
            $fixes[$i]['priority'] = $i + 1;
            $fixes[$i]['first'] = $i === 0;
            $fixes[$i]['hasevidence'] = !empty($fix['evidence']) || !empty($fix['details']) || !empty($fix['fixtext']);
            unset($fixes[$i]['sort']);
        }
        return $fixes;
    }

    /**
     * Headline numbers.
     *
     * @param \stdClass $totals Totals.
     * @return array
     */
    protected function kpis(\stdClass $totals): array {
        return [
            ['label' => get_string('kpi_requests', 'tool_speedup'), 'value' => format::number($totals->requests),
                'hint' => get_string('kpi_requests_hint', 'tool_speedup', format::number($totals->routes)), 'tone' => 'neutral'],
            ['label' => get_string('kpi_p50', 'tool_speedup'), 'value' => format::ms($totals->p50),
                'hint' => get_string('kpi_p50_hint', 'tool_speedup'), 'tone' => format::rating($totals->p50)],
            ['label' => get_string('kpi_p95', 'tool_speedup'), 'value' => format::ms($totals->p95),
                'hint' => get_string('kpi_p95_hint', 'tool_speedup'),
                'tone' => format::rating($totals->p95 !== null ? $totals->p95 / 2 : null)],
            ['label' => get_string('kpi_db', 'tool_speedup'), 'value' => format::ms($totals->avgdbms),
                'hint' => get_string('kpi_db_hint', 'tool_speedup', format::number($totals->avgdbq)), 'tone' => 'neutral'],
            ['label' => get_string('kpi_errors', 'tool_speedup'), 'value' => format::pct($totals->errorrate, 1),
                'hint' => get_string('kpi_errors_hint', 'tool_speedup', format::number($totals->errors)),
                'tone' => $totals->errorrate >= 0.02 ? 'poor' : ($totals->errorrate > 0.005 ? 'fair' : 'good')],
            ['label' => get_string('kpi_overhead', 'tool_speedup'), 'value' => format::ms($totals->avgoverhead),
                'hint' => get_string('kpi_overhead_hint', 'tool_speedup'), 'tone' => 'brand'],
        ];
    }

    /**
     * Line chart of requests and response times per hour or day.
     *
     * @param string|null $routehash Limit to one page.
     * @return string Rendered chart.
     */
    protected function trend_chart(?string $routehash): string {
        global $DB;
        $step = $this->period === '24h' ? HOURSECS : ($this->period === '7d' ? 6 * HOURSECS : DAYSECS);
        if ($routehash !== null && $this->period !== '24h') {
            // Page rows older than two days are kept per day, so page trends are drawn per day.
            $step = DAYSECS;
        }
        // The whole-site trend reads the site-wide hourly rows only.
        $params = ['since' => $this->since, 'routehash' => $routehash ?? aggregator::SITE_HASH];
        $where = 'period >= :since AND routehash = :routehash';
        $buckets = [];
        $rs = $DB->get_recordset_select('tool_speedup_route', $where, $params, 'period', 'id, period, requests, wallsum, hist');
        foreach ($rs as $row) {
            $key = $row->period - ($row->period % $step);
            if (!isset($buckets[$key])) {
                $buckets[$key] = ['requests' => 0, 'wallsum' => 0, 'hist' => histogram::empty()];
            }
            $buckets[$key]['requests'] += (int) $row->requests;
            $buckets[$key]['wallsum'] += (int) $row->wallsum;
            $buckets[$key]['hist'] = histogram::merge($buckets[$key]['hist'], histogram::parse($row->hist));
        }
        $rs->close();
        if (count($buckets) < 2) {
            return '';
        }
        ksort($buckets);
        $labels = [];
        $p50 = [];
        $p95 = [];
        $requests = [];
        $format = get_string($step >= DAYSECS ? 'strftimedateshort' : 'strftimedatetimeshort', 'langconfig');
        foreach ($buckets as $time => $bucket) {
            $labels[] = userdate($time, $format);
            $p50[] = round((float) histogram::percentile($bucket['hist'], 50));
            $p95[] = round((float) histogram::percentile($bucket['hist'], 95));
            $requests[] = $bucket['requests'];
        }
        $chart = new \core\chart_line();
        $chart->set_smooth(true);
        $chart->set_labels($labels);
        $seriesp95 = new \core\chart_series(get_string('chart_p95', 'tool_speedup'), $p95);
        $seriesp95->set_color('#c5067d');
        $seriesp50 = new \core\chart_series(get_string('chart_p50', 'tool_speedup'), $p50);
        $seriesp50->set_color('#7f10f9');
        $seriesreq = new \core\chart_series(get_string('chart_requests', 'tool_speedup'), $requests);
        $seriesreq->set_type(\core\chart_series::TYPE_LINE);
        $seriesreq->set_color('#94a3b8');
        $seriesreq->set_yaxis(1);
        $chart->add_series($seriesp95);
        $chart->add_series($seriesp50);
        $chart->add_series($seriesreq);
        $axis = $chart->get_yaxis(0, true);
        $axis->set_label(get_string('chart_ms', 'tool_speedup'));
        $axis->set_min(0);
        $axis2 = $chart->get_yaxis(1, true);
        $axis2->set_label(get_string('chart_requests', 'tool_speedup'));
        $axis2->set_position(\core\chart_axis::POS_RIGHT);
        $axis2->set_min(0);
        return $this->output->render_chart($chart, false);
    }

    /**
     * Recorder health panel.
     *
     * @param \stdClass $totals Totals.
     * @return array
     */
    protected function health(\stdClass $totals): array {
        $last = (int) get_config('tool_speedup', 'lastprocess');
        $items = [
            ['label' => get_string('health_recording', 'tool_speedup'),
                'value' => empty(settings::get('enabled')) ? get_string('no') : get_string('yes'),
                'ok' => !empty(settings::get('enabled'))],
            ['label' => get_string('health_excimer', 'tool_speedup'),
                'value' => class_exists('\ExcimerProfiler', false) ? get_string('health_installed', 'tool_speedup')
                    : get_string('health_notinstalled', 'tool_speedup'),
                'ok' => class_exists('\ExcimerProfiler', false)],
            ['label' => get_string('health_lastprocess', 'tool_speedup'),
                'value' => $last ? get_string('ago', 'message', format_time(time() - $last)) : get_string('never'),
                'ok' => $last && $last > time() - 1800],
            ['label' => get_string('health_sampling', 'tool_speedup'),
                'value' => get_string(
                    'health_sampling_value',
                    'tool_speedup',
                    ['record' => (int) settings::get('recordrate'), 'profile' => (int) settings::get('profilerate')]
                ),
                'ok' => true],
        ];
        $dropped = (int) get_config('tool_speedup', 'droppedbytes');
        if ($dropped) {
            $items[] = ['label' => get_string('health_dropped', 'tool_speedup'), 'value' => display_size($dropped), 'ok' => false];
        }
        return $items;
    }

    /**
     * Things Speed Up cannot observe with the current access, shown instead of pretending they are healthy.
     *
     * @param \stdClass $totals Totals.
     * @return array
     */
    protected function blind_spots(\stdClass $totals): array {
        $spots = [];
        if (!class_exists('\ExcimerProfiler', false)) {
            $spots[] = ['text' => get_string('blind_excimer', 'tool_speedup')];
        }
        if ((int) $totals->queuecount === 0) {
            $spots[] = ['text' => get_string('blind_queue', 'tool_speedup')];
        }
        $spots[] = ['text' => get_string('blind_dbserver', 'tool_speedup')];
        $spots[] = ['text' => get_string('blind_browser', 'tool_speedup')];
        return $spots;
    }

    /**
     * Steps shown before any data has been collected.
     *
     * @return array
     */
    protected function getting_started(): array {
        $steps = [
            ['text' => get_string('start_cron', 'tool_speedup'), 'done' => (bool) get_config('tool_speedup', 'lastprocess')],
            ['text' => get_string('start_browse', 'tool_speedup'), 'done' => false],
            ['text' => get_string('start_excimer', 'tool_speedup'), 'done' => class_exists('\ExcimerProfiler', false)],
            ['text' => get_string('start_quickcheck', 'tool_speedup'), 'done' => false],
        ];
        foreach ($steps as $i => $step) {
            $steps[$i]['number'] = $i + 1;
        }
        return $steps;
    }

    /**
     * Template data for one plugin row.
     *
     * @param string $component Component.
     * @param \stdClass $row Component statistics.
     * @return array
     */
    protected function plugin_row(string $component, \stdClass $row): array {
        $own = max(1, (float) $row->ownms);
        $segments = [];
        foreach (attribution::RESOURCES as $resource) {
            $share = (float) $row->{$resource . 'ms'} / $own * 100;
            if ($share >= 0.5) {
                $label = get_string('resource_' . $resource, 'tool_speedup') . ' '
                    . get_string('unit_pct', 'tool_speedup', format_float($share, 0));
                $segments[] = ['resource' => $resource, 'width' => round($share, 1), 'label' => $label];
            }
        }
        $info = \core_plugin_manager::instance()->get_plugin_info($component);
        $entries = stats::entries($this->since, $component, 1);
        return [
            'component' => $component,
            'name' => $info ? (string) $info->displayname : $component,
            'standard' => $info ? $info->is_standard() : true,
            'perrequest' => format::ms($row->perrequest),
            'perrequestraw' => $row->perrequest,
            'whenused' => format::ms($row->whenused),
            'share' => format::pct($row->share, 1),
            'presence' => format::pct($row->presence),
            'segments' => $segments,
            'entry' => $entries ? (string) array_key_first($entries) : '',
            'url' => $this->url('plugin', ['component' => $component])->out(false),
        ];
    }

    /**
     * Template data for one page row.
     *
     * @param string $hash Route hash.
     * @param \stdClass $route Route statistics.
     * @param float $maxwall Largest total time among the rows.
     * @param float $sitewall Total time across the site.
     * @return array
     */
    protected function page_row(string $hash, \stdClass $route, float $maxwall, float $sitewall): array {
        return [
            'route' => $route->route,
            'url' => $this->url('route', ['route' => $hash])->out(false),
            'requests' => format::number($route->requests),
            'p50' => format::ms($route->p50),
            'p95' => format::ms($route->p95),
            'p95tone' => format::rating($route->p95 !== null ? $route->p95 / 2 : null),
            'dbq' => format::number($route->avgdbq),
            'dbms' => format::ms($route->avgdbms),
            'sesswait' => format::ms($route->avgsesswait),
            'errors' => format::pct($route->errorrate, 1),
            'haserrors' => $route->errorrate >= 0.01,
            'share' => format::pct($sitewall > 0 ? $route->wallsum / $sitewall : 0, 1),
            'bar' => format::bar((float) $route->wallsum, $maxwall),
        ];
    }

    /**
     * Plugins page.
     *
     * @return array
     */
    public function plugins(): array {
        $data = stats::components($this->since);
        $showall = optional_param('all', 0, PARAM_BOOL);
        $rows = [];
        $max = 0;
        foreach ($data['components'] as $component => $row) {
            if (!$showall && (component_map::is_core($component) || $component === 'tool_speedup')) {
                continue;
            }
            $plugin = $this->plugin_row($component, $row);
            if (!$showall && $plugin['standard']) {
                continue;
            }
            $max = max($max, $row->perrequest);
            $rows[] = $plugin;
        }
        foreach ($rows as $i => $row) {
            $rows[$i]['bar'] = format::bar($row['perrequestraw'], $max);
        }
        return [
            'rows' => $rows,
            'hasrows' => !empty($rows),
            'profiled' => $data['total'] ? format::number($data['total']->profiled) : 0,
            'hasprofiles' => !empty($data['total']),
            'excimer' => class_exists('\ExcimerProfiler', false),
            'showall' => $showall,
            'toggleurl' => $this->url('plugins', $showall ? [] : ['all' => 1])->out(false),
            'legend' => $this->legend(),
        ];
    }

    /**
     * Colour legend for resource bars.
     *
     * @return array
     */
    protected function legend(): array {
        $legend = [];
        foreach (attribution::RESOURCES as $resource) {
            $legend[] = ['resource' => $resource, 'label' => get_string('resource_' . $resource, 'tool_speedup')];
        }
        return $legend;
    }

    /**
     * One plugin's detail page.
     *
     * @param string $component Component.
     * @return array
     */
    public function plugin(string $component): array {
        $data = stats::components($this->since);
        $row = $data['components'][$component] ?? null;
        $pages = [];
        $hashes = stats::component_routes($this->since, null, $component, 15);
        $names = stats::route_names(array_keys($hashes));
        $maxown = 0;
        foreach ($hashes as $hash => $item) {
            $maxown = max($maxown, (float) $item->ownms);
        }
        foreach ($hashes as $hash => $item) {
            $total = stats::route_profile_total($this->since, $hash);
            $pages[] = [
                'route' => $names[$hash] ?? $hash,
                'url' => $this->url('route', ['route' => $hash])->out(false),
                'perrequest' => format::ms($total ? $item->ownms / $total->profiled : null),
                'share' => format::pct($total && $total->ownms > 0 ? $item->ownms / $total->ownms : null, 0),
                'db' => format::ms($item->profiled ? $item->dbms / $item->profiled : null),
                'http' => format::ms($item->profiled ? $item->httpms / $item->profiled : null),
                'bar' => format::bar((float) $item->ownms, $maxown),
            ];
        }
        $entries = [];
        foreach (stats::entries($this->since, $component, 8) as $label => $ms) {
            $entries[] = ['label' => $label, 'ms' => format::ms((float) $ms)];
        }
        return [
            'component' => $component,
            'name' => analyser::component_name($component),
            'found' => $row !== null,
            'summary' => $row ? $this->plugin_row($component, $row) : null,
            'split' => $row ? analyser::split_text($row) : '',
            'pages' => $pages,
            'haspages' => !empty($pages),
            'entries' => $entries,
            'hasentries' => !empty($entries),
            'backurl' => $this->url('plugins')->out(false),
            'legend' => $this->legend(),
        ];
    }

    /**
     * Pages report.
     *
     * @return array
     */
    public function pages(): array {
        $totals = stats::totals($this->since);
        $routes = stats::routes($this->since, 100);
        $maxwall = $routes ? max(array_map(function ($r) {
            return (float) $r->wallsum;
        }, $routes)) : 0;
        $rows = [];
        foreach ($routes as $hash => $route) {
            $rows[] = $this->page_row($hash, $route, $maxwall, (float) $totals->wallsum);
        }
        return ['rows' => $rows, 'hasrows' => !empty($rows)];
    }

    /**
     * One page's detail.
     *
     * @param string $hash Route hash.
     * @return array
     */
    public function route(string $hash): array {
        global $DB;
        $routes = stats::routes($this->since, 1, $hash);
        $route = $routes[$hash] ?? null;
        if (!$route) {
            return ['found' => false, 'backurl' => $this->url('pages')->out(false)];
        }
        $histogram = [];
        $max = max(1, max($route->hist));
        $bounds = histogram::BOUNDS;
        foreach ($route->hist as $index => $count) {
            $label = $index < count($bounds) ? '< ' . format::ms($bounds[$index]) : '≥ ' . format::ms(end($bounds));
            $histogram[] = ['label' => $label, 'count' => format::number($count), 'height' => format::bar($count, $max),
                'tone' => format::rating($index < count($bounds) ? $bounds[$index] - 1 : 99999)];
        }

        $components = [];
        $total = stats::route_profile_total($this->since, $hash);
        $owners = stats::component_routes($this->since, $hash, null, 12);
        $maxown = 0;
        foreach ($owners as $item) {
            $maxown = max($maxown, (float) $item->ownms);
        }
        foreach ($owners as $component => $item) {
            $info = component_map::is_core($component) ? null : \core_plugin_manager::instance()->get_plugin_info($component);
            $components[] = [
                'name' => analyser::component_name($component),
                'iscore' => component_map::is_core($component),
                'standard' => $info ? $info->is_standard() : true,
                'url' => component_map::is_core($component) ? '' : $this->url('plugin', ['component' => $component])->out(false),
                'perrequest' => format::ms($total ? $item->ownms / $total->profiled : null),
                'share' => format::pct($total && $total->ownms > 0 ? $item->ownms / $total->ownms : null, 0),
                'db' => format::ms($item->profiled ? $item->dbms / $item->profiled : null),
                'http' => format::ms($item->profiled ? $item->httpms / $item->profiled : null),
                'bar' => format::bar((float) $item->ownms, $maxown),
            ];
        }

        $samples = [];
        $records = $DB->get_records_select(
            'tool_speedup_sample',
            'routehash = ? AND timecreated >= ?',
            [$hash, $this->since],
            'wallms DESC',
            '*',
            0,
            15
        );
        foreach ($records as $sample) {
            $samples[] = [
                'time' => userdate($sample->timecreated, get_string('strftimedatetimeshort', 'langconfig')),
                'wall' => format::ms($sample->wallms),
                'tone' => format::rating($sample->wallms / 2),
                'db' => format::ms($sample->dbms) . ' · ' . format::number($sample->dbq) . 'q',
                'sesswait' => format::ms($sample->sesswaitms),
                'memory' => display_size($sample->memkb * 1024),
                'group' => get_string('group_' . $sample->usergroup, 'tool_speedup'),
                'status' => $sample->httpcode ?: '–',
                'profileurl' => $sample->profileid ? $this->url('profile', ['id' => $sample->profileid])->out(false) : '',
            ];
        }

        return [
            'found' => true,
            'route' => $route->route,
            'kpis' => [
                ['label' => get_string('kpi_requests', 'tool_speedup'), 'value' => format::number($route->requests),
                    'tone' => 'neutral'],
                ['label' => get_string('kpi_p50', 'tool_speedup'), 'value' => format::ms($route->p50),
                    'tone' => format::rating($route->p50)],
                ['label' => get_string('kpi_p95', 'tool_speedup'), 'value' => format::ms($route->p95),
                    'tone' => format::rating($route->p95 !== null ? $route->p95 / 2 : null)],
                ['label' => get_string('kpi_db', 'tool_speedup'), 'value' => format::ms($route->avgdbms),
                    'hint' => get_string('kpi_db_hint', 'tool_speedup', format::number($route->avgdbq)), 'tone' => 'neutral'],
                ['label' => get_string('kpi_sesswait', 'tool_speedup'), 'value' => format::ms($route->avgsesswait),
                    'tone' => 'neutral'],
                ['label' => get_string('kpi_memory', 'tool_speedup'), 'value' => display_size($route->memmax * 1024),
                    'tone' => 'neutral'],
            ],
            'histogram' => $histogram,
            'chart' => $this->trend_chart($hash),
            'components' => $components,
            'hascomponents' => !empty($components),
            'profiled' => $total ? format::number($total->profiled) : 0,
            'samples' => $samples,
            'hassamples' => !empty($samples),
            'backurl' => $this->url('pages')->out(false),
            'legend' => $this->legend(),
        ];
    }

    /**
     * Call tree of one profiled request.
     *
     * @param int $id Profile id.
     * @return array
     */
    public function profile(int $id): array {
        global $DB;
        $record = $DB->get_record('tool_speedup_profile', ['id' => $id]);
        if (!$record) {
            return ['found' => false, 'backurl' => $this->url('pages')->out(false)];
        }
        $profile = self::decode_profile($record->data);
        $tree = calltree::build($profile, new component_map());
        return [
            'found' => true,
            'route' => $record->route,
            'wall' => format::ms($record->wallms),
            'time' => userdate($record->timecreated),
            'tree' => calltree::export($tree, (float) $tree['ms']),
            'sampled' => format::ms($tree['ms']),
            'downloadurl' => $this->url('profile', ['id' => $id, 'download' => 1])->out(false),
            'backurl' => $this->url('route', ['route' => $record->routehash])->out(false),
        ];
    }

    /**
     * Decode a stored profile.
     *
     * @param string $data Stored data.
     * @return array
     */
    public static function decode_profile(string $data): array {
        $raw = base64_decode($data, true);
        $json = $raw !== false ? @gzuncompress($raw) : false;
        $profile = $json !== false ? json_decode($json, true) : null;
        return is_array($profile) ? $profile : [];
    }

    /**
     * Background tasks report.
     *
     * @return array
     */
    public function tasks(): array {
        $since = time() - 7 * DAYSECS;
        $runs = [];
        $max = 0;
        $tasklist = stats::task_runs($since);
        foreach ($tasklist as $task) {
            $max = max($max, (float) $task->totalsecs);
        }
        foreach ($tasklist as $classname => $task) {
            $runs[] = [
                'classname' => $classname,
                'component' => $task->component,
                'type' => (int) $task->type === 0 ? get_string('tasktype_scheduled', 'tool_speedup')
                    : get_string('tasktype_adhoc', 'tool_speedup'),
                'runs' => format::number($task->runs),
                'failures' => (int) $task->failures,
                'hasfailures' => (int) $task->failures > 0,
                'avg' => format::ms((float) $task->avgsecs * 1000),
                'max' => format::ms((float) $task->maxsecs * 1000),
                'total' => format_time((int) round($task->totalsecs)),
                'queries' => format::number($task->avgqueries),
                'bar' => format::bar((float) $task->totalsecs, $max),
            ];
        }
        $queue = [];
        foreach (stats::adhoc_queue() as $classname => $row) {
            $queue[] = [
                'classname' => $classname,
                'queued' => format::number($row->queued),
                'running' => (int) $row->running,
                'oldest' => $row->oldest ? format_time(time() - (int) $row->oldest) : '–',
                'failing' => (int) $row->faildelay > 0,
                'faildelay' => $row->faildelay ? format_time((int) $row->faildelay) : '',
            ];
        }
        $failing = [];
        foreach (stats::failing_scheduled_tasks() as $task) {
            $failing[] = ['classname' => $task->classname, 'faildelay' => format_time((int) $task->faildelay)];
        }
        return [
            'runs' => $runs, 'hasruns' => !empty($runs),
            'queue' => $queue, 'hasqueue' => !empty($queue),
            'failing' => $failing, 'hasfailing' => !empty($failing),
            'tasklogurl' => (new moodle_url('/admin/tasklogs.php'))->out(false),
        ];
    }

    /**
     * Security page: PHP security releases and end-of-life status.
     *
     * @return array
     */
    public function security(): array {
        $enabled = !empty(settings::get('securitycheck'));
        $data = \tool_speedup\local\security::load();
        $rows = [];
        foreach (\tool_speedup\local\security::evaluate() as $item) {
            $status = $item['status'];
            if ($status === 'vulnerable' && !empty($item['distro'])) {
                $status = 'patchcheck';
            }
            $rows[] = [
                'name' => $item['name'],
                'version' => $item['version'],
                'sapi' => $item['sapi'] ?? '',
                'cycle' => $item['cycle'],
                'status' => $status,
                'statusname' => get_string('secstatus_' . $status, 'tool_speedup'),
                'tone' => ['ok' => 'good', 'outdated' => 'fair', 'eolsoon' => 'fair', 'patchcheck' => 'fair',
                    'vulnerable' => 'poor', 'eol' => 'poor'][$status] ?? 'unknown',
                'eol' => $item['eol'] ? userdate(
                    strtotime($item['eol'] . ' 12:00 UTC'),
                    get_string('strftimedate', 'langconfig')
                ) : '–',
                'support' => $item['support'] ? userdate(
                    strtotime($item['support'] . ' 12:00 UTC'),
                    get_string('strftimedate', 'langconfig')
                ) : '–',
                'latest' => ($item['latestpatch'] ?? '') !== '' ? $item['latestpatch'] : ($item['latest'] ?: '–'),
                'fixes' => implode(', ', $item['securityfixes'] ?? []),
                'distro' => $item['distro'] ?? '',
            ];
        }
        return [
            'enabled' => $enabled,
            'rows' => $rows,
            'hasdata' => !empty($data['time']),
            'fetched' => !empty($data['time']) ? userdate($data['time']) : get_string('never'),
            'stale' => \tool_speedup\local\security::stale(),
            'errors' => array_map(function ($e) {
                return ['text' => $e];
            }, $data['errors'] ?? []),
            'canrun' => $enabled && has_capability('tool/speedup:manage', \context_system::instance()),
            'sesskey' => sesskey(),
            'actionurl' => $this->url('security')->out(false),
            'settingsurl' => (new moodle_url('/admin/settings.php', ['section' => 'tool_speedup_settings']))->out(false),
        ];
    }

    /**
     * Findings page.
     *
     * @return array
     */
    public function findings(): array {
        $open = $this->findings_list('open', 100);
        $dismissed = $this->findings_list('dismissed', 100);
        $resolved = $this->findings_list('resolved', 30);
        $last = (int) get_config('tool_speedup', 'lastanalysis');
        return [
            'open' => $open, 'hasopen' => !empty($open),
            'dismissed' => $dismissed, 'hasdismissed' => !empty($dismissed),
            'resolved' => $resolved, 'hasresolved' => !empty($resolved),
            'lastanalysis' => $last ? userdate($last) : get_string('never'),
            'grades' => $this->grade_legend(),
        ];
    }

    /**
     * Explanation of the evidence grades.
     *
     * @return array
     */
    protected function grade_legend(): array {
        $grades = [];
        foreach (['observed', 'possible', 'strong', 'verified', 'unknown'] as $grade) {
            $grades[] = ['grade' => $grade, 'name' => get_string('grade_' . $grade, 'tool_speedup'),
                'desc' => get_string('grade_' . $grade . '_desc', 'tool_speedup')];
        }
        return $grades;
    }

    /**
     * Findings with the given status, most severe and most impactful first.
     *
     * @param string $status Status.
     * @param int $limit Maximum findings.
     * @return array
     */
    public function findings_list(string $status, int $limit): array {
        global $DB;
        $order = "CASE severity WHEN 'critical' THEN 0 WHEN 'warning' THEN 1 ELSE 2 END, impact DESC, timemodified DESC";
        $records = $DB->get_records_select('tool_speedup_finding', 'status = ?', [$status], $order, '*', 0, $limit);
        $list = [];
        $manage = has_capability('tool/speedup:manage', \context_system::instance());
        foreach ($records as $record) {
            $list[] = $this->finding($record, $manage);
        }
        return $list;
    }

    /**
     * Template data for one finding.
     *
     * @param \stdClass $record Finding record.
     * @param bool $manage Whether the user can dismiss findings.
     * @return array
     */
    protected function finding(\stdClass $record, bool $manage): array {
        $data = json_decode((string) $record->data, true) ?: [];
        $a = (object) ($data['a'] ?? []);
        $rule = clean_param($record->rulename, PARAM_ALPHANUMEXT);
        $sm = get_string_manager();
        $string = function (string $suffix) use ($rule, $a, $sm): string {
            $id = 'rule_' . $rule . '_' . $suffix;
            return $sm->string_exists($id, 'tool_speedup') ? get_string($id, 'tool_speedup', $a) : '';
        };
        $evidence = [];
        foreach (($data['evidence'] ?? []) as $item) {
            if (!is_array($item) || count($item) < 2) {
                continue;
            }
            $label = 'evidence_' . clean_param((string) $item[0], PARAM_ALPHANUMEXT);
            $evidence[] = ['label' => $sm->string_exists($label, 'tool_speedup') ? get_string($label, 'tool_speedup') : $item[0],
                'value' => (string) $item[1]];
        }
        $links = $data['links'] ?? [];
        $link = '';
        if (!empty($links['component'])) {
            $link = $this->url('plugin', ['component' => clean_param($links['component'], PARAM_COMPONENT)])->out(false);
        } else if (!empty($links['route'])) {
            $link = $this->url('route', ['route' => clean_param($links['route'], PARAM_ALPHANUM)])->out(false);
        } else if (in_array($rule, ['adhoc_backlog', 'failing_task', 'slow_task'], true)) {
            $link = $this->url('tasks')->out(false);
        } else if (($links['view'] ?? '') === 'security') {
            $link = $this->url('security')->out(false);
        }
        return [
            'id' => $record->id,
            'severity' => $record->severity,
            'severityname' => get_string('severity_' . $record->severity, 'tool_speedup'),
            'grade' => $record->grade,
            'gradename' => get_string('grade_' . $record->grade, 'tool_speedup'),
            'title' => $string('title'),
            'summary' => $string('summary'),
            'fix' => $string('fix'),
            'keep' => $string('keep'),
            'verify' => $string('verify'),
            'impact' => format::impact((int) $record->impact),
            'evidence' => $evidence,
            'link' => $link,
            'since' => userdate($record->timecreated, get_string('strftimedateshort', 'langconfig')),
            'canmanage' => $manage,
            'isopen' => $record->status === 'open',
            'isdismissed' => $record->status === 'dismissed',
            'sesskey' => sesskey(),
            'actionurl' => $this->url('findings')->out(false),
        ];
    }

    /**
     * Quick Check page.
     *
     * @param array|null $latest Results just produced, if any.
     * @return array
     */
    public function quickcheck(?array $latest): array {
        global $DB;
        $runs = $DB->get_records('tool_speedup_qcrun', null, 'timecreated DESC', '*', 0, 10);
        if ($latest === null && $runs) {
            $first = reset($runs);
            $latest = json_decode($first->data, true) ?: null;
        }
        $history = [];
        foreach ($runs as $run) {
            $data = json_decode($run->data, true) ?: [];
            $cells = [];
            foreach (($data['probes'] ?? []) as $probe) {
                $median = isset($probe['median']) && $probe['median'] !== null ? format::ms((float) $probe['median']) : '–';
                $cells[] = ['value' => $median,
                    'rating' => $probe['rating'] ?? 'unknown'];
            }
            $history[] = ['time' => userdate($run->timecreated, get_string('strftimedatetimeshort', 'langconfig')),
                'cells' => $cells];
        }
        $probes = [];
        $headers = [];
        if ($latest) {
            foreach ($latest['probes'] as $probe) {
                $probes[] = $this->probe($probe);
                $headers[] = ['name' => $this->probe_name($probe)];
            }
        }
        return [
            'canrun' => has_capability('tool/speedup:manage', \context_system::instance()),
            'sesskey' => sesskey(),
            'actionurl' => $this->url('quickcheck')->out(false),
            'haslatest' => !empty($latest),
            'latesttime' => $latest ? userdate($latest['time']) : '',
            'duration' => $latest ? format::ms((float) ($latest['duration'] ?? 0)) : '',
            'probes' => $probes,
            'environment' => $latest ? $this->environment_rows($latest['environment'] ?? []) : [],
            'history' => $history,
            'hashistory' => count($history) > 1,
            'headers' => $headers,
        ];
    }

    /**
     * Why a fair or poor Quick Check result matters, and the steps to fix it.
     *
     * @param array $probe Probe result.
     * @param string $rating Rating.
     * @return array
     */
    protected function probe_fix(array $probe, string $rating): array {
        $key = clean_param($probe['key'] ?? '', PARAM_ALPHANUMEXT);
        $sm = get_string_manager();
        if (!in_array($rating, ['fair', 'poor'], true) || !$sm->string_exists('plan_qc_' . $key . '_steps', 'tool_speedup')) {
            return ['hasfix' => false];
        }
        return ['hasfix' => true, 'why' => get_string('plan_qc_' . $key . '_why', 'tool_speedup'),
            'steps' => self::steps(get_string('plan_qc_' . $key . '_steps', 'tool_speedup')),
            'verify' => get_string('plan_qc_verify', 'tool_speedup')];
    }

    /**
     * Display name of a probe.
     *
     * @param array $probe Probe result.
     * @return string
     */
    protected function probe_name(array $probe): string {
        $key = clean_param($probe['key'] ?? '', PARAM_ALPHANUMEXT);
        if ($key === 'storage') {
            return get_string('probe_storage', 'tool_speedup', clean_param($probe['location'] ?? '', PARAM_ALPHANUMEXT));
        }
        return get_string('probe_' . $key, 'tool_speedup');
    }

    /**
     * Template data for one probe result.
     *
     * @param array $probe Probe result.
     * @return array
     */
    protected function probe(array $probe): array {
        $key = clean_param($probe['key'] ?? '', PARAM_ALPHANUMEXT);
        $rating = in_array($probe['rating'] ?? '', ['good', 'fair', 'poor', 'unknown'], true) ? $probe['rating'] : 'unknown';
        $details = [];
        if (!empty($probe['fs'])) {
            $details[] = get_string('probe_fs', 'tool_speedup', $probe['fs']);
        }
        if (!empty($probe['store'])) {
            $details[] = get_string('probe_store', 'tool_speedup', $probe['store']);
        }
        if (!empty($probe['note'])) {
            $note = 'probe_note_' . clean_param($probe['note'], PARAM_ALPHANUMEXT);
            if (get_string_manager()->string_exists($note, 'tool_speedup')) {
                $details[] = get_string($note, 'tool_speedup');
            }
        }
        if (!empty($probe['error'])) {
            $details[] = $probe['error'];
        }
        $hops = [];
        foreach (($probe['hops'] ?? []) as $hop) {
            $hops[] = ['host' => (string) ($hop['host'] ?? ''), 'path' => (string) ($hop['path'] ?? ''),
                'status' => (int) ($hop['status'] ?? 0), 'ttfb' => format::ms((float) ($hop['ttfb'] ?? 0)),
                'bytes' => display_size((int) ($hop['bytes'] ?? 0))];
        }
        $thresholds = \tool_speedup\local\quickcheck::THRESHOLDS[$key] ?? null;
        return [
            'name' => $this->probe_name($probe),
            'desc' => get_string('probe_' . $key . '_desc', 'tool_speedup'),
            'rating' => $rating,
            'ratingname' => get_string('rating_' . $rating, 'tool_speedup'),
            'median' => isset($probe['median']) && $probe['median'] !== null ? format::ms((float) $probe['median']) : '–',
            'p95' => isset($probe['p95']) && $probe['p95'] !== null ? format::ms((float) $probe['p95']) : '–',
            'count' => (int) ($probe['count'] ?? 0),
            'details' => $details,
            ] + $this->probe_fix($probe, $rating) + [
            'hops' => $hops,
            'hashops' => !empty($hops),
            'thresholds' => $thresholds ? get_string(
                'probe_thresholds',
                'tool_speedup',
                ['good' => format::ms($thresholds[0]), 'fair' => format::ms($thresholds[1])]
            ) : '',
        ];
    }

    /**
     * Environment rows for Quick Check.
     *
     * @param array $env Environment summary.
     * @return array
     */
    protected function environment_rows(array $env): array {
        $rows = [];
        $add = function (string $key, $value, ?bool $ok = null) use (&$rows) {
            $rows[] = ['label' => get_string('env_' . $key, 'tool_speedup'), 'value' => (string) $value,
                'ok' => $ok === true, 'bad' => $ok === false];
        };
        $add('moodle', $env['moodle'] ?? '');
        $add('php', ($env['php'] ?? '') . ' (' . ($env['sapi'] ?? '') . ')');
        $add('db', $env['db'] ?? '');
        $opcache = $env['opcache'] ?? null;
        if ($opcache === null || empty($opcache['enabled'])) {
            $add('opcache', get_string('env_disabled', 'tool_speedup'), false);
        } else {
            $add('opcache', get_string('env_opcache_value', 'tool_speedup', [
                'used' => $opcache['memoryused'] ?? '?', 'size' => $opcache['memorysize'] ?? '?',
                'hitrate' => $opcache['hitrate'] ?? '?', 'scripts' => $opcache['scripts'] ?? 0,
            ]), empty($opcache['full']) && empty($opcache['oomrestarts']));
        }
        // Shown live (not from the saved run), so it updates as soon as PHP has been restarted with Excimer.
        $excimer = class_exists('\\ExcimerProfiler', false);
        $excimertext = get_string($excimer ? 'health_installed' : 'health_notinstalled', 'tool_speedup');
        $add('excimer', $excimertext, $excimer);
        $add('appstore', $env['appstore'] ?? '');
        $add('sessionhandler', $env['sessionhandler'] ?? '');
        if (!empty($env['cpus'])) {
            $add('cpus', (int) $env['cpus']);
        }
        if (isset($env['load'])) {
            $add('load', format_float((float) $env['load'], 2));
        }
        if (!empty($env['memtotal'])) {
            $add('memory', get_string(
                'env_memory_value',
                'tool_speedup',
                ['available' => display_size((int) ($env['memavailable'] ?? 0)), 'total' => display_size((int) $env['memtotal'])]
            ));
        }
        return $rows;
    }
}
