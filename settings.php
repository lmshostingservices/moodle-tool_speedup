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

/**
 * Admin settings and report pages for Speed Up.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig || has_capability('tool/speedup:view', context_system::instance())) {
    $ADMIN->add('reports', new admin_externalpage(
        'tool_speedup',
        get_string('pluginname', 'tool_speedup'),
        new moodle_url('/admin/tool/speedup/index.php'),
        'tool/speedup:view'
    ));
}

if ($hassiteconfig) {
    $settings = new admin_settingpage('tool_speedup_settings', get_string('settings_page', 'tool_speedup'));
    $ADMIN->add('tools', $settings);

    if ($ADMIN->fulltree) {
        $excimer = class_exists('\ExcimerProfiler', false)
            ? get_string('settings_excimer_yes', 'tool_speedup')
            : get_string('settings_excimer_no', 'tool_speedup');
        $settings->add(new admin_setting_heading(
            'tool_speedup/intro',
            '',
            get_string('settings_intro', 'tool_speedup', $excimer)
        ));

        $settings->add(new admin_setting_configcheckbox(
            'tool_speedup/enabled',
            get_string('settings_enabled', 'tool_speedup'),
            get_string('settings_enabled_desc', 'tool_speedup'),
            1
        ));

        $percent = function (array $values): array {
            $options = [];
            foreach ($values as $value) {
                $options[$value] = $value . '%';
            }
            return $options;
        };
        $settings->add(new admin_setting_configselect(
            'tool_speedup/recordrate',
            get_string('settings_recordrate', 'tool_speedup'),
            get_string('settings_recordrate_desc', 'tool_speedup'),
            100,
            $percent([1, 5, 10, 25, 50, 100])
        ));
        $settings->add(new admin_setting_configselect(
            'tool_speedup/profilerate',
            get_string('settings_profilerate', 'tool_speedup'),
            get_string('settings_profilerate_desc', 'tool_speedup'),
            5,
            $percent([0, 1, 2, 5, 10, 25, 50, 100])
        ));
        $settings->add(new admin_setting_configselect(
            'tool_speedup/profileperiod',
            get_string('settings_profileperiod', 'tool_speedup'),
            get_string('settings_profileperiod_desc', 'tool_speedup'),
            10,
            [5 => '5 ms', 10 => '10 ms', 20 => '20 ms', 50 => '50 ms']
        ));
        $settings->add(new admin_setting_configselect(
            'tool_speedup/maxloadpercpu',
            get_string('settings_maxloadpercpu', 'tool_speedup'),
            get_string('settings_maxloadpercpu_desc', 'tool_speedup'),
            4,
            [1 => '1', 2 => '2', 4 => '4', 8 => '8', 16 => '16']
        ));
        $settings->add(new admin_setting_configtext(
            'tool_speedup/slowms',
            get_string('settings_slowms', 'tool_speedup'),
            get_string('settings_slowms_desc', 'tool_speedup'),
            2000,
            PARAM_INT
        ));
        $settings->add(new admin_setting_configtext(
            'tool_speedup/maxbuffermb',
            get_string('settings_maxbuffermb', 'tool_speedup'),
            get_string('settings_maxbuffermb_desc', 'tool_speedup'),
            100,
            PARAM_INT
        ));
        $settings->add(new admin_setting_configtext(
            'tool_speedup/retentiondays',
            get_string('settings_retentiondays', 'tool_speedup'),
            get_string('settings_retentiondays_desc', 'tool_speedup'),
            35,
            PARAM_INT
        ));
        $settings->add(new admin_setting_configtext(
            'tool_speedup/sampledays',
            get_string('settings_sampledays', 'tool_speedup'),
            get_string('settings_sampledays_desc', 'tool_speedup'),
            7,
            PARAM_INT
        ));
        $settings->add(new admin_setting_configcheckbox(
            'tool_speedup/securitycheck',
            get_string('settings_securitycheck', 'tool_speedup'),
            get_string('settings_securitycheck_desc', 'tool_speedup'),
            1
        ));
        $settings->add(new admin_setting_configcheckbox(
            'tool_speedup/showbanner',
            get_string('settings_showbanner', 'tool_speedup'),
            get_string('settings_showbanner_desc', 'tool_speedup'),
            1
        ));
    }
}
