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
 * Quick Check: a short set of safe, bounded measurements of the site's infrastructure.
 *
 * Each probe reports a typical value (median) and a slow value (95th percentile) per operation, so
 * results mean the same thing on every site. Nothing is written outside Speed Up's own table and
 * its own uniquely named temporary files, which are always removed.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class quickcheck {
    /** @var int Database reads per run. */
    public const DB_READS = 100;

    /** @var int Database write transactions per run. */
    public const DB_WRITES = 20;

    /** @var int File operations per folder. */
    public const FILE_OPS = 10;

    /** @var int Cache operations per run. */
    public const CACHE_OPS = 50;

    /** @var int Web requests per run. */
    public const HTTP_RUNS = 3;

    /** @var int Most redirects followed. */
    public const MAX_REDIRECTS = 5;

    /** @var array Thresholds per probe: [good below, fair below] in ms. */
    public const THRESHOLDS = [
        'dbread' => [0.5, 2],
        'dbwrite' => [5, 20],
        'storage' => [5, 25],
        'cache' => [1, 5],
        'http' => [500, 1500],
    ];

    /** @var int Most seconds the web server test may take in total. */
    public const HTTP_BUDGET = 20;

    /** @var int Seconds after which remaining probes are skipped, so a slow server is never kept busy. */
    public const BUDGET = 60;

    /** @var float|null Start of the current run. */
    protected $started = null;

    /**
     * Run all probes. The caller must hold the Quick Check lock.
     *
     * @return array Results.
     */
    public function run(): array {
        \core_php_time_limit::raise(self::BUDGET + 60);
        $started = microtime(true);
        $this->started = $started;
        $probes = [];
        $probes[] = $this->safely('dbread', function () {
            return $this->probe_db_read();
        });
        $probes[] = $this->safely('dbwrite', function () {
            return $this->probe_db_write();
        });
        foreach ($this->storage_locations() as $name => $dir) {
            $probes[] = $this->safely('storage', function () use ($name, $dir) {
                return $this->probe_storage($name, $dir);
            }, ['location' => $name]);
        }
        $probes[] = $this->safely('cache', function () {
            return $this->probe_cache();
        });
        $probes[] = $this->safely('http', function () {
            return $this->probe_http();
        });
        return [
            'time' => time(),
            'duration' => round((microtime(true) - $started) * 1000),
            'probes' => $probes,
            'environment' => environment::summary(),
        ];
    }

    /**
     * Run a probe, turning any error into an "unknown" result instead of a failure.
     *
     * @param string $key Probe key.
     * @param callable $probe Probe.
     * @param array $extra Extra values to merge into the result.
     * @return array
     */
    protected function safely(string $key, callable $probe, array $extra = []): array {
        if ($this->started && microtime(true) - $this->started > self::BUDGET) {
            return ['key' => $key, 'rating' => 'unknown', 'note' => 'budget'] + $extra;
        }
        try {
            $result = $probe();
        } catch (\Throwable $e) {
            $result = ['rating' => 'unknown', 'note' => 'error', 'error' => \core_text::substr($e->getMessage(), 0, 200)];
        }
        $result = array_merge(['key' => $key], $extra, $result);
        if (!isset($result['rating'])) {
            $result['rating'] = self::rate($key, $result['median']);
        }
        return $result;
    }

    /**
     * Rate a median value against a probe's thresholds.
     *
     * @param string $key Probe key.
     * @param float|null $median Median in ms.
     * @return string good, fair, poor or unknown.
     */
    public static function rate(string $key, ?float $median): string {
        if ($median === null || !isset(self::THRESHOLDS[$key])) {
            return 'unknown';
        }
        [$good, $fair] = self::THRESHOLDS[$key];
        if ($median < $good) {
            return 'good';
        }
        return $median < $fair ? 'fair' : 'poor';
    }

    /**
     * Summarise timings (seconds) as median and 95th percentile in ms.
     *
     * @param float[] $times Timings in seconds.
     * @return array
     */
    public static function summarise(array $times): array {
        if (!$times) {
            return ['median' => null, 'p95' => null, 'count' => 0];
        }
        sort($times);
        $count = count($times);
        $median = $count % 2 ? $times[intdiv($count, 2)] : ($times[$count / 2 - 1] + $times[$count / 2]) / 2;
        $p95 = $times[min($count - 1, (int) ceil($count * 0.95) - 1)];
        return ['median' => round($median * 1000, 3), 'p95' => round($p95 * 1000, 3), 'count' => $count];
    }

    /**
     * Database round trip: a primary-key style read of one configuration value.
     *
     * @return array
     */
    protected function probe_db_read(): array {
        global $DB;
        $times = [];
        for ($i = 0; $i < self::DB_READS; $i++) {
            $start = microtime(true);
            $DB->get_field('config', 'value', ['name' => 'version']);
            $times[] = microtime(true) - $start;
        }
        return self::summarise($times);
    }

    /**
     * Database commit: insert and delete one row in Speed Up's own scratch table, in its own transaction.
     *
     * @return array
     */
    protected function probe_db_write(): array {
        global $DB;
        $times = [];
        try {
            for ($i = 0; $i < self::DB_WRITES; $i++) {
                $start = microtime(true);
                $transaction = $DB->start_delegated_transaction();
                $id = $DB->insert_record('tool_speedup_probe', (object) ['timecreated' => time(), 'payload' => 'speedup']);
                $DB->delete_records('tool_speedup_probe', ['id' => $id]);
                $transaction->allow_commit();
                $times[] = microtime(true) - $start;
            }
        } finally {
            $DB->delete_records_select('tool_speedup_probe', 'timecreated < ?', [time() - HOURSECS]);
        }
        return self::summarise($times);
    }

    /**
     * Folders Moodle depends on, each tested separately.
     *
     * @return array name => directory
     */
    protected function storage_locations(): array {
        global $CFG;
        $locations = [
            'dataroot' => $CFG->dataroot,
            'tempdir' => $CFG->tempdir,
            'cachedir' => $CFG->cachedir,
            'localcachedir' => $CFG->localcachedir,
        ];
        $unique = [];
        foreach ($locations as $name => $dir) {
            if (!empty($dir) && is_dir($dir) && !in_array(realpath($dir), $unique, true)) {
                $unique[$name] = realpath($dir);
            }
        }
        return $unique;
    }

    /**
     * Write, flush to disk, read back and delete a small file several times in one folder.
     *
     * @param string $name Location name.
     * @param string $dir Directory.
     * @return array
     */
    protected function probe_storage(string $name, string $dir): array {
        $payload = random_string(4096);
        $times = [];
        $base = $dir . '/tool_speedup_probe_' . getmypid() . '_' . random_string(8);
        for ($i = 0; $i < self::FILE_OPS; $i++) {
            $file = $base . '_' . $i;
            $start = microtime(true);
            $handle = @fopen($file, 'xb');
            if ($handle === false) {
                return ['rating' => 'unknown', 'note' => 'notwritable', 'median' => null, 'p95' => null,
                    'fs' => environment::filesystem($dir)];
            }
            try {
                fwrite($handle, $payload);
                fflush($handle);
                if (function_exists('fsync')) {
                    fsync($handle);
                }
            } finally {
                fclose($handle);
            }
            $read = file_get_contents($file);
            @unlink($file);
            $times[] = microtime(true) - $start;
            if ($read !== $payload) {
                return ['rating' => 'poor', 'note' => 'readmismatch', 'median' => null, 'p95' => null,
                    'fs' => environment::filesystem($dir)];
            }
        }
        $result = self::summarise($times);
        $result['fs'] = environment::filesystem($dir);
        $result['rating'] = self::rate('storage', $result['median']);
        if ($name === 'localcachedir' && environment::is_network_fs($result['fs'])) {
            $result['rating'] = 'poor';
            $result['note'] = 'localcachenetwork';
        }
        return $result;
    }

    /**
     * Round trip to the store behind Moodle's application cache.
     *
     * @return array
     */
    protected function probe_cache(): array {
        $cache = \cache::make('tool_speedup', 'probe');
        $times = [];
        $value = random_string(256);
        for ($i = 0; $i < self::CACHE_OPS; $i++) {
            $start = microtime(true);
            $cache->set('k' . $i, $value);
            $cache->get('k' . $i);
            $times[] = microtime(true) - $start;
        }
        $cache->purge();
        $result = self::summarise($times);
        $result['store'] = environment::application_store();
        return $result;
    }

    /**
     * Load the site's login page over HTTP as an anonymous visitor, recording every redirect.
     *
     * The result is clearly labelled as an anonymous journey: it never claims to measure pages that
     * need a login.
     *
     * @return array
     */
    protected function probe_http(): array {
        global $CFG;
        $times = [];
        $journey = [];
        $deadline = microtime(true) + self::HTTP_BUDGET;
        for ($run = 0; $run < self::HTTP_RUNS; $run++) {
            if ($run > 0 && microtime(true) > $deadline) {
                break;
            }
            $url = $CFG->wwwroot . '/login/index.php';
            $hops = [];
            $start = microtime(true);
            for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
                // Respect the site's cURL security settings without triggering a "URL blocked" event.
                $left = $deadline - microtime(true);
                if ($left < 1) {
                    return ['rating' => 'unknown', 'note' => 'budget', 'median' => null, 'p95' => null];
                }
                if ((new \core\files\curl_security_helper())->url_is_blocked($url)) {
                    return ['rating' => 'unknown', 'note' => 'blocked', 'median' => null, 'p95' => null];
                }
                $curl = new \curl(['ignoresecurity' => false]);
                $curl->setopt([
                    'CURLOPT_FOLLOWLOCATION' => false,
                    'CURLOPT_CONNECTTIMEOUT' => min(5, (int) ceil($left)),
                    'CURLOPT_TIMEOUT' => min(10, (int) ceil($left)),
                    'CURLOPT_MAXFILESIZE' => 5242880,
                ]);
                // Marks the request as a test, so Speed Up does not record it as real traffic.
                $curl->setHeader(['X-Speedup-Probe: 1']);
                $body = $curl->get($url);
                $info = $curl->get_info();
                $errno = (int) $curl->get_errno();
                if ($errno || $body === false || empty($info['http_code'])) {
                    // Moodle's cURL security settings block a request without a cURL error number.
                    $blocked = !$errno && !empty($curl->error);
                    return ['rating' => 'unknown', 'note' => $blocked ? 'blocked' : 'httperror', 'median' => null,
                        'p95' => null, 'error' => \core_text::substr((string) $curl->error, 0, 200)];
                }
                $status = (int) ($info['http_code'] ?? 0);
                $hops[] = [
                    'host' => (string) parse_url($url, PHP_URL_HOST),
                    'path' => (string) parse_url($url, PHP_URL_PATH),
                    'status' => $status,
                    'ttfb' => round((float) ($info['starttransfer_time'] ?? 0) * 1000),
                    'total' => round((float) ($info['total_time'] ?? 0) * 1000),
                    'bytes' => (int) ($info['size_download'] ?? strlen((string) $body)),
                ];
                $location = $status >= 300 && $status < 400 ? (string) ($info['redirect_url'] ?? '') : '';
                if ($location === '') {
                    break;
                }
                $url = $location;
            }
            $times[] = microtime(true) - $start;
            $journey = $hops;
        }
        $result = self::summarise($times);
        $last = end($journey) ?: [];
        $sitehost = (string) parse_url($CFG->wwwroot, PHP_URL_HOST);
        $result['hops'] = $journey;
        $result['finalstatus'] = (int) ($last['status'] ?? 0);
        $result['external'] = !empty($last['host']) && strcasecmp($last['host'], $sitehost) !== 0;
        $result['rating'] = self::rate('http', $result['median']);
        if ($result['finalstatus'] !== 200) {
            $result['rating'] = 'poor';
            $result['note'] = 'badstatus';
        } else if ($result['external']) {
            $result['note'] = 'external';
        }
        return $result;
    }
}
