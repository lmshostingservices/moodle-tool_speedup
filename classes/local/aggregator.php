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
 * Folds buffered request measurements into hourly and daily statistics.
 *
 * Runs only inside the scheduled task, never during a user request.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class aggregator {
    /** @var int Most samples kept from one batch. */
    public const MAX_SAMPLES = 2000;

    /** @var int Most profiles kept from one batch. */
    public const MAX_PROFILES = 100;

    /** @var int Most profiles kept per page in one batch. */
    public const MAX_PROFILES_PER_ROUTE = 3;

    /** @var array Hourly route rows being built. */
    protected $routes = [];

    /** @var array Hourly component rows being built. */
    protected $comps = [];

    /** @var array Daily component-per-route rows being built. */
    protected $comproutes = [];

    /** @var array Samples to insert, each with an optional 'profile' row. */
    protected $samples = [];

    /** @var array Profiles kept per route in this batch. */
    protected $profilecount = [];

    /** @var int Profiles kept in this batch. */
    protected $profiles = 0;

    /** @var attribution|null Lazily created attribution helper. */
    protected $attribution = null;

    /** @var int Records added since the last flush. */
    protected $count = 0;

    /** @var string User group of the site-wide row kept for every hour. */
    public const SITE_GROUP = 'site';

    /** @var string Route name of the site-wide row. */
    public const SITE_ROUTE = '_site';

    /** @var string Route hash of the site-wide row (sha1 of SITE_ROUTE). */
    public const SITE_HASH = '1fe50ddc80e696b120b812e37f68c6ca7752f64e';

    /** @var int Most new pages accepted in one batch; the rest are grouped so made-up names cannot flood the tables. */
    public const MAX_NEW_ROUTES = 300;

    /** @var array|null Installed web service function names. */
    protected $functions = null;

    /** @var array|null Route hashes already known. */
    protected $knownroutes = null;

    /** @var int New routes accepted in this batch. */
    protected $newroutes = 0;

    /**
     * Add one buffered record.
     *
     * @param array $record Record as produced by {@see recorder}.
     * @return void
     */
    public function add(array $record): void {
        $time = (int) $record['t'];
        $hour = $time - ($time % HOURSECS);
        $day = $time - ($time % DAYSECS);
        $route = $this->normalise_route((string) $record['r'], (int) ($record['c'] ?? 0));
        $hash = sha1($route);
        $group = ($record['g'] ?? '') === 'guest' ? 'guest' : 'user';
        $wall = max(0.0, (float) $record['w']);
        // When only a share of requests is recorded, each record stands for several requests.
        $rate = isset($record['rr']) ? max(0.01, min(1.0, (float) $record['rr'])) : 1.0;
        $weight = (int) max(1, round(1 / $rate));
        $this->count++;

        // Each record counts towards its page and towards one site-wide row per hour, so totals and trends
        // read a few hundred rows instead of every page's rows.
        foreach ([[$hash, $route, $group], [self::SITE_HASH, self::SITE_ROUTE, self::SITE_GROUP]] as [$rhash, $rroute, $rgroup]) {
            $key = $hour . '|' . $rhash . '|' . $rgroup;
            if (!isset($this->routes[$key])) {
                $this->routes[$key] = [
                    'period' => $hour, 'routehash' => $rhash, 'route' => $rroute, 'usergroup' => $rgroup,
                    'requests' => 0, 'errors' => 0, 'wallsum' => 0.0, 'wallmax' => 0.0, 'cpusum' => 0.0,
                    'bootsum' => 0.0, 'dbqsum' => 0, 'dbwsum' => 0, 'dbmssum' => 0.0, 'sesswaitsum' => 0.0,
                    'sesswaitslow' => 0, 'sessheldsum' => 0.0, 'memmax' => 0, 'memsum' => 0, 'queuesum' => 0.0,
                    'queuecount' => 0, 'overheadsum' => 0, 'hist' => histogram::empty(),
                ];
            }
            $row = &$this->routes[$key];
            $row['requests'] += $weight;
            $row['errors'] += ((int) ($record['c'] ?? 0) >= 500) ? $weight : 0;
            $row['wallsum'] += $wall * $weight;
            $row['wallmax'] = max($row['wallmax'], $wall);
            $row['cpusum'] += (float) ($record['u'] ?? 0) * $weight;
            $row['bootsum'] += (float) ($record['b'] ?? 0) * $weight;
            $row['dbqsum'] += ((int) ($record['q'] ?? 0) + (int) ($record['qw'] ?? 0)) * $weight;
            $row['dbwsum'] += (int) ($record['qw'] ?? 0) * $weight;
            $row['dbmssum'] += (float) ($record['d'] ?? 0) * $weight;
            $row['sesswaitsum'] += (float) ($record['sw'] ?? 0) * $weight;
            $row['sesswaitslow'] += ((float) ($record['sw'] ?? 0) > 500) ? $weight : 0;
            $row['sessheldsum'] += (float) ($record['sh'] ?? 0) * $weight;
            $row['memmax'] = max($row['memmax'], (int) ($record['m'] ?? 0));
            $row['memsum'] += (int) ($record['m'] ?? 0) * $weight;
            if (isset($record['qt'])) {
                $row['queuesum'] += (float) $record['qt'] * $weight;
                $row['queuecount'] += $weight;
            }
            $row['overheadsum'] += (int) ($record['o'] ?? 0) * $weight;
            $row['hist'][histogram::bucket($wall)] += $weight;
            unset($row);
        }

        $profile = (isset($record['p']) && is_array($record['p'])) ? $record['p'] : null;
        if ($profile !== null) {
            $this->add_profile($hour, $day, $hash, $profile);
        }

        $slow = $wall >= (float) settings::get('slowms');
        if (($slow || $profile !== null) && count($this->samples) < self::MAX_SAMPLES) {
            $sample = [
                'timecreated' => $time, 'routehash' => $hash, 'route' => $route, 'usergroup' => $group,
                'httpcode' => (int) ($record['c'] ?? 0), 'wallms' => (int) round($wall),
                'cpums' => (int) round((float) ($record['u'] ?? 0)), 'bootms' => (int) round((float) ($record['b'] ?? 0)),
                'dbq' => (int) ($record['q'] ?? 0) + (int) ($record['qw'] ?? 0),
                'dbms' => (int) round((float) ($record['d'] ?? 0)), 'sesswaitms' => (int) round((float) ($record['sw'] ?? 0)),
                'sessheldms' => (int) round((float) ($record['sh'] ?? 0)), 'memkb' => (int) ($record['m'] ?? 0),
                'profile' => null,
            ];
            if (
                $profile !== null && $this->profiles < self::MAX_PROFILES
                    && ($this->profilecount[$hash] ?? 0) < self::MAX_PROFILES_PER_ROUTE
            ) {
                $encoded = base64_encode(gzcompress(json_encode($profile), 6));
                $sample['profile'] = ['timecreated' => $time, 'routehash' => $hash, 'route' => $route,
                    'wallms' => (int) round($wall), 'data' => $encoded];
                $this->profiles++;
                $this->profilecount[$hash] = ($this->profilecount[$hash] ?? 0) + 1;
            }
            $this->samples[] = $sample;
        }
    }

    /**
     * Clean a route and keep the number of distinct routes bounded.
     *
     * Web service function names in a route are checked against the installed functions, requests that
     * failed with 404 are grouped under their script, and after a batch has accepted
     * {@see self::MAX_NEW_ROUTES} new pages, further new pages are grouped under their script.
     *
     * @param string $route Route from the buffer.
     * @param int $code HTTP status.
     * @return string
     */
    protected function normalise_route(string $route, int $code): string {
        $route = \core_text::substr(preg_replace('~[^A-Za-z0-9_./?=,#-]~', '', $route), 0, 250);
        $script = preg_replace('~[?#].*$~', '', $route);
        if ($route === '' || $script === '') {
            return '/unknown';
        }
        if ($code === 404) {
            return $script;
        }
        if (preg_match('~^(.*\?(?:info|wsfunction)=)(.*)$~', $route, $m)) {
            $names = array_filter(explode(',', $m[2]));
            foreach ($names as $name) {
                if (!$this->is_function($name)) {
                    return $script . '?' . (strpos($m[1], 'info=') !== false ? 'info' : 'wsfunction') . '=other';
                }
            }
        }
        if ($route === $script) {
            return $route;
        }
        if ($this->knownroutes === null) {
            $this->knownroutes = stats::known_routes();
        }
        $hash = sha1($route);
        if (!isset($this->knownroutes[$hash])) {
            if ($this->newroutes >= self::MAX_NEW_ROUTES) {
                return $script;
            }
            $this->newroutes++;
            $this->knownroutes[$hash] = true;
        }
        return $route;
    }

    /**
     * Whether a name is an installed web service function.
     *
     * @param string $name Function name.
     * @return bool
     */
    protected function is_function(string $name): bool {
        global $DB;
        if ($this->functions === null) {
            $this->functions = array_flip($DB->get_fieldset_select('external_functions', 'name', '1 = 1'));
        }
        return isset($this->functions[$name]);
    }

    /**
     * Attribute a profile to components and add it to the hourly and daily totals.
     *
     * @param int $hour Start of the hour.
     * @param int $day Start of the day.
     * @param string $hash Route hash.
     * @param array $profile Compacted profile.
     * @return void
     */
    protected function add_profile(int $hour, int $day, string $hash, array $profile): void {
        if ($this->attribution === null) {
            $this->attribution = new attribution(new component_map());
        }
        $result = $this->attribution->attribute($profile);
        $total = (float) ($result['_total'] ?? 0);
        unset($result['_total']);

        $this->add_comp($hour, '_total', ['own' => $total, 'incl' => $total]);
        $this->add_comproute($day, $hash, '_total', ['own' => $total]);
        foreach ($result as $component => $values) {
            $this->add_comp($hour, $component, $values);
            if ($values['own'] > 0) {
                $this->add_comproute($day, $hash, $component, $values);
            }
        }
    }

    /**
     * Add values to an hourly component row.
     *
     * @param int $hour Start of the hour.
     * @param string $component Component.
     * @param array $values Attributed values.
     * @return void
     */
    protected function add_comp(int $hour, string $component, array $values): void {
        $key = $hour . '|' . $component;
        if (!isset($this->comps[$key])) {
            $this->comps[$key] = ['period' => $hour, 'component' => $component, 'profiled' => 0, 'ownms' => 0.0,
                'inclms' => 0.0, 'dbms' => 0.0, 'httpms' => 0.0, 'cachems' => 0.0, 'filems' => 0.0, 'sessms' => 0.0,
                'cpums' => 0.0, 'entries' => []];
        }
        $row = &$this->comps[$key];
        $row['profiled']++;
        $row['ownms'] += (float) ($values['own'] ?? 0);
        $row['inclms'] += (float) ($values['incl'] ?? 0);
        foreach (attribution::RESOURCES as $resource) {
            $row[$resource . 'ms'] += (float) ($values[$resource] ?? 0);
        }
        foreach (($values['entries'] ?? []) as $label => $ms) {
            $row['entries'][$label] = ($row['entries'][$label] ?? 0) + $ms;
        }
        unset($row);
    }

    /**
     * Add values to a daily component-per-route row.
     *
     * @param int $day Start of the day.
     * @param string $hash Route hash.
     * @param string $component Component.
     * @param array $values Attributed values.
     * @return void
     */
    protected function add_comproute(int $day, string $hash, string $component, array $values): void {
        $key = $day . '|' . $hash . '|' . $component;
        if (!isset($this->comproutes[$key])) {
            $this->comproutes[$key] = ['period' => $day, 'routehash' => $hash, 'component' => $component,
                'profiled' => 0, 'ownms' => 0.0, 'dbms' => 0.0, 'httpms' => 0.0];
        }
        $this->comproutes[$key]['profiled']++;
        $this->comproutes[$key]['ownms'] += (float) ($values['own'] ?? 0);
        $this->comproutes[$key]['dbms'] += (float) ($values['db'] ?? 0);
        $this->comproutes[$key]['httpms'] += (float) ($values['http'] ?? 0);
    }

    /**
     * Number of records added since the last flush.
     *
     * @return int
     */
    public function pending(): int {
        return $this->count;
    }

    /**
     * Write everything collected so far to the database in one transaction.
     *
     * @return void
     */
    public function flush(): void {
        global $DB;
        if ($this->count === 0) {
            return;
        }
        $transaction = $DB->start_delegated_transaction();

        // Existing rows are loaded with one query per table, new rows are inserted in bulk, and each
        // existing row is updated once per run, so the query count no longer grows with the number of files.
        $sums = ['requests', 'errors', 'wallsum', 'cpusum', 'bootsum', 'dbqsum', 'dbwsum', 'dbmssum',
            'sesswaitsum', 'sesswaitslow', 'sessheldsum', 'memsum', 'queuesum', 'queuecount', 'overheadsum'];
        $existing = $this->load('tool_speedup_route', $this->routes, function ($r) {
            return $r->period . '|' . $r->routehash . '|' . $r->usergroup;
        });
        $inserts = [];
        foreach ($this->routes as $key => $row) {
            if (isset($existing[$key])) {
                $old = $existing[$key];
                foreach ($sums as $field) {
                    $old->$field = (int) $old->$field + (int) round($row[$field]);
                }
                $old->wallmax = max((int) $old->wallmax, (int) round($row['wallmax']));
                $old->memmax = max((int) $old->memmax, (int) $row['memmax']);
                $old->hist = histogram::format(histogram::merge(histogram::parse($old->hist), $row['hist']));
                $DB->update_record('tool_speedup_route', $old);
            } else {
                $record = self::ints($row);
                $record->hist = histogram::format($row['hist']);
                $inserts[] = $record;
            }
        }
        $DB->insert_records('tool_speedup_route', $inserts);

        $existing = $this->load('tool_speedup_comp', $this->comps, function ($r) {
            return $r->period . '|' . $r->component;
        });
        $inserts = [];
        foreach ($this->comps as $key => $row) {
            $entries = $row['entries'];
            if (isset($existing[$key])) {
                $old = $existing[$key];
                foreach (['profiled', 'ownms', 'inclms', 'dbms', 'httpms', 'cachems', 'filems', 'sessms', 'cpums'] as $field) {
                    $old->$field = (int) $old->$field + (int) round($row[$field]);
                }
                foreach ((json_decode((string) $old->entries, true) ?: []) as $label => $ms) {
                    $entries[$label] = ($entries[$label] ?? 0) + $ms;
                }
                $old->entries = self::top_entries($entries);
                $DB->update_record('tool_speedup_comp', $old);
            } else {
                $record = self::ints($row);
                $record->entries = self::top_entries($entries);
                $inserts[] = $record;
            }
        }
        $DB->insert_records('tool_speedup_comp', $inserts);

        $existing = $this->load('tool_speedup_comproute', $this->comproutes, function ($r) {
            return $r->period . '|' . $r->routehash . '|' . $r->component;
        });
        $inserts = [];
        foreach ($this->comproutes as $key => $row) {
            if (isset($existing[$key])) {
                $old = $existing[$key];
                foreach (['profiled', 'ownms', 'dbms', 'httpms'] as $field) {
                    $old->$field = (int) $old->$field + (int) round($row[$field]);
                }
                $DB->update_record('tool_speedup_comproute', $old);
            } else {
                $inserts[] = self::ints($row);
            }
        }
        $DB->insert_records('tool_speedup_comproute', $inserts);

        foreach ($this->samples as $sample) {
            $profile = $sample['profile'];
            unset($sample['profile']);
            $sample['profileid'] = $profile ? $DB->insert_record('tool_speedup_profile', (object) $profile) : null;
            $DB->insert_record('tool_speedup_sample', (object) $sample);
        }

        $transaction->allow_commit();
        $this->routes = [];
        $this->comps = [];
        $this->comproutes = [];
        $this->samples = [];
        $this->count = 0;
    }

    /**
     * Load the existing rows for the periods being written, keyed like the pending rows.
     *
     * @param string $table Table.
     * @param array $pending Pending rows.
     * @param callable $key Builds the key of a database row.
     * @return \stdClass[]
     */
    protected function load(string $table, array $pending, callable $key): array {
        global $DB;
        if (!$pending) {
            return [];
        }
        $periods = array_values(array_unique(array_column($pending, 'period')));
        [$in, $params] = $DB->get_in_or_equal($periods);
        $rows = [];
        foreach ($DB->get_recordset_select($table, "period $in", $params) as $row) {
            $k = $key($row);
            if (isset($pending[$k])) {
                $rows[$k] = $row;
            }
        }
        return $rows;
    }

    /**
     * A pending row as a record with whole numbers.
     *
     * @param array $row Row.
     * @return \stdClass
     */
    protected static function ints(array $row): \stdClass {
        return (object) array_map(function ($value) {
            return is_float($value) ? (int) round($value) : $value;
        }, $row);
    }

    /**
     * Keep the ten largest entry points as JSON.
     *
     * @param array $entries Label => ms.
     * @return string
     */
    protected static function top_entries(array $entries): string {
        arsort($entries);
        $entries = array_slice($entries, 0, 10, true);
        return json_encode(array_map(function ($ms) {
            return (int) round($ms);
        }, $entries), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
