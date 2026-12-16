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
 * Append-only buffer of request measurements, stored as small files in Moodle's shared temp folder.
 *
 * Each web server writes to a small, fixed set of files with an exclusive append lock, so disk use is
 * bounded. A scheduled task renames the files and processes them later, outside of any user request.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class buffer {
    /** @var int Writing to a buffer file stops once it reaches this size (bytes). */
    public const MAX_FILE_BYTES = 8388608;

    /** @var int Buffer files per web server. With the size cap this bounds disk use to 128 MB per server. */
    public const SHARDS = 16;

    /**
     * Directory holding buffer files.
     *
     * @return string
     */
    public static function dir(): string {
        global $CFG;
        // Single-server sites can point this at fast local disk with $CFG->tool_speedup_bufferdir in config.php.
        if (!empty($CFG->tool_speedup_bufferdir)) {
            return rtrim($CFG->tool_speedup_bufferdir, '/');
        }
        return $CFG->tempdir . '/tool_speedup/buffer';
    }

    /**
     * Create the buffer folder if needed.
     *
     * @return bool
     */
    protected static function ensure_dir(): bool {
        global $CFG;
        $dir = self::dir();
        if (is_dir($dir)) {
            return true;
        }
        if (empty($CFG->tool_speedup_bufferdir)) {
            // Default location: let Moodle's File API create the temporary folder.
            return make_temp_directory('tool_speedup/buffer', false) !== false;
        }
        // A folder chosen in config.php ($CFG->tool_speedup_bufferdir) lies outside Moodle's data folders.
        $permissions = isset($CFG->directorypermissions) ? $CFG->directorypermissions : 02777;
        return @mkdir($dir, $permissions, true) || is_dir($dir);
    }

    /**
     * Append one measurement for the current process.
     *
     * @param array $record Measurement.
     * @return bool True if written.
     */
    public static function append(array $record): bool {
        $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($line === false) {
            return false;
        }
        $line .= "\n";
        $shard = getmypid() % self::SHARDS;
        // Try this process's shard, then one neighbour. Never wait for a lock: if both are busy, drop the record.
        foreach ([$shard, ($shard + 1) % self::SHARDS] as $attempt => $try) {
            $file = self::dir() . '/buf-' . self::process_key($try) . '.jsonl';
            // Errors are silenced on purpose: this runs at the end of every page and must never print a warning.
            $handle = @fopen($file, 'a');
            if ($handle === false && $attempt === 0 && self::ensure_dir()) {
                $handle = @fopen($file, 'a');
            }
            if ($handle === false) {
                return false;
            }
            $written = false;
            if (@flock($handle, LOCK_EX | LOCK_NB)) {
                $stat = @fstat($handle);
                // The size is checked on every write, so a stalled scheduled task can never fill the disk.
                if ($stat !== false && $stat['size'] < self::MAX_FILE_BYTES) {
                    $written = @fwrite($handle, $line) === strlen($line);
                }
                @flock($handle, LOCK_UN);
                @fclose($handle);
                return $written;
            }
            @fclose($handle);
        }
        return false;
    }

    /**
     * A key for this server and one of a fixed number of shards, so the number of files stays bounded.
     *
     * @param int|null $shard Shard number to use, or null for the current process's shard.
     * @return string
     */
    protected static function process_key(?int $shard = null): string {
        $host = function_exists('gethostname') ? (string) gethostname() : 'host';
        $host = substr(preg_replace('~[^A-Za-z0-9-]~', '', $host), 0, 40);
        $shard = $shard ?? getmypid() % self::SHARDS;
        return ($host === '' ? 'host' : $host) . '-' . sprintf('%02d', $shard);
    }

    /**
     * Rename current buffer files so writers start new ones; returns files renamed in earlier runs.
     *
     * Files renamed during this call are processed on the next run, which guarantees that no process
     * is still writing to a file while it is being read.
     *
     * @return string[] Paths of files ready to process, oldest first.
     */
    public static function rotate(): array {
        $dir = self::dir();
        if (!self::ensure_dir()) {
            return [];
        }
        $ready = glob($dir . '/proc-*.jsonl') ?: [];
        usort($ready, function (string $a, string $b): int {
            return filemtime($a) <=> filemtime($b);
        });
        foreach (glob($dir . '/buf-*.jsonl') ?: [] as $file) {
            $target = $dir . '/proc-' . time() . '-' . random_string(6) . '-' . substr(basename($file), 4);
            @rename($file, $target);
        }
        return $ready;
    }

    /**
     * Total size of all buffer files in bytes.
     *
     * @return int
     */
    public static function size(): int {
        $total = 0;
        foreach (glob(self::dir() . '/*.jsonl') ?: [] as $file) {
            $total += (int) @filesize($file);
        }
        return $total;
    }

    /**
     * Read records from a buffer file, skipping any damaged lines.
     *
     * @param string $file Path.
     * @return \Generator<array>
     */
    public static function read(string $file): \Generator {
        $handle = @fopen($file, 'r');
        if ($handle === false) {
            return;
        }
        while (($line = fgets($handle)) !== false) {
            $record = json_decode($line, true);
            if (is_array($record) && isset($record['t'], $record['r'], $record['w'])) {
                yield $record;
            }
        }
        fclose($handle);
    }
}
