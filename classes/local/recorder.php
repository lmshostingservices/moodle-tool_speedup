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
 * Measures each web request with minimal overhead.
 *
 * Safety rules for this class:
 * - every public method catches all errors, so a failure here can never break a page;
 * - no database writes, network calls or directory scans happen during a request;
 * - the only output is one short line appended to a buffer file at shutdown;
 * - profiling runs only on a sampled share of requests and is skipped when the server is busy.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recorder {
    /** @var int Maximum number of stack frames kept per sample. */
    public const MAX_DEPTH = 120;

    /** @var bool Whether this request is being recorded. */
    protected static $active = false;

    /** @var \ExcimerProfiler|null Profiler for this request, if it was sampled. */
    protected static $profiler = null;

    /** @var float Time the web server handed the request to PHP. */
    protected static $requeststart = 0.0;

    /** @var float Time Moodle finished loading its configuration. */
    protected static $configtime = 0.0;

    /** @var float CPU seconds used when recording started. */
    protected static $cpustart = 0.0;

    /** @var float Seconds spent inside Speed Up during this request. */
    protected static $overhead = 0.0;

    /** @var float Profiler sampling period in seconds. */
    protected static $period = 0.01;

    /** @var int Most profiler samples processed for one request (very long requests are truncated). */
    public const MAX_SAMPLES = 3000;

    /** @var int Recording stops if measurements have not been processed for this long (seconds). */
    public const STALE_AFTER = 2 * HOURSECS;

    /** @var float Share of requests recorded, as a fraction. */
    protected static $rate = 1.0;

    /** @var array|null Measurement waiting to be written after the response. */
    protected static $pending = null;

    /** @var float A buffer write slower than this (seconds) stops recording for a while. */
    public const SLOW_WRITE = 0.05;

    /** @var int How long recording stops after a slow write (seconds). */
    public const BREAKER_SECONDS = 300;

    /**
     * Start recording the current request. Called as soon as Moodle's configuration is loaded.
     *
     * @return void
     */
    public static function start(): void {
        if (self::$active) {
            return;
        }
        $begin = microtime(true);
        try {
            if (!self::should_record()) {
                return;
            }
            self::$active = true;
            self::$requeststart = self::request_start($begin);
            self::$configtime = $begin;
            self::$cpustart = self::cpu_seconds();
            self::maybe_start_profiler();
            \core_shutdown_manager::register_function([self::class, 'finish']);
        } catch (\Throwable $e) {
            self::reset();
        }
        self::$overhead += microtime(true) - $begin;
    }

    /**
     * Finish recording and append the measurement to the buffer. Runs at shutdown.
     *
     * @return void
     */
    public static function finish(): void {
        if (!self::$active) {
            return;
        }
        $begin = microtime(true);
        try {
            $log = null;
            if (self::$profiler !== null) {
                self::$profiler->stop();
                $log = self::$profiler->getLog();
                self::$profiler = null;
            }
            // Only cheap work happens here: Moodle still holds the user's session at this point.
            $record = self::build_record($begin, null);
            // Speed Up's own admin pages are not user traffic, and its Quick Check is slow on purpose.
            if (strpos((string) ($record['r'] ?? ''), '/admin/tool/speedup/') === 0) {
                self::reset();
                return;
            }
            self::$pending = ['record' => $record, 'log' => $log, 'period' => self::$period];
            self::$overhead += microtime(true) - $begin;
            self::$pending['record']['o'] = (int) round(self::$overhead * 1000000);
            // A function registered during shutdown runs after all others, so after Moodle has closed the session.
            register_shutdown_function([self::class, 'flush']);
        } catch (\Throwable $e) {
            // Never let measurement problems affect the request, and never print anything at shutdown.
            unset($e);
            self::$pending = null;
        }
        self::reset();
    }

    /**
     * Write the measurement after the response has been sent and the session released.
     *
     * @return void
     */
    public static function flush(): void {
        $pending = self::$pending;
        self::$pending = null;
        if ($pending === null) {
            return;
        }
        try {
            // Let PHP-FPM send the response to the browser now; the rest happens after the user has the page.
            if (PHP_SAPI === 'fpm-fcgi' && function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            $begin = microtime(true);
            $record = $pending['record'];
            if ($pending['log'] !== null) {
                self::$period = $pending['period'];
                $record['p'] = self::compact_log($pending['log']);
            }
            $record['o'] = (int) ($record['o'] ?? 0) + (int) round((microtime(true) - $begin) * 1000000);
            $start = microtime(true);
            buffer::append($record);
            // Circuit breaker: if storage is slow (for example a stalled network share), stop recording for a while.
            if (microtime(true) - $start > self::SLOW_WRITE) {
                self::trip();
            }
        } catch (\Throwable $e) {
            unset($e);
        }
    }

    /**
     * Stop recording on this web server for a few minutes, using a marker file on local disk.
     *
     * @return void
     */
    public static function trip(): void {
        global $CFG;
        if (!empty($CFG->localcachedir)) {
            @touch($CFG->localcachedir . '/tool_speedup_skip', time() + self::BREAKER_SECONDS);
        }
    }

    /**
     * Whether the circuit breaker is open on this web server.
     *
     * @return bool
     */
    protected static function tripped(): bool {
        global $CFG;
        if (empty($CFG->localcachedir)) {
            return false;
        }
        $until = @filemtime($CFG->localcachedir . '/tool_speedup_skip');
        return $until !== false && $until > time();
    }

    /**
     * Decide whether this request should be measured at all.
     *
     * @return bool
     */
    protected static function should_record(): bool {
        global $CFG;

        if (CLI_SCRIPT || during_initial_install() || !empty($CFG->upgraderunning)) {
            return false;
        }
        if (defined('ABORT_AFTER_CONFIG') || defined('PHPUNIT_TEST') && PHPUNIT_TEST || defined('BEHAT_SITE_RUNNING')) {
            return false;
        }
        // All settings come from one cached config read. Nothing is recorded unless the plugin is
        // installed and switched on: on Moodle 4.5+ core dispatches hooks from plugin folders on disk
        // even before they are installed.
        // Quick Check's own test requests, and a server where writing was recently slow, are not recorded.
        if (!empty($_SERVER['HTTP_X_SPEEDUP_PROBE']) || self::tripped()) {
            return false;
        }
        $config = get_config('tool_speedup');
        if (empty($config->version) || empty($config->enabled)) {
            return false;
        }
        if (!empty($config->pauseduntil) && (int) $config->pauseduntil > time()) {
            return false;
        }
        // If the scheduled task has stopped processing measurements, stop collecting them.
        if (!empty($config->lastprocess) && (int) $config->lastprocess < time() - self::STALE_AFTER) {
            return false;
        }
        $rate = isset($config->recordrate) ? max(0.0, min(100.0, (float) $config->recordrate)) : 100.0;
        if ($rate < 100 && mt_rand(1, 10000) > $rate * 100) {
            return false;
        }
        self::$rate = $rate / 100;
        return true;
    }

    /**
     * Start the Excimer profiler for a sampled share of requests when the server is not busy.
     *
     * @return void
     */
    protected static function maybe_start_profiler(): void {
        if (!class_exists('\ExcimerProfiler', false)) {
            return;
        }
        $rate = settings::number('profilerate', 0, 100);
        if ($rate <= 0 || mt_rand(1, 10000) > $rate * 100) {
            return;
        }
        if (self::server_busy()) {
            return;
        }
        self::$period = settings::number('profileperiod', 1, 100) / 1000;
        $profiler = new \ExcimerProfiler();
        $profiler->setEventType(EXCIMER_REAL);
        $profiler->setPeriod(self::$period);
        $profiler->setMaxDepth(self::MAX_DEPTH);
        $profiler->start();
        self::$profiler = $profiler;
    }

    /**
     * Whether the server load is above the configured limit, in which case profiling is skipped.
     *
     * @return bool
     */
    protected static function server_busy(): bool {
        if (!function_exists('sys_getloadavg')) {
            return false;
        }
        $load = @sys_getloadavg();
        if (empty($load)) {
            return false;
        }
        $cpus = (int) get_config('tool_speedup', 'cpucount');
        if ($cpus <= 0) {
            return false;
        }
        return ($load[0] / $cpus) > settings::number('maxloadpercpu', 0.5, 64);
    }

    /**
     * Build the measurement record for this request.
     *
     * @param float $now Current time.
     * @param array|null $profile Compacted profile, if this request was profiled.
     * @return array
     */
    protected static function build_record(float $now, ?array $profile): array {
        global $DB, $PERF;

        $sesswait = 0.0;
        $sessheld = 0.0;
        if (!empty($PERF->sessionlock) && is_array($PERF->sessionlock)) {
            $lock = $PERF->sessionlock;
            $sesswait = (float) ($lock['wait'] ?? 0);
            if (!empty($lock['held'])) {
                $sessheld = (float) $lock['held'];
            } else if (!empty($lock['gained'])) {
                $sessheld = $now - (float) $lock['gained'];
            }
        }
        $boot = max(0.0, self::$configtime - self::$requeststart - $sesswait);
        $code = function_exists('http_response_code') ? (int) http_response_code() : 0;

        $record = [
            't' => (int) $now,
            'r' => self::route(),
            'g' => self::user_group(),
            'c' => $code,
            'w' => round(($now - self::$requeststart) * 1000, 1),
            'u' => round(max(0, self::cpu_seconds() - self::$cpustart) * 1000, 1),
            'b' => round($boot * 1000, 1),
            'q' => (int) $DB->perf_get_reads(),
            'qw' => (int) $DB->perf_get_writes(),
            'd' => round((float) $DB->perf_get_queries_time() * 1000, 1),
            'sw' => round($sesswait * 1000, 1),
            'sh' => round(max(0, $sessheld) * 1000, 1),
            'm' => (int) round(memory_get_peak_usage(true) / 1024),
        ];
        $queue = self::queue_time();
        if ($queue !== null) {
            $record['qt'] = $queue;
        }
        if (self::$rate < 1) {
            $record['rr'] = round(self::$rate, 4);
        }
        if ($profile !== null) {
            $record['p'] = $profile;
        }
        return $record;
    }

    /**
     * Identify the page being served without recording any parameter values.
     *
     * @param callable|null $param Reads a request parameter by name (tests pass their own).
     * @return string
     */
    public static function route(?callable $param = null): string {
        global $SCRIPT, $PAGE;
        $param = $param ?? function (string $name): string {
            return self::param_names($name);
        };

        $script = is_string($SCRIPT) && $SCRIPT !== '' ? $SCRIPT : '/unknown';
        $script = preg_replace('~[^A-Za-z0-9_./-]~', '', $script);
        if ($script === '/lib/ajax/service.php' || $script === '/lib/ajax/service-nologin.php') {
            // Batched AJAX calls list several function names separated by commas.
            $info = self::clean_names((string) $param('info'));
            if ($info !== '') {
                return $script . '?info=' . $info;
            }
        } else if (strpos($script, '/webservice/') === 0) {
            $function = self::clean_names((string) $param('wsfunction'));
            if ($function !== '') {
                return $script . '?wsfunction=' . $function;
            }
        } else if ($script === '/r.php' && isset($PAGE) && !empty($PAGE->pagetype)) {
            return '/r.php#' . substr(preg_replace('~[^A-Za-z0-9_-]~', '', $PAGE->pagetype), 0, 120);
        }
        return substr($script, 0, 250);
    }

    /**
     * Read a request parameter that holds web service function names, safely.
     *
     * Values are validated later by the scheduled task against the installed web service functions, so
     * made-up names cannot create unlimited report rows.
     *
     * @param string $name Parameter name.
     * @return string Lower-case names separated by commas, or ''.
     */
    protected static function param_names(string $name): string {
        try {
            $value = optional_param($name, '', PARAM_TEXT);
        } catch (\Throwable $e) {
            // For example an array was passed instead of a string.
            return '';
        }
        return is_string($value) ? $value : '';
    }

    /**
     * Keep only characters allowed in web service function names (and commas between several names).
     *
     * @param string $value Raw value.
     * @return string
     */
    public static function clean_names(string $value): string {
        $value = preg_replace('~[^a-z0-9_,]~', '', strtolower($value));
        return substr(trim($value, ','), 0, 200);
    }

    /**
     * Classify the current user without storing who they are.
     *
     * @return string guest or user.
     */
    protected static function user_group(): string {
        // Only two groups are kept so that no record can point to one individual (such as the only admin).
        return (!isloggedin() || isguestuser()) ? 'guest' : 'user';
    }

    /**
     * Time the web server reports the request was received, when it adds an X-Request-Start header.
     *
     * @param float $fallback Value to use when PHP does not report a start time.
     * @return float
     */
    protected static function request_start(float $fallback): float {
        $start = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        if (!is_numeric($start) || $start > $fallback || $start < $fallback - 600) {
            return $fallback;
        }
        return (float) $start;
    }

    /**
     * Milliseconds the request waited in the web server before PHP started, if the server reports it.
     *
     * Supports the common "t=1700000000.123" (seconds) and microsecond formats of X-Request-Start.
     *
     * @return float|null
     */
    protected static function queue_time(): ?float {
        $header = $_SERVER['HTTP_X_REQUEST_START'] ?? '';
        if (!is_string($header) || $header === '') {
            return null;
        }
        if (!preg_match('~(\d+(?:\.\d+)?)~', $header, $matches)) {
            return null;
        }
        $value = (float) $matches[1];
        if ($value > 1e14) {
            $value = $value / 1000000;
        } else if ($value > 1e11) {
            $value = $value / 1000;
        }
        $queue = (self::$requeststart - $value) * 1000;
        if ($queue < 0 || $queue > 60000) {
            return null;
        }
        return round($queue, 1);
    }

    /**
     * CPU seconds used by this process so far.
     *
     * @return float
     */
    protected static function cpu_seconds(): float {
        if (!function_exists('getrusage')) {
            return 0.0;
        }
        $usage = getrusage();
        return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1000000
            + $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1000000;
    }

    /**
     * Convert an Excimer log into a compact structure of files, frames and stack counts.
     *
     * Only file paths relative to the Moodle code and function names are kept. Line numbers,
     * arguments and variable values are never recorded.
     *
     * @param iterable $log Excimer log entries.
     * @return array
     */
    public static function compact_log(iterable $log): array {
        $files = [];
        $fileids = [];
        $frames = [];
        $frameids = [];
        $stacks = [];
        // Long requests keep every Nth sample (weighted by N), so the whole request is covered, not only its start.
        $total = is_countable($log) ? count($log) : 0;
        $stride = $total > self::MAX_SAMPLES ? (int) ceil($total / self::MAX_SAMPLES) : 1;
        $index = -1;
        foreach ($log as $entry) {
            if (++$index % $stride !== 0) {
                continue;
            }
            $ids = [];
            $depth = 0;
            // Excimer log entries are objects; plain arrays (trace, count) are accepted too, for tests.
            $trace = is_array($entry) ? ($entry['trace'] ?? []) : $entry->getTrace();
            $count = is_array($entry) ? (int) ($entry['count'] ?? 1) : (int) $entry->getEventCount();
            foreach ($trace as $frame) {
                $absolute = $frame['file'] ?? '';
                if (!isset($fileids[$absolute])) {
                    $fileids[$absolute] = count($files);
                    $files[] = paths::relative((string) $absolute);
                }
                $fileid = $fileids[$absolute];
                $function = isset($frame['class']) ? $frame['class'] . '::' . ($frame['function'] ?? '')
                    : ($frame['function'] ?? '');
                $key = $fileid . ':' . $function;
                if (!isset($frameids[$key])) {
                    $frameids[$key] = count($frames);
                    $frames[] = [$fileid, $function];
                }
                $ids[] = $frameids[$key];
                if (++$depth >= self::MAX_DEPTH) {
                    break;
                }
            }
            $stack = implode(',', $ids);
            $stacks[$stack] = ($stacks[$stack] ?? 0) + $count * $stride;
        }
        return [
            'pd' => round(self::$period * 1000, 3),
            'f' => $files,
            'fr' => $frames,
            's' => $stacks,
        ];
    }

    /**
     * Clear all state for the next request (relevant for long-running test processes).
     *
     * @return void
     */
    protected static function reset(): void {
        if (self::$profiler !== null) {
            try {
                self::$profiler->stop();
            } catch (\Throwable $e) {
                // Ignore: the profiler is being discarded.
                unset($e);
            }
        }
        self::$active = false;
        self::$profiler = null;
        self::$overhead = 0.0;
    }
}
