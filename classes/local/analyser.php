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
 * Turns collected statistics into findings, each with evidence, an evidence grade and an estimated impact.
 *
 * Every rule needs a minimum amount of data before it reports anything, so a quiet site does not
 * produce confident conclusions from a handful of requests.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class analyser {
    /** @var int Days of data analysed. */
    public const WINDOW_DAYS = 7;

    /** @var int Profiled requests needed before a plugin can be flagged. */
    public const MIN_PROFILED = 30;

    /** @var int Profiled requests needed for a "strongly supported" grade. */
    public const STRONG_PROFILED = 200;

    /** @var int Average ms a plugin must add to every request to be flagged. */
    public const PLUGIN_WARNING_MS = 50;

    /** @var int Average ms per request for a critical plugin finding. */
    public const PLUGIN_CRITICAL_MS = 200;

    /** @var int Average ms of external calls per request that uses the plugin. */
    public const HTTP_WARNING_MS = 100;

    /** @var int Requests a page needs before page rules apply. */
    public const MIN_PAGE_REQUESTS = 50;

    /** @var int Slow page threshold for the 95th percentile (ms). */
    public const SLOW_PAGE_MS = 3000;

    /** @var int Critical page threshold for the 95th percentile (ms). */
    public const VERY_SLOW_PAGE_MS = 8000;

    /** @var int Average queries per request that suggests repeated queries in a loop. */
    public const HEAVY_QUERIES = 300;

    /** @var float Share of requests waiting over 500 ms for the session lock. */
    public const SESSION_WAIT_RATE = 0.02;

    /** @var int Median start-up time that suggests slow caches or PHP set-up (ms). */
    public const SLOW_STARTUP_MS = 200;

    /** @var float Share of server errors on a page. */
    public const ERROR_RATE = 0.02;

    /** @var int Average web server queue time (ms). */
    public const QUEUE_MS = 100;

    /** @var int Peak memory on a page (KB). */
    public const HIGH_MEMORY_KB = 262144;

    /** @var int Age of the oldest queued ad hoc task (seconds). */
    public const ADHOC_AGE = HOURSECS;

    /** @var int Size of the ad hoc queue that needs attention. */
    public const ADHOC_COUNT = 1000;

    /** @var int Longest acceptable scheduled task run (seconds). */
    public const SLOW_TASK_SECS = 900;

    /** @var float Speed Up's own average time per request that triggers a notice (ms). */
    public const SELF_OVERHEAD_MS = 2.0;

    /** @var array Findings collected in this run. */
    protected $findings = [];

    /** @var int Current time. */
    protected $now;

    /**
     * Constructor.
     *
     * @param int|null $now Current time (for tests).
     */
    public function __construct(?int $now = null) {
        $this->now = $now ?? time();
    }

    /**
     * Run every rule and store the results.
     *
     * @param int $wait Seconds to wait if another analysis is running (0 from admin pages).
     * @return array Findings produced in this run.
     */
    public function run(int $wait = 10): array {
        // The hourly task and the "check now" button must not save findings at the same time.
        $lock = \core\lock\lock_config::get_lock_factory('tool_speedup')->get_lock('analyse', $wait);
        if (!$lock) {
            return [];
        }
        try {
            return $this->run_rules();
        } finally {
            $lock->release();
        }
    }

    /**
     * Run every rule and store the results. The caller holds the analysis lock.
     *
     * @return array Findings produced in this run.
     */
    protected function run_rules(): array {
        $this->findings = [];
        $since = $this->now - self::WINDOW_DAYS * DAYSECS;
        $days = stats::days_covered($since);

        if ($days > 0) {
            $totals = stats::totals($since);
            $requestsperday = $totals->requests / $days;
            $this->rule_plugins($since, $requestsperday);
            $this->rule_pages($since, $days);
            $this->rule_sessions($since, $days, $totals);
            $this->rule_startup($totals);
            $this->rule_queue($totals);
            $this->rule_self($totals);
        }
        $this->rule_tasks($since);
        $this->rule_dropped();
        $this->rule_software();
        $this->save();
        return $this->findings;
    }

    /**
     * Plugins that add noticeable time to requests, and plugins that wait on external services.
     *
     * @param int $since Window start.
     * @param float $requestsperday Requests per day across the site.
     * @return void
     */
    protected function rule_plugins(int $since, float $requestsperday): void {
        $data = stats::components($since);
        if (!$data['total'] || $data['total']->profiled < self::MIN_PROFILED) {
            return;
        }
        $profiled = (int) $data['total']->profiled;
        $grade = $profiled >= self::STRONG_PROFILED ? 'strong' : 'possible';
        foreach ($data['components'] as $component => $row) {
            if (component_map::is_core($component) || $component === 'tool_speedup' || self::is_standard($component)) {
                continue;
            }
            $name = self::component_name($component);
            $entries = stats::entries($since, $component, 3);
            $entry = $entries ? (string) array_key_first($entries) : '-';
            $impact = (int) round($row->perrequest / 1000 * $requestsperday);
            $evidence = [
                ['profiledrequests', $profiled],
                ['presence', format_float($row->presence * 100, 0) . '%'],
                ['perrequest', format_float($row->perrequest, 0) . ' ms'],
                ['whenused', format_float($row->whenused, 0) . ' ms'],
                ['split', self::split_text($row)],
                ['entrypoint', $entry],
            ];
            if ($row->perrequest >= self::PLUGIN_WARNING_MS) {
                $this->add(
                    'plugin_cost',
                    $component,
                    $row->perrequest >= self::PLUGIN_CRITICAL_MS ? 'critical' : 'warning',
                    $grade,
                    $impact,
                    ['name' => $name, 'component' => $component, 'ms' => format_float($row->perrequest, 0),
                    'entry' => $entry],
                    $evidence,
                    ['component' => $component]
                );
            }
            if ($row->httpms > 0) {
                $this->rule_plugin_http($since, $component, $name, $entry, $grade, $profiled, $requestsperday, $row, $evidence);
            }
        }
    }

    /**
     * A plugin waiting on external services while pages load, judged page by page.
     *
     * @param int $since Window start.
     * @param string $component Component.
     * @param string $name Display name.
     * @param string $entry Most common entry point.
     * @param string $grade Evidence grade.
     * @param int $profiled Profiled requests across the site.
     * @param float $requestsperday Requests per day across the site.
     * @param \stdClass $row Component statistics.
     * @param array $evidence Evidence shared with the plugin cost rule.
     * @return void
     */
    protected function rule_plugin_http(
        int $since,
        string $component,
        string $name,
        string $entry,
        string $grade,
        int $profiled,
        float $requestsperday,
        \stdClass $row,
        array $evidence
    ): void {
        $worst = null;
        $worstms = 0.0;
        foreach (stats::component_routes($since, null, $component, 50) as $hash => $item) {
            $total = stats::route_profile_total($since, $hash);
            if (!$total || $total->profiled < 3) {
                continue;
            }
            $perrequest = (float) $item->httpms / (int) $total->profiled;
            if ($perrequest > $worstms) {
                $worstms = $perrequest;
                $worst = $hash;
            }
        }
        if ($worst === null || $worstms < self::HTTP_WARNING_MS) {
            return;
        }
        $names = stats::route_names([$worst]);
        $route = $names[$worst] ?? $worst;
        $evidence[] = ['worstroutes', $route . ' (' . format_float($worstms, 0) . ' ms)'];
        $this->add(
            'plugin_http',
            $component,
            'warning',
            $grade,
            (int) round($row->httpms / max(1, $profiled) / 1000 * $requestsperday),
            ['name' => $name, 'component' => $component, 'ms' => format_float($worstms, 0), 'entry' => $entry,
                'route' => $route],
            $evidence,
            ['component' => $component]
        );
    }

    /**
     * Slow pages, pages with very many queries, pages with server errors and pages using a lot of memory.
     *
     * @param int $since Window start.
     * @param float $days Days covered.
     * @return void
     */
    protected function rule_pages(int $since, float $days): void {
        foreach (stats::routes($since, 200) as $hash => $route) {
            if ($route->requests < self::MIN_PAGE_REQUESTS) {
                continue;
            }
            $perday = $route->requests / $days;
            $top = stats::component_routes($since, $hash, null, 3);
            $owners = [];
            foreach ($top as $component => $row) {
                $owners[] = self::component_name($component);
            }
            $evidence = [
                ['requests', $route->requests],
                ['p50', format_float((float) $route->p50, 0) . ' ms'],
                ['p95', format_float((float) $route->p95, 0) . ' ms'],
                ['avgdbq', format_float($route->avgdbq, 0)],
                ['avgdbms', format_float($route->avgdbms, 0) . ' ms'],
                ['topowners', $owners ? implode(', ', $owners) : '-'],
            ];
            $a = ['route' => $route->route, 'p95' => format_float((float) $route->p95 / 1000, 1),
                'queries' => format_float($route->avgdbq, 0), 'owners' => $owners ? implode(', ', $owners) : '-'];
            $links = ['route' => $hash];

            if ($route->p95 !== null && $route->p95 >= self::SLOW_PAGE_MS) {
                $impact = (int) round($perday * max(0, $route->avgwall - 1000) / 1000);
                $this->add(
                    'slow_page',
                    $route->route,
                    $route->p95 >= self::VERY_SLOW_PAGE_MS ? 'critical' : 'warning',
                    'observed',
                    $impact,
                    $a,
                    $evidence,
                    $links
                );
            }
            if ($route->avgdbq >= self::HEAVY_QUERIES) {
                $impact = (int) round($perday * $route->avgdbms / 1000);
                $this->add('heavy_queries', $route->route, 'warning', 'possible', $impact, $a, $evidence, $links);
            }
            if ($route->errorrate >= self::ERROR_RATE) {
                $a['rate'] = format_float($route->errorrate * 100, 1);
                $this->add(
                    'server_errors',
                    $route->route,
                    'warning',
                    'observed',
                    0,
                    $a,
                    array_merge([['errors', $route->errors]], $evidence),
                    $links
                );
            }
            if ($route->memmax >= self::HIGH_MEMORY_KB) {
                $a['memory'] = display_size($route->memmax * 1024);
                $this->add(
                    'high_memory',
                    $route->route,
                    'info',
                    'observed',
                    0,
                    $a,
                    array_merge([['memmax', display_size($route->memmax * 1024)]], $evidence),
                    $links
                );
            }
        }
    }

    /**
     * Requests queuing behind other requests from the same user.
     *
     * @param int $since Window start.
     * @param float $days Days covered.
     * @param \stdClass $totals Site totals.
     * @return void
     */
    protected function rule_sessions(int $since, float $days, \stdClass $totals): void {
        if ($totals->requests < 500 || $totals->sesswaitrate < self::SESSION_WAIT_RATE) {
            return;
        }
        $routes = stats::routes($since, 200);
        uasort($routes, function ($a, $b) {
            return $b->sesswaitsum <=> $a->sesswaitsum;
        });
        $worst = [];
        foreach (array_slice($routes, 0, 3, true) as $route) {
            if ($route->sesswaitsum > 0) {
                $worst[] = $route->route;
            }
        }
        $this->add(
            'session_wait',
            'site',
            'warning',
            'observed',
            (int) round($totals->sesswaitsum / 1000 / $days),
            ['rate' => format_float($totals->sesswaitrate * 100, 1), 'routes' => implode(', ', $worst)],
            [['requests', $totals->requests], ['sesswaitrate', format_float($totals->sesswaitrate * 100, 1) . '%'],
            ['avgsesswait', format_float($totals->avgsesswait, 0) . ' ms'],
            ['worstroutes', implode(', ', $worst)]],
            []
        );
    }

    /**
     * Slow start-up of every request (configuration, caches and PHP set-up).
     *
     * @param \stdClass $totals Site totals.
     * @return void
     */
    protected function rule_startup(\stdClass $totals): void {
        if ($totals->requests < 200 || $totals->avgboot < self::SLOW_STARTUP_MS) {
            return;
        }
        $this->add(
            'slow_startup',
            'site',
            'warning',
            'possible',
            0,
            ['ms' => format_float($totals->avgboot, 0)],
            [['requests', $totals->requests], ['avgboot', format_float($totals->avgboot, 0) . ' ms']],
            []
        );
    }

    /**
     * Requests waiting in the web server before PHP starts (only when the server reports it).
     *
     * @param \stdClass $totals Site totals.
     * @return void
     */
    protected function rule_queue(\stdClass $totals): void {
        if ($totals->avgqueue === null || $totals->queuecount < 200 || $totals->avgqueue < self::QUEUE_MS) {
            return;
        }
        $this->add(
            'queue_time',
            'site',
            'warning',
            'observed',
            0,
            ['ms' => format_float($totals->avgqueue, 0)],
            [['requests', $totals->queuecount], ['avgqueue', format_float($totals->avgqueue, 0) . ' ms']],
            []
        );
    }

    /**
     * Speed Up reports on its own cost so administrators can trust it is light.
     *
     * @param \stdClass $totals Site totals.
     * @return void
     */
    protected function rule_self(\stdClass $totals): void {
        if ($totals->requests < 200 || $totals->avgoverhead < self::SELF_OVERHEAD_MS) {
            return;
        }
        $this->add(
            'self_overhead',
            'tool_speedup',
            'info',
            'observed',
            0,
            ['ms' => format_float($totals->avgoverhead, 2)],
            [['requests', $totals->requests], ['avgoverhead', format_float($totals->avgoverhead, 2) . ' ms']],
            []
        );
    }

    /**
     * Ad hoc task backlog, tasks in failure back-off and very long scheduled tasks.
     *
     * @param int $since Window start.
     * @return void
     */
    protected function rule_tasks(int $since): void {
        $queued = 0;
        $oldest = null;
        $biggest = [];
        foreach (stats::adhoc_queue() as $classname => $row) {
            $queued += (int) $row->queued;
            if ($row->oldest && ($oldest === null || $row->oldest < $oldest)) {
                $oldest = (int) $row->oldest;
            }
            if (count($biggest) < 3) {
                $biggest[] = $classname . ' (' . $row->queued . ')';
            }
            if ($row->faildelay > 0) {
                $this->add(
                    'failing_task',
                    $classname,
                    'warning',
                    'observed',
                    0,
                    ['task' => $classname, 'delay' => format_time((int) $row->faildelay)],
                    [['queued', $row->queued], ['faildelay', format_time((int) $row->faildelay)]],
                    []
                );
            }
        }
        $age = $oldest ? $this->now - $oldest : 0;
        if ($queued >= self::ADHOC_COUNT || $age >= self::ADHOC_AGE) {
            $this->add(
                'adhoc_backlog',
                'site',
                $age >= 6 * HOURSECS ? 'critical' : 'warning',
                'observed',
                0,
                ['count' => $queued, 'age' => format_time($age)],
                [['queued', $queued], ['oldest', format_time($age)], ['biggest', implode(', ', $biggest)]],
                []
            );
        }
        foreach (stats::failing_scheduled_tasks() as $task) {
            $this->add(
                'failing_task',
                $task->classname,
                'warning',
                'observed',
                0,
                ['task' => $task->classname, 'delay' => format_time((int) $task->faildelay)],
                [['faildelay', format_time((int) $task->faildelay)]],
                []
            );
        }
        foreach (stats::task_runs($since) as $classname => $task) {
            if ((int) $task->type === 0 && (float) $task->maxsecs >= self::SLOW_TASK_SECS) {
                $this->add(
                    'slow_task',
                    $classname,
                    'info',
                    'observed',
                    0,
                    ['task' => $classname, 'max' => format_time((int) round($task->maxsecs))],
                    [['runs', $task->runs], ['avgsecs', format_time((int) round($task->avgsecs))],
                    ['maxsecs', format_time((int) round($task->maxsecs))]],
                    []
                );
            }
        }
    }

    /**
     * PHP security releases the site is missing, and PHP, Moodle or database versions at or near end of life.
     *
     * @return void
     */
    protected function rule_software(): void {
        if (empty(settings::get('securitycheck')) || security::stale()) {
            return;
        }
        foreach (security::evaluate(null, $this->now) as $item) {
            $scope = $item['product'] . ' ' . $item['version'] . (!empty($item['sapi']) ? ' (' . $item['sapi'] . ')' : '');
            $a = ['name' => $item['name'], 'version' => $item['version'], 'eol' => (string) ($item['eol'] ?? ''),
                'fixes' => implode(', ', $item['securityfixes'] ?? []), 'distro' => (string) ($item['distro'] ?? ''),
                'latest' => (string) ($item['latestpatch'] ?? $item['latest'] ?? '')];
            $evidence = [['version', $item['version']]];
            if (!empty($item['sapi'])) {
                $evidence[] = ['sapi', $item['sapi']];
            }
            if (!empty($item['securityfixes'])) {
                $evidence[] = ['securityfixes', implode(', ', $item['securityfixes'])];
            }
            if (!empty($item['eol'])) {
                $evidence[] = ['eoldate', $item['eol']];
            }
            if (!empty($item['distro'])) {
                $evidence[] = ['distro', $item['distro']];
            }
            if ($item['status'] === 'vulnerable') {
                $rule = !empty($item['distro']) ? 'php_security_distro' : 'php_security';
                $this->add(
                    $rule,
                    $scope,
                    empty($item['distro']) ? 'critical' : 'warning',
                    $item['grade'],
                    0,
                    $a,
                    $evidence,
                    ['view' => 'security']
                );
            } else if ($item['status'] === 'eol' || $item['status'] === 'eolsoon') {
                $this->add(
                    'software_' . $item['status'],
                    $scope,
                    $item['status'] === 'eol' ? 'critical' : 'warning',
                    'strong',
                    0,
                    $a,
                    $evidence,
                    ['view' => 'security']
                );
            }
        }
    }

    /**
     * Data lost because the buffer overflowed (scheduled tasks not running).
     *
     * @return void
     */
    protected function rule_dropped(): void {
        $dropped = (int) get_config('tool_speedup', 'droppedbytes');
        if ($dropped > 0) {
            $this->add(
                'data_dropped',
                'tool_speedup',
                'warning',
                'observed',
                0,
                ['size' => display_size($dropped)],
                [['dropped', display_size($dropped)]],
                []
            );
        }
    }

    /**
     * Record a finding for this run.
     *
     * @param string $rule Rule name.
     * @param string $scope What the finding is about.
     * @param string $severity critical, warning or info.
     * @param string $grade Evidence grade.
     * @param int $impact Estimated user waiting time in seconds per day.
     * @param array $a Values for the finding's language strings.
     * @param array $evidence List of [label key, value].
     * @param array $links Drill-down targets.
     * @return void
     */
    protected function add(
        string $rule,
        string $scope,
        string $severity,
        string $grade,
        int $impact,
        array $a,
        array $evidence,
        array $links
    ): void {
        $scope = \core_text::substr($scope, 0, 250);
        $key = $rule . '|' . $scope;
        $this->findings[$key] = (object) [
            'rulename' => $rule,
            'scope' => $scope,
            'scopehash' => sha1($scope),
            'severity' => $severity,
            'grade' => $grade,
            'impact' => max(0, $impact),
            'data' => json_encode(
                ['a' => $a, 'evidence' => $evidence, 'links' => $links],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            ),
        ];
    }

    /**
     * Store findings: update existing ones, add new ones and mark ones no longer seen as resolved.
     *
     * @return void
     */
    protected function save(): void {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        $existing = [];
        foreach ($DB->get_records('tool_speedup_finding') as $row) {
            $existing[$row->rulename . '|' . $row->scopehash] = $row;
        }
        $seen = [];
        foreach ($this->findings as $finding) {
            $key = $finding->rulename . '|' . $finding->scopehash;
            $seen[$key] = true;
            if (isset($existing[$key])) {
                $row = $existing[$key];
                $row->severity = $finding->severity;
                $row->grade = $finding->grade;
                $row->impact = $finding->impact;
                $row->data = $finding->data;
                $row->scope = $finding->scope;
                $row->timeseen = $this->now;
                if ($row->status === 'resolved') {
                    $row->status = 'open';
                    $row->timemodified = $this->now;
                }
                $DB->update_record('tool_speedup_finding', $row);
            } else {
                $finding->status = 'open';
                $finding->timecreated = $this->now;
                $finding->timemodified = $this->now;
                $finding->timeseen = $this->now;
                $DB->insert_record('tool_speedup_finding', $finding);
            }
        }
        foreach ($existing as $key => $row) {
            if (!isset($seen[$key]) && $row->status === 'open') {
                $row->status = 'resolved';
                $row->timemodified = $this->now;
                $DB->update_record('tool_speedup_finding', $row);
            }
        }
        $transaction->allow_commit();
        set_config('lastanalysis', $this->now, 'tool_speedup');
    }

    /**
     * Human readable component name.
     *
     * @param string $component Frankenstyle component.
     * @return string
     */
    public static function component_name(string $component): string {
        if ($component === 'core' || component_map::is_core($component)) {
            return get_string('corecomponent', 'tool_speedup', $component);
        }
        $manager = \core_plugin_manager::instance();
        $info = $manager->get_plugin_info($component);
        if ($info) {
            $name = (string) $info->displayname;
            return $name !== '' ? $name . ' (' . $component . ')' : $component;
        }
        return $component;
    }

    /**
     * Whether a component is a standard plugin shipped with Moodle.
     *
     * @param string $component Component.
     * @return bool
     */
    public static function is_standard(string $component): bool {
        $info = \core_plugin_manager::instance()->get_plugin_info($component);
        return $info ? (bool) $info->is_standard() : false;
    }

    /**
     * Text describing how a component's time splits between database, external calls and code.
     *
     * @param \stdClass $row Component row.
     * @return string
     */
    public static function split_text(\stdClass $row): string {
        $own = max(1, (float) $row->ownms);
        $parts = [];
        foreach (['db', 'http', 'cache', 'file', 'sess', 'cpu'] as $resource) {
            $share = (float) $row->{$resource . 'ms'} / $own * 100;
            if ($share >= 1) {
                $parts[] = get_string('resource_' . $resource, 'tool_speedup') . ' ' . format_float($share, 0) . '%';
            }
        }
        return $parts ? implode(', ', $parts) : '-';
    }
}
