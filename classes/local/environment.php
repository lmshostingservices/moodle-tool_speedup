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
 * Read-only facts about the server, PHP and Moodle configuration.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class environment {
    /** @var string[] File system types that are network or user-space file systems. */
    public const NETWORK_FS = ['nfs', 'nfs4', 'cifs', 'smb3', 'smbfs', 'glusterfs', 'cephfs', 'ceph', 'fuse', 'fuse.sshfs',
        'fuse.glusterfs', 'fuse.s3fs', 'fuse.gcsfuse', 'fuse.rclone', 'fuse.juicefs', 'efs', 'lustre', '9p', 'virtiofs'];

    /**
     * Summary of the environment for Quick Check reports.
     *
     * @return array
     */
    public static function summary(): array {
        global $CFG, $DB;
        $opcache = self::opcache();
        $memory = self::memory();
        $load = function_exists('sys_getloadavg') ? @sys_getloadavg() : false;
        return [
            'moodle' => $CFG->release ?? '',
            'php' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'db' => $DB->get_dbfamily() . ' ' . (($DB->get_server_info()['version'] ?? '')),
            'opcache' => $opcache,
            'excimer' => class_exists('\ExcimerProfiler', false),
            'apcu' => function_exists('apcu_enabled') && apcu_enabled(),
            'cpus' => self::cpu_count(),
            'load' => $load ? round($load[0], 2) : null,
            'memtotal' => $memory['total'] ?? null,
            'memavailable' => $memory['available'] ?? null,
            'sessionhandler' => self::session_handler(),
            'appstore' => self::application_store(),
        ];
    }

    /**
     * OPcache status for the PHP process serving this request.
     *
     * @return array|null Null when OPcache is not loaded.
     */
    public static function opcache(): ?array {
        if (!function_exists('opcache_get_status')) {
            return null;
        }
        $status = @opcache_get_status(false);
        if (!is_array($status)) {
            return ['enabled' => false];
        }
        $memory = $status['memory_usage'] ?? [];
        $stats = $status['opcache_statistics'] ?? [];
        $strings = $status['interned_strings_usage'] ?? [];
        $config = function_exists('opcache_get_configuration') ? (@opcache_get_configuration() ?: []) : [];
        $directives = $config['directives'] ?? [];
        $used = (float) ($memory['used_memory'] ?? 0);
        $free = (float) ($memory['free_memory'] ?? 0);
        $wasted = (float) ($memory['wasted_memory'] ?? 0);
        $hits = (float) ($stats['hits'] ?? 0);
        $misses = (float) ($stats['misses'] ?? 0);
        return [
            'enabled' => !empty($status['opcache_enabled']),
            'full' => !empty($status['cache_full']),
            'memoryused' => ($used + $free + $wasted) > 0 ? round(($used + $wasted) / ($used + $free + $wasted) * 100, 1) : null,
            'memorysize' => self::megabytes($directives['opcache.memory_consumption'] ?? 0),
            'stringsused' => !empty($strings['buffer_size'])
                ? round($strings['used_memory'] / $strings['buffer_size'] * 100, 1) : null,
            'scripts' => (int) ($stats['num_cached_scripts'] ?? 0),
            'keys' => (int) ($stats['num_cached_keys'] ?? 0),
            'maxkeys' => (int) ($stats['max_cached_keys'] ?? 0),
            'hitrate' => ($hits + $misses) > 0 ? round($hits / ($hits + $misses) * 100, 2) : null,
            'oomrestarts' => (int) ($stats['oom_restarts'] ?? 0),
            'hashrestarts' => (int) ($stats['hash_restarts'] ?? 0),
            'validatetimestamps' => !empty($directives['opcache.validate_timestamps']),
            'jit' => !empty($directives['opcache.jit']) && $directives['opcache.jit'] !== 'disable'
                && !empty($directives['opcache.jit_buffer_size']),
        ];
    }

    /**
     * Convert an OPcache memory directive to megabytes (PHP reports it in bytes).
     *
     * @param mixed $value Directive value.
     * @return int
     */
    protected static function megabytes($value): int {
        $value = (float) $value;
        return (int) round($value > 65536 ? $value / 1048576 : $value);
    }

    /**
     * Number of CPUs, if the server reveals it.
     *
     * @return int|null
     */
    public static function cpu_count(): ?int {
        $stored = (int) get_config('tool_speedup', 'cpucount');
        if ($stored > 0) {
            return $stored;
        }
        if (is_readable('/proc/cpuinfo')) {
            $count = preg_match_all('~^processor\s*:~m', (string) @file_get_contents('/proc/cpuinfo'));
            return $count ?: null;
        }
        return null;
    }

    /**
     * Total and available memory in bytes, if the server reveals it.
     *
     * @return array
     */
    public static function memory(): array {
        if (!is_readable('/proc/meminfo')) {
            return [];
        }
        $info = (string) @file_get_contents('/proc/meminfo');
        $result = [];
        if (preg_match('~^MemTotal:\s+(\d+)~m', $info, $m)) {
            $result['total'] = (int) $m[1] * 1024;
        }
        if (preg_match('~^MemAvailable:\s+(\d+)~m', $info, $m)) {
            $result['available'] = (int) $m[1] * 1024;
        }
        return $result;
    }

    /**
     * File system type of a directory, from /proc/mounts when available.
     *
     * @param string $dir Directory.
     * @return string|null
     */
    public static function filesystem(string $dir): ?string {
        if (!is_readable('/proc/mounts')) {
            return null;
        }
        $path = realpath($dir) ?: $dir;
        $best = '';
        $type = null;
        foreach (explode("\n", (string) @file_get_contents('/proc/mounts')) as $line) {
            $parts = explode(' ', $line);
            if (count($parts) < 3) {
                continue;
            }
            $mount = str_replace('\040', ' ', $parts[1]);
            $contains = $path === $mount || strpos($path, rtrim($mount, '/') . '/') === 0 || $mount === '/';
            if ($contains && strlen($mount) > strlen($best)) {
                $best = $mount;
                $type = $parts[2];
            }
        }
        return $type;
    }

    /**
     * Whether a file system type is a network or user-space file system.
     *
     * @param string|null $type File system type.
     * @return bool
     */
    public static function is_network_fs(?string $type): bool {
        if ($type === null) {
            return false;
        }
        return in_array($type, self::NETWORK_FS, true) || strpos($type, 'fuse') === 0 || strpos($type, 'nfs') === 0;
    }

    /**
     * Name of the session handler in use.
     *
     * @return string
     */
    public static function session_handler(): string {
        global $CFG;
        if (!empty($CFG->session_handler_class)) {
            return trim((string) $CFG->session_handler_class, '\\');
        }
        return 'core\session\file';
    }

    /**
     * Plugin type of the default store used for application caches.
     *
     * @return string
     */
    public static function application_store(): string {
        $mappings = cachestats::mode_mappings();
        $stores = cachestats::stores();
        $name = $mappings[1] ?? 'default_application';
        return (string) ($stores[$name]['plugin'] ?? 'file');
    }
}
