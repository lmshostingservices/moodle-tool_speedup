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
 * Security status of the software running the site: PHP security releases and end-of-life dates.
 *
 * Public release data is downloaded once a day by a scheduled task (never during a page request)
 * from php.net and endoflife.date. No information about the site is sent. Evaluation runs locally
 * against the stored data, so reports never wait for the network.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class security {
    /** @var string Official PHP release list for one branch (JSON, includes "security" tags). */
    public const PHP_RELEASES = 'https://www.php.net/releases/index.php?json=1&max=200&version=';

    /** @var string End-of-life data for a product (JSON). */
    public const EOL_API = 'https://endoflife.date/api/';

    /** @var int Days before end of life when a warning starts. */
    public const EOL_WARNING_DAYS = 90;

    /** @var int Data older than this is considered stale (seconds). */
    public const STALE = 8 * DAYSECS;

    /**
     * Record the PHP serving this web request, so the check uses the web server's PHP, not command line PHP.
     *
     * Called only from Speed Up's own admin pages. Writes only when something changed.
     *
     * @return void
     */
    public static function remember_web_php(): void {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $known = json_decode((string) get_config('tool_speedup', 'webphp'), true) ?: [];
        $current = self::php_build();
        $key = $current['version'] . '|' . $current['sapi'];
        $existing = $known[$key] ?? null;
        if ($existing && ($existing['seen'] ?? 0) > time() - DAYSECS && ($existing['distro'] ?? '') === $current['distro']) {
            return;
        }
        $current['seen'] = time();
        $known[$key] = $current;
        // Forget builds not seen for 30 days (for example after an upgrade).
        $known = array_filter($known, function ($item) {
            return ($item['seen'] ?? 0) > time() - 30 * DAYSECS;
        });
        set_config('webphp', json_encode($known), 'tool_speedup');
    }

    /**
     * Facts about the running PHP build.
     *
     * @return array version, branch, sapi, distro (empty when PHP does not appear to be a distribution package).
     */
    public static function php_build(): array {
        return [
            'version' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
            'branch' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
            'sapi' => PHP_SAPI,
            'distro' => self::distro_package(),
        ];
    }

    /**
     * Name of the operating system distribution if PHP looks like one of its packages.
     *
     * Distribution packages (Debian, Ubuntu, Red Hat and similar) receive security fixes without the
     * PHP version number changing, so a lower version number alone does not prove they are vulnerable.
     *
     * @return string Distribution name, or '' when PHP does not look distribution packaged.
     */
    public static function distro_package(): string {
        $ini = (string) php_ini_loaded_file();
        $packaged = PHP_EXTRA_VERSION !== '' || preg_match('~^/etc/php(/|\.ini$|\.d/)~', $ini)
            || preg_match('~^/etc/opt/remi/~', $ini);
        if (!$packaged) {
            return '';
        }
        if (is_readable('/etc/os-release')) {
            $release = (string) @file_get_contents('/etc/os-release');
            if (preg_match('~^PRETTY_NAME="?([^"\n]+)"?~m', $release, $m)) {
                return \core_text::substr(trim($m[1]), 0, 60);
            }
            if (preg_match('~^ID="?([^"\n]+)"?~m', $release, $m)) {
                return \core_text::substr(trim($m[1]), 0, 60);
            }
        }
        return 'Linux distribution';
    }

    /**
     * Download fresh release data. Runs in the scheduled task only.
     *
     * @return array Stored data.
     */
    public static function fetch(): array {
        $old = self::load();
        $data = ['time' => time(), 'php' => [], 'eol' => [], 'fetched' => [], 'errors' => []];
        // Each source is kept separately: if a download fails, the previous data for that source stays
        // in use until it becomes stale, so one failed download never hides a known problem.
        foreach (self::php_branches() as $branch) {
            $key = 'php:' . $branch;
            try {
                $data['php'][$branch] = self::parse_php_releases(self::download(self::PHP_RELEASES . rawurlencode($branch)));
                $data['fetched'][$key] = time();
            } catch (\Throwable $e) {
                $data['errors'][] = 'php.net ' . $branch . ': ' . \core_text::substr($e->getMessage(), 0, 120);
                if (isset($old['php'][$branch], $old['fetched'][$key])) {
                    $data['php'][$branch] = $old['php'][$branch];
                    $data['fetched'][$key] = $old['fetched'][$key];
                }
            }
        }
        foreach (self::eol_products() as $product) {
            $key = 'eol:' . $product;
            try {
                $data['eol'][$product] = self::parse_eol(self::download(self::EOL_API . $product . '.json'));
                $data['fetched'][$key] = time();
            } catch (\Throwable $e) {
                $data['errors'][] = 'endoflife.date ' . $product . ': ' . \core_text::substr($e->getMessage(), 0, 120);
                if (isset($old['eol'][$product], $old['fetched'][$key])) {
                    $data['eol'][$product] = $old['eol'][$product];
                    $data['fetched'][$key] = $old['fetched'][$key];
                }
            }
        }
        self::save($data);
        return $data;
    }

    /**
     * endoflife.date products checked: PHP, Moodle and the site's database.
     *
     * @return string[]
     */
    public static function eol_products(): array {
        return array_values(array_filter(array_unique(['php', 'moodle', self::db_product()])));
    }

    /**
     * Location of the stored release data.
     *
     * @return string
     */
    public static function file(): string {
        global $CFG;
        return $CFG->dataroot . '/tool_speedup/security.json';
    }

    /**
     * Stored release data from the last download.
     *
     * @return array
     */
    public static function load(): array {
        $file = self::file();
        if (!is_readable($file)) {
            return [];
        }
        $data = json_decode((string) @file_get_contents($file), true);
        return is_array($data) ? $data : [];
    }

    /**
     * Store release data (written to a temporary file and renamed, so readers never see half a file).
     *
     * @param array $data Data.
     * @return void
     */
    public static function save(array $data): void {
        global $CFG;
        $file = self::file();
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, $CFG->directorypermissions, true);
        }
        $temp = $file . '.' . random_string(6) . '.tmp';
        if (@file_put_contents($temp, json_encode($data, JSON_UNESCAPED_SLASHES)) === false || !@rename($temp, $file)) {
            @unlink($temp);
            throw new \Exception('Could not write ' . $file);
        }
        @chmod($file, $CFG->filepermissions);
    }

    /**
     * Data for one source if it is fresh enough to rely on.
     *
     * @param array $data Stored data.
     * @param string $type 'php' or 'eol'.
     * @param string $name Branch or product.
     * @param int $now Current time.
     * @return array|null
     */
    protected static function source(array $data, string $type, string $name, int $now): ?array {
        $value = $data[$type][$name] ?? null;
        if (!is_array($value)) {
            return null;
        }
        // Data without per-source times (tests, hand-made fixtures) uses the overall download time.
        $fetched = (int) ($data['fetched'][$type . ':' . $name] ?? ($data['time'] ?? $now));
        return $fetched >= $now - self::STALE ? $value : null;
    }

    /**
     * PHP branches in use by the web server and the command line.
     *
     * @return string[]
     */
    public static function php_branches(): array {
        $branches = [PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION];
        foreach (self::web_builds() as $build) {
            if (preg_match('~^\d{1,2}\.\d{1,2}$~', (string) $build['branch'])) {
                $branches[] = $build['branch'];
            }
        }
        return array_slice(array_values(array_unique($branches)), 0, 4);
    }

    /**
     * PHP builds seen serving web requests.
     *
     * @return array
     */
    public static function web_builds(): array {
        $known = json_decode((string) get_config('tool_speedup', 'webphp'), true) ?: [];
        return array_values(array_filter($known, function ($item) {
            return isset($item['version'], $item['branch']);
        }));
    }

    /**
     * Download a JSON document with short timeouts.
     *
     * @param string $url URL.
     * @return mixed Decoded JSON.
     */
    protected static function download(string $url) {
        $curl = new \curl();
        $curl->setopt(['CURLOPT_CONNECTTIMEOUT' => 5, 'CURLOPT_TIMEOUT' => 10, 'CURLOPT_MAXFILESIZE' => 2097152]);
        $body = $curl->get($url);
        $info = $curl->get_info();
        if ($curl->get_errno() || empty($info['http_code']) || (int) $info['http_code'] !== 200) {
            throw new \Exception('HTTP ' . ($info['http_code'] ?? 0) . ' ' . (string) $curl->error);
        }
        $json = json_decode((string) $body, true);
        if ($json === null) {
            throw new \Exception('Invalid JSON');
        }
        return $json;
    }

    /**
     * Normalise php.net's release list for one branch.
     *
     * @param mixed $json Decoded JSON: a map of version => release (or a single release).
     * @return array version => ['security' => bool, 'date' => string]
     */
    public static function parse_php_releases($json): array {
        if (!is_array($json) || isset($json['error'])) {
            throw new \Exception('Unexpected php.net response');
        }
        if (isset($json['version']) && is_string($json['version'])) {
            $json = [$json['version'] => $json];
        }
        $result = [];
        foreach ($json as $version => $release) {
            if (!is_array($release) || !preg_match('~^\d+\.\d+\.\d+$~', (string) $version)) {
                continue;
            }
            $tags = isset($release['tags']) && is_array($release['tags']) ? $release['tags'] : [];
            $result[(string) $version] = [
                'security' => in_array('security', $tags, true),
                'date' => \core_text::substr((string) ($release['date'] ?? ''), 0, 40),
            ];
        }
        uksort($result, 'version_compare');
        return $result;
    }

    /**
     * Normalise endoflife.date's cycle list (supports the classic and the v1 API format).
     *
     * @param mixed $json Decoded JSON.
     * @return array cycle => ['eol' => 'YYYY-MM-DD'|null, 'support' => 'YYYY-MM-DD'|null, 'latest' => string]
     */
    public static function parse_eol($json): array {
        $cycles = [];
        if (is_array($json) && isset($json['result']['releases']) && is_array($json['result']['releases'])) {
            foreach ($json['result']['releases'] as $release) {
                if (!isset($release['name'])) {
                    continue;
                }
                $cycles[(string) $release['name']] = [
                    'eol' => self::date_or_null($release['eolFrom'] ?? null),
                    'support' => self::date_or_null($release['eoasFrom'] ?? null),
                    'latest' => (string) ($release['latest']['name'] ?? ''),
                ];
            }
            return $cycles;
        }
        if (!is_array($json)) {
            throw new \Exception('Unexpected endoflife.date response');
        }
        foreach ($json as $cycle) {
            if (!is_array($cycle) || !isset($cycle['cycle'])) {
                continue;
            }
            $cycles[(string) $cycle['cycle']] = [
                'eol' => self::date_or_null($cycle['eol'] ?? null),
                'support' => self::date_or_null($cycle['support'] ?? null),
                'latest' => (string) ($cycle['latest'] ?? ''),
            ];
        }
        return $cycles;
    }

    /**
     * Keep a value only if it is a YYYY-MM-DD date (endoflife.date uses false for "no date").
     *
     * @param mixed $value Value.
     * @return string|null
     */
    protected static function date_or_null($value): ?string {
        return is_string($value) && preg_match('~^\d{4}-\d{2}-\d{2}$~', $value) ? $value : null;
    }

    /**
     * endoflife.date product name for the site's database.
     *
     * @return string
     */
    public static function db_product(): string {
        global $CFG, $DB;
        switch ($DB->get_dbfamily()) {
            case 'postgres':
                return 'postgresql';
            case 'mysql':
                return ($CFG->dbtype ?? '') === 'mariadb' ? 'mariadb' : 'mysql';
            case 'mssql':
                return 'mssqlserver';
            default:
                return '';
        }
    }

    /**
     * Version cycle of the database server (for example "16" for PostgreSQL 16.4, "10.11" for MariaDB).
     *
     * @return array [product, version, cycle]
     */
    public static function db_cycle(): array {
        global $DB;
        $product = self::db_product();
        $version = (string) ($DB->get_server_info()['version'] ?? '');
        preg_match('~(\d+)\.(\d+)(?:\.(\d+))?~', $version, $m);
        $cycle = '';
        if ($m) {
            $cycle = ($product === 'postgresql' && (int) $m[1] >= 10) ? $m[1] : $m[1] . '.' . $m[2];
        }
        return [$product, $m ? $m[0] : $version, $cycle];
    }

    /**
     * Evaluate the stored data against the software in use.
     *
     * @param array|null $data Stored release data (defaults to the last download).
     * @param int|null $now Current time (for tests).
     * @return array List of items: software, version, status, and details.
     */
    public static function evaluate(?array $data = null, ?int $now = null): array {
        global $CFG;
        $now = $now ?? time();
        $data = $data ?? self::load();
        $items = [];

        $builds = self::web_builds();
        if (!$builds) {
            $builds = [self::php_build() + ['assumed' => true]];
        }
        foreach ($builds as $build) {
            $items[] = self::evaluate_php($build, $data, $now);
        }

        $branch = (string) ($CFG->branch ?? '');
        $moodlecycle = strlen($branch) >= 3 ? ((int) substr($branch, 0, -2)) . '.' . ((int) substr($branch, -2)) : '';
        $items[] = self::evaluate_eol('moodle', 'Moodle', (string) ($CFG->release ?? ''), $moodlecycle, $data, $now);

        [$product, $version, $cycle] = self::db_cycle();
        if ($product !== '') {
            $names = ['postgresql' => 'PostgreSQL', 'mysql' => 'MySQL', 'mariadb' => 'MariaDB', 'mssqlserver' => 'SQL Server'];
            $items[] = self::evaluate_eol($product, $names[$product] ?? $product, $version, $cycle, $data, $now);
        }
        return $items;
    }

    /**
     * Evaluate one PHP build.
     *
     * @param array $build PHP build facts.
     * @param array $data Stored release data.
     * @param int $now Current time.
     * @return array
     */
    public static function evaluate_php(array $build, array $data, int $now): array {
        $item = self::evaluate_eol('php', 'PHP', $build['version'], $build['branch'], $data, $now);
        $item['sapi'] = $build['sapi'] ?? '';
        $item['distro'] = $build['distro'] ?? '';
        $releases = self::source($data, 'php', (string) $build['branch'], $now);
        $item['securityfixes'] = [];
        $item['latestpatch'] = '';
        if (is_array($releases) && $releases) {
            $versions = array_keys($releases);
            $item['latestpatch'] = (string) end($versions);
            foreach ($releases as $version => $release) {
                if (version_compare((string) $version, $build['version'], '>') && !empty($release['security'])) {
                    $item['securityfixes'][] = (string) $version;
                }
            }
        }
        if ($item['securityfixes']) {
            $item['status'] = 'vulnerable';
            $item['grade'] = $item['distro'] !== '' ? 'possible' : 'strong';
        } else if (
            $item['status'] === 'ok' && $item['latestpatch'] !== ''
                && version_compare($item['latestpatch'], $build['version'], '>')
        ) {
            $item['status'] = 'outdated';
        }
        return $item;
    }

    /**
     * Evaluate the end-of-life status of one product cycle.
     *
     * @param string $product endoflife.date product.
     * @param string $name Display name.
     * @param string $version Version in use.
     * @param string $cycle Release cycle.
     * @param array $data Stored release data.
     * @param int $now Current time.
     * @return array
     */
    public static function evaluate_eol(
        string $product,
        string $name,
        string $version,
        string $cycle,
        array $data,
        int $now
    ): array {
        $item = ['product' => $product, 'name' => $name, 'version' => $version, 'cycle' => $cycle, 'status' => 'unknown',
            'eol' => null, 'support' => null, 'latest' => '', 'grade' => 'observed'];
        $info = self::source($data, 'eol', $product, $now)[$cycle] ?? null;
        if ($info === null) {
            return $item;
        }
        $item['eol'] = $info['eol'];
        $item['support'] = $info['support'];
        $item['latest'] = $info['latest'];
        $item['status'] = 'ok';
        if ($info['eol'] !== null) {
            $eol = strtotime($info['eol'] . ' 23:59:59 UTC');
            if ($eol < $now) {
                $item['status'] = 'eol';
            } else if ($eol < $now + self::EOL_WARNING_DAYS * DAYSECS) {
                $item['status'] = 'eolsoon';
            }
        }
        return $item;
    }

    /**
     * Whether the stored data is missing or old.
     *
     * @return bool
     */
    public static function stale(): bool {
        $data = self::load();
        return empty($data['time']) || $data['time'] < time() - self::STALE;
    }
}
