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

namespace tool_speedup\task;

use tool_speedup\local\settings;

/**
 * Deletes old statistics so Speed Up's tables stay small.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cleanup extends \core\task\scheduled_task {
    /** @var int Upper limit on stored profiles. */
    public const MAX_PROFILES = 3000;

    /** @var int Upper limit on stored samples. */
    public const MAX_SAMPLES = 50000;

    /**
     * Task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_cleanup', 'tool_speedup');
    }

    /**
     * Run the task.
     *
     * @return void
     */
    public function execute(): void {
        global $DB;

        $retention = time() - (int) settings::number('retentiondays', 2, 400) * DAYSECS;
        $sampleretention = time() - (int) settings::number('sampledays', 1, 90) * DAYSECS;

        // Old statistics are deleted one day at a time, so a long cron outage or a shorter retention
        // never produces one huge delete that locks the tables.
        foreach (['tool_speedup_route', 'tool_speedup_comp', 'tool_speedup_comproute'] as $table) {
            $this->delete_by_day($table, $retention);
        }
        $this->rollup_days();
        $DB->delete_records_select('tool_speedup_sample', 'timecreated < ?', [$sampleretention]);
        $DB->delete_records_select('tool_speedup_profile', 'timecreated < ?', [$sampleretention]);
        $DB->delete_records_select('tool_speedup_qcrun', 'timecreated < ?', [time() - 365 * DAYSECS]);
        $DB->delete_records_select('tool_speedup_finding', "status = 'resolved' AND timemodified < ?", [$retention]);
        $DB->delete_records_select('tool_speedup_probe', 'timecreated < ?', [time() - HOURSECS]);

        $this->trim('tool_speedup_profile', self::MAX_PROFILES);
        $this->trim('tool_speedup_sample', self::MAX_SAMPLES);
    }

    /** @var int Page statistics older than this are kept per day instead of per hour (seconds). */
    public const ROLLUP_AFTER = 2 * DAYSECS;

    /** @var int Most days rolled up in one run, to keep the task short. */
    public const ROLLUP_DAYS_PER_RUN = 7;

    /**
     * Delete rows older than a time, one day per statement.
     *
     * @param string $table Table.
     * @param int $before Unix time.
     * @return void
     */
    protected function delete_by_day(string $table, int $before): void {
        global $DB;
        $oldest = (int) $DB->get_field_sql("SELECT MIN(period) FROM {{$table}}");
        if (!$oldest) {
            return;
        }
        for ($day = $oldest - ($oldest % DAYSECS) + DAYSECS; $day <= $before; $day += DAYSECS) {
            $DB->delete_records_select($table, 'period < ?', [$day]);
        }
        $DB->delete_records_select($table, 'period < ?', [$before]);
    }

    /**
     * Merge hourly page rows older than two days into one row per page and day.
     *
     * The site-wide hourly rows are kept, so the overall trend stays hourly; page reports read far fewer rows.
     *
     * @return void
     */
    public function rollup_days(): void {
        global $DB;
        $site = \tool_speedup\local\aggregator::SITE_HASH;
        $cutoff = time() - self::ROLLUP_AFTER;
        $cutoff -= $cutoff % DAYSECS;
        $oldest = (int) $DB->get_field_sql('SELECT MIN(period) FROM {tool_speedup_route} WHERE routehash <> ?', [$site]);
        if (!$oldest) {
            return;
        }
        $done = 0;
        for ($day = $oldest - ($oldest % DAYSECS); $day < $cutoff && $done < self::ROLLUP_DAYS_PER_RUN; $day += DAYSECS) {
            $where = 'period > ? AND period < ? AND routehash <> ?';
            if (!$DB->record_exists_select('tool_speedup_route', $where, [$day, $day + DAYSECS, $site])) {
                continue;
            }
            $merged = [];
            $ids = [];
            $rs = $DB->get_recordset_select(
                'tool_speedup_route',
                'period >= ? AND period < ? AND routehash <> ?',
                [$day, $day + DAYSECS, $site]
            );
            foreach ($rs as $row) {
                $ids[] = $row->id;
                $key = $row->routehash . '|' . $row->usergroup;
                if (!isset($merged[$key])) {
                    $row->period = $day;
                    $row->hist = \tool_speedup\local\histogram::parse($row->hist);
                    unset($row->id);
                    $merged[$key] = $row;
                    continue;
                }
                $m = $merged[$key];
                foreach (\tool_speedup\local\stats::ROUTE_SUMS as $field) {
                    $m->$field = (int) $m->$field + (int) $row->$field;
                }
                $m->wallmax = max((int) $m->wallmax, (int) $row->wallmax);
                $m->memmax = max((int) $m->memmax, (int) $row->memmax);
                $m->hist = \tool_speedup\local\histogram::merge($m->hist, \tool_speedup\local\histogram::parse($row->hist));
            }
            $rs->close();
            $transaction = $DB->start_delegated_transaction();
            foreach (array_chunk($ids, 1000) as $chunk) {
                $DB->delete_records_list('tool_speedup_route', 'id', $chunk);
            }
            foreach ($merged as $row) {
                $row->hist = \tool_speedup\local\histogram::format($row->hist);
            }
            $DB->insert_records('tool_speedup_route', array_values($merged));
            $transaction->allow_commit();
            $done++;
        }
    }

    /**
     * Keep only the newest rows of a table.
     *
     * @param string $table Table name.
     * @param int $keep Number of rows to keep.
     * @return void
     */
    protected function trim(string $table, int $keep): void {
        global $DB;
        if ($DB->count_records($table) <= $keep) {
            return;
        }
        $rows = $DB->get_records_sql("SELECT id FROM {{$table}} ORDER BY id DESC", [], $keep, 1);
        if ($rows) {
            $DB->delete_records_select($table, 'id <= ?', [reset($rows)->id]);
        }
    }
}
