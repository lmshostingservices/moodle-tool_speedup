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
 * Read-only queries over Speed Up's statistics, shared by the analyser and the reports.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class stats {
    /** @var string[] Fields summed per route. */
    public const ROUTE_SUMS = ['requests', 'errors', 'wallsum', 'cpusum', 'bootsum', 'dbqsum', 'dbwsum', 'dbmssum',
        'sesswaitsum', 'sesswaitslow', 'sessheldsum', 'memsum', 'queuesum', 'queuecount', 'overheadsum'];

    /**
     * Site-wide totals since a time.
     *
     * @param int $since Unix time.
     * @return \stdClass Totals plus p50, p95 and averages.
     */
    public static function totals(int $since): \stdClass {
        return self::cached('totals', [$since], function () use ($since) {
            global $DB;
            $select = implode(', ', array_map(function ($field) {
                return "COALESCE(SUM($field), 0) AS $field";
            }, self::ROUTE_SUMS));
            // The site-wide row (one per hour) holds the totals, found through the route hash index.
            $params = ['since' => $since, 'site' => aggregator::SITE_HASH];
            $sql = "SELECT $select, COALESCE(MAX(wallmax), 0) AS wallmax,
                COALESCE(MAX(memmax), 0) AS memmax, MIN(period) AS firstperiod
                FROM {tool_speedup_route}
                WHERE routehash = :site AND period >= :since";
            $totals = $DB->get_record_sql($sql, $params);
            $hist = histogram::empty();
            $rs = $DB->get_recordset_select(
                'tool_speedup_route',
                'routehash = :site AND period >= :since',
                $params,
                '',
                'id, hist'
            );
            foreach ($rs as $row) {
                $hist = histogram::merge($hist, histogram::parse($row->hist));
            }
            $rs->close();
            $sql = 'SELECT COUNT(DISTINCT routehash) FROM {tool_speedup_route}
                WHERE period >= :since AND routehash <> :site';
            $totals->routes = (int) $DB->get_field_sql($sql, $params);
            return self::derive($totals, $hist);
        });
    }

    /**
     * Route hashes seen in the last week, cached for an hour so the minute-by-minute task does not scan the table.
     *
     * @return array hash => true
     */
    public static function known_routes(): array {
        $load = function () {
            global $DB;
            return array_flip($DB->get_fieldset_sql(
                'SELECT DISTINCT routehash FROM {tool_speedup_route} WHERE period >= ?',
                [time() - 7 * DAYSECS]
            ));
        };
        if (defined('PHPUNIT_TEST') && PHPUNIT_TEST) {
            return $load();
        }
        try {
            $cache = \cache::make('tool_speedup', 'reports');
            $key = 'knownroutes_' . floor(time() / HOURSECS);
            $known = $cache->get($key);
            if ($known === false) {
                $known = $load();
                $cache->set($key, $known);
            }
            return $known;
        } catch (\Throwable $e) {
            return $load();
        }
    }

    /**
     * Run a report query through the reports cache.
     *
     * Results are kept until new data has been processed (the key includes the last processing time),
     * so busy admin pages do not re-read large statistics tables on every view.
     *
     * @param string $name Query name.
     * @param array $args Arguments.
     * @param callable $compute Computes the result.
     * @return mixed
     */
    public static function cached(string $name, array $args, callable $compute) {
        if (defined('PHPUNIT_TEST') && PHPUNIT_TEST) {
            return $compute();
        }
        try {
            $cache = \cache::make('tool_speedup', 'reports');
            global $CFG;
            // The key changes when new data arrives and when plugins are installed or removed.
            $parts = [json_encode($args), (int) get_config('tool_speedup', 'lastprocess'),
                (int) get_config('tool_speedup', 'lastanalysis'), $CFG->allversionshash ?? '',
                (int) get_config('tool_speedup', 'resettime')];
            $key = $name . '_' . sha1(implode('|', $parts));
            $value = $cache->get($key);
            if ($value !== false) {
                return $value;
            }
            $value = $compute();
            $cache->set($key, $value);
            return $value;
        } catch (\Throwable $e) {
            return $compute();
        }
    }

    /**
     * Add averages and percentiles to a row of sums.
     *
     * @param \stdClass $row Row with summed fields.
     * @param int[] $hist Histogram.
     * @return \stdClass
     */
    protected static function derive(\stdClass $row, array $hist): \stdClass {
        $requests = max(0, (int) $row->requests);
        $row->p50 = histogram::percentile($hist, 50, (float) ($row->wallmax ?? 0));
        $row->p95 = histogram::percentile($hist, 95, (float) ($row->wallmax ?? 0));
        $row->avgwall = $requests ? $row->wallsum / $requests : 0;
        $row->avgdbq = $requests ? $row->dbqsum / $requests : 0;
        $row->avgdbms = $requests ? $row->dbmssum / $requests : 0;
        $row->avgboot = $requests ? $row->bootsum / $requests : 0;
        $row->avgcpu = $requests ? $row->cpusum / $requests : 0;
        $row->avgsesswait = $requests ? $row->sesswaitsum / $requests : 0;
        $row->avgmem = $requests ? $row->memsum / $requests : 0;
        $row->avgoverhead = $requests ? $row->overheadsum / $requests / 1000 : 0;
        $row->errorrate = $requests ? $row->errors / $requests : 0;
        $row->sesswaitrate = $requests ? $row->sesswaitslow / $requests : 0;
        $row->avgqueue = $row->queuecount ? $row->queuesum / $row->queuecount : null;
        $row->hist = $hist;
        return $row;
    }

    /**
     * Per-page statistics since a time, busiest by total time first.
     *
     * @param int $since Unix time.
     * @param int $limit Maximum pages.
     * @param string|null $routehash Only this page.
     * @return \stdClass[] Keyed by route hash.
     */
    public static function routes(int $since, int $limit = 50, ?string $routehash = null): array {
        return self::cached('routes', [$since, $limit, $routehash], function () use ($since, $limit, $routehash) {
            return self::routes_uncached($since, $limit, $routehash);
        });
    }

    /**
     * Per-page statistics, without the cache.
     *
     * @param int $since Unix time.
     * @param int $limit Maximum pages.
     * @param string|null $routehash Only this page.
     * @return \stdClass[]
     */
    protected static function routes_uncached(int $since, int $limit, ?string $routehash): array {
        global $DB;
        $select = implode(', ', array_map(function ($field) {
            return "SUM($field) AS $field";
        }, self::ROUTE_SUMS));
        $where = 'period >= :since AND routehash <> :site';
        $params = ['since' => $since, 'site' => aggregator::SITE_HASH];
        if ($routehash !== null) {
            $where .= ' AND routehash = :routehash';
            $params['routehash'] = $routehash;
        }
        $sql = "SELECT routehash, MAX(route) AS route, $select, MAX(wallmax) AS wallmax,
            MAX(memmax) AS memmax
            FROM {tool_speedup_route}
            WHERE $where
            GROUP BY routehash
            ORDER BY SUM(wallsum) DESC";
        $rows = $DB->get_records_sql($sql, $params, 0, $limit);
        if (!$rows) {
            return [];
        }
        $hists = [];
        [$insql, $inparams] = $DB->get_in_or_equal(array_keys($rows), SQL_PARAMS_NAMED);
        $rs = $DB->get_recordset_select(
            'tool_speedup_route',
            "period >= :since AND routehash $insql",
            ['since' => $since] + $inparams,
            '',
            'id, routehash, hist'
        );
        foreach ($rs as $row) {
            $hists[$row->routehash] = histogram::merge($hists[$row->routehash] ?? histogram::empty(), histogram::parse($row->hist));
        }
        $rs->close();
        foreach ($rows as $hash => $row) {
            $rows[$hash] = self::derive($row, $hists[$hash] ?? histogram::empty());
        }
        return $rows;
    }

    /**
     * Number of distinct days with data since a time (at least 1 when there is any data).
     *
     * @param int $since Unix time.
     * @return float
     */
    public static function days_covered(int $since): float {
        global $DB;
        $range = $DB->get_record_sql(
            'SELECT MIN(period) AS first, MAX(period) AS last FROM {tool_speedup_route} WHERE routehash = ? AND period >= ?',
            [aggregator::SITE_HASH, $since]
        );
        if (empty($range->first)) {
            return 0.0;
        }
        return max(1.0 / 24, ((int) $range->last - (int) $range->first + HOURSECS) / DAYSECS);
    }

    /**
     * Time per component since a time, largest owned time first.
     *
     * @param int $since Unix time.
     * @return array ['total' => stdClass|null, 'components' => stdClass[]]
     */
    public static function components(int $since): array {
        return self::cached('components', [$since], function () use ($since) {
            return self::components_uncached($since);
        });
    }

    /**
     * Component totals, without the cache.
     *
     * @param int $since Unix time.
     * @return array
     */
    protected static function components_uncached(int $since): array {
        global $DB;
        $sql = "SELECT component, SUM(profiled) AS profiled, SUM(ownms) AS ownms, SUM(inclms) AS inclms,
            SUM(dbms) AS dbms, SUM(httpms) AS httpms, SUM(cachems) AS cachems,
            SUM(filems) AS filems, SUM(sessms) AS sessms, SUM(cpums) AS cpums
            FROM {tool_speedup_comp}
            WHERE period >= ?
            GROUP BY component
            ORDER BY SUM(ownms) DESC";
        $rows = $DB->get_records_sql($sql, [$since]);
        $total = $rows['_total'] ?? null;
        unset($rows['_total']);
        // Plugins that have been uninstalled no longer appear.
        foreach (array_keys($rows) as $component) {
            if (!component_map::is_installed($component)) {
                unset($rows[$component]);
            }
        }
        $profiled = $total ? max(1, (int) $total->profiled) : 0;
        foreach ($rows as $row) {
            $row->perrequest = $profiled ? $row->ownms / $profiled : 0;
            $row->whenused = $row->profiled ? $row->ownms / $row->profiled : 0;
            $row->share = ($total && $total->ownms > 0) ? $row->ownms / $total->ownms : 0;
            $row->presence = $profiled ? $row->profiled / $profiled : 0;
        }
        return ['total' => $total, 'components' => $rows];
    }

    /**
     * Most common entry points for a component since a time.
     *
     * @param int $since Unix time.
     * @param string $component Component.
     * @param int $limit Maximum entries.
     * @return array Label => ms.
     */
    public static function entries(int $since, string $component, int $limit = 5): array {
        global $DB;
        $entries = [];
        $rs = $DB->get_recordset_select(
            'tool_speedup_comp',
            'period >= ? AND component = ?',
            [$since, $component],
            '',
            'id, entries'
        );
        foreach ($rs as $row) {
            foreach ((json_decode((string) $row->entries, true) ?: []) as $label => $ms) {
                $entries[$label] = ($entries[$label] ?? 0) + (int) $ms;
            }
        }
        $rs->close();
        arsort($entries);
        return array_slice($entries, 0, $limit, true);
    }

    /**
     * Components that own the most time on one page, or pages where one component owns the most time.
     *
     * @param int $since Unix time.
     * @param string|null $routehash Limit to a page.
     * @param string|null $component Limit to a component.
     * @param int $limit Maximum rows.
     * @return \stdClass[]
     */
    public static function component_routes(
        int $since,
        ?string $routehash = null,
        ?string $component = null,
        int $limit = 10
    ): array {
        global $DB;
        $day = $since - ($since % DAYSECS);
        $where = 'cr.period >= :since';
        $params = ['since' => $day];
        if ($routehash !== null) {
            $where .= ' AND cr.routehash = :routehash';
            $params['routehash'] = $routehash;
        }
        if ($component !== null) {
            $where .= ' AND cr.component = :component';
            $params['component'] = $component;
        } else {
            $where .= " AND cr.component <> '_total'";
        }
        $groupby = $routehash !== null ? 'cr.component' : 'cr.routehash';
        $sql = "SELECT $groupby AS id, SUM(cr.profiled) AS profiled, SUM(cr.ownms) AS ownms,
                       SUM(cr.dbms) AS dbms, SUM(cr.httpms) AS httpms
                  FROM {tool_speedup_comproute} cr
                 WHERE $where
              GROUP BY $groupby
              ORDER BY SUM(cr.ownms) DESC";
        $rows = $DB->get_records_sql($sql, $params, 0, $limit + 5);
        if ($routehash !== null) {
            foreach (array_keys($rows) as $id) {
                if (!component_map::is_installed((string) $id)) {
                    unset($rows[$id]);
                }
            }
        }
        return array_slice($rows, 0, $limit, true);
    }

    /**
     * Total profiled requests and time on a page, used to turn component time into a per-request figure.
     *
     * @param int $since Unix time.
     * @param string $routehash Page.
     * @return \stdClass|null
     */
    public static function route_profile_total(int $since, string $routehash): ?\stdClass {
        global $DB;
        $day = $since - ($since % DAYSECS);
        $sql = "SELECT SUM(profiled) AS profiled, SUM(ownms) AS ownms
            FROM {tool_speedup_comproute}
            WHERE period >= ? AND routehash = ? AND component = '_total'";
        $row = $DB->get_record_sql($sql, [$day, $routehash]);
        return ($row && $row->profiled) ? $row : null;
    }

    /**
     * Route names for a list of route hashes.
     *
     * @param string[] $hashes Route hashes.
     * @return array hash => route
     */
    public static function route_names(array $hashes): array {
        global $DB;
        if (!$hashes) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_values(array_unique($hashes)));
        $sql = "SELECT routehash, MAX(route) FROM {tool_speedup_route}
            WHERE routehash $insql GROUP BY routehash";
        return $DB->get_records_sql_menu($sql, $params);
    }

    /**
     * Scheduled and ad hoc task run statistics from Moodle's task log.
     *
     * @param int $since Unix time.
     * @return \stdClass[] Keyed by class name.
     */
    public static function task_runs(int $since): array {
        $rows = self::cached('taskruns', [$since], function () use ($since) {
            return self::task_runs_uncached($since);
        });
        // Tasks of plugins that have been uninstalled no longer appear.
        return array_filter($rows, function ($row, $classname) {
            return component_map::task_exists((string) $classname);
        }, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Task run statistics, without the cache.
     *
     * @param int $since Unix time.
     * @return \stdClass[]
     */
    protected static function task_runs_uncached(int $since): array {
        global $DB;
        $sql = "SELECT classname, MAX(component) AS component, MAX(type) AS type, COUNT(1) AS runs,
            SUM(CASE WHEN result <> 0 THEN 1 ELSE 0 END) AS failures,
            AVG(timeend - timestart) AS avgsecs, MAX(timeend - timestart) AS maxsecs,
            SUM(timeend - timestart) AS totalsecs, AVG(dbreads + dbwrites) AS avgqueries,
            MAX(timestart) AS lastrun
            FROM {task_log}
            WHERE timestart >= ?
            GROUP BY classname
            ORDER BY SUM(timeend - timestart) DESC";
        return $DB->get_records_sql($sql, [$since], 0, 100);
    }

    /**
     * Ad hoc task queue grouped by class.
     *
     * @return \stdClass[] Keyed by class name.
     */
    public static function adhoc_queue(): array {
        global $DB;
        $sql = "SELECT classname, MAX(component) AS component, COUNT(1) AS queued,
            MIN(nextruntime) AS oldest, MAX(faildelay) AS faildelay,
            SUM(CASE WHEN timestarted IS NOT NULL AND timestarted > 0 THEN 1 ELSE 0 END) AS running
            FROM {task_adhoc}
            WHERE nextruntime <= :now
            GROUP BY classname
            ORDER BY COUNT(1) DESC";
        $rows = $DB->get_records_sql($sql, ['now' => time()], 0, 100);
        // Tasks left behind by plugins that have been uninstalled can never run; they are not shown.
        return array_filter($rows, function ($row, $classname) {
            return component_map::task_exists((string) $classname);
        }, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Scheduled tasks currently in a failure back-off.
     *
     * @return \stdClass[]
     */
    public static function failing_scheduled_tasks(): array {
        global $DB;
        $rows = $DB->get_records_select(
            'task_scheduled',
            'faildelay > 0 AND disabled = 0',
            [],
            'faildelay DESC',
            'id, classname, component, faildelay, lastruntime'
        );
        return array_filter($rows, function ($row) {
            return component_map::task_exists((string) $row->classname);
        });
    }
}
