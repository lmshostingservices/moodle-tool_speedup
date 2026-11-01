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

namespace tool_speedup\output;

/**
 * The "brought to you by LMS Labs" banner shown on Speed Up's own admin pages.
 *
 * It is shown only to administrators on Speed Up pages, loads nothing from external servers
 * (every image ships with the plugin) and can be turned off in the settings.
 *
 * @package    tool_speedup
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class promo {
    /** @var string LMS Labs website. */
    public const WEBSITE = 'https://lms-labs.com';

    /** @var string All LMS Labs plugins. */
    public const PLUGINS = 'https://lms-labs.com/plugins';

    /** @var string LMS Labs pricing. */
    public const PRICING = 'https://lms-labs.com/pricing';

    /** @var string LMS Hosting Services YouTube channel. */
    public const YOUTUBE = 'https://www.youtube.com/@LMSHostingServices';

    /** @var string LMS Labs on the Moodle Marketplace. */
    public const MARKETPLACE = 'https://marketplace.moodle.com/user/31';

    /** @var array Featured plugins: language string key => [illustration, documentation URL]. */
    public const FEATURED = [
        'fastgrade' => ['grade', 'https://lms-labs.com/docs/fast-grade'],
        'visuallearning' => ['visual', 'https://lms-labs.com/docs/ai-visual-learning'],
        'interactivevideo' => ['video', 'https://lms-labs.com/docs/ai-interactive-video'],
        'courseformat' => ['course', 'https://lms-labs.com/docs/ai-course-format'],
        'contentcreator' => ['path', 'https://lms-labs.com/docs/ai-content-creator'],
        'learningactivities' => ['blocks', 'https://lms-labs.com/docs/ai-learning-activities'],
        'knowledgecheck' => ['quiz', 'https://lms-labs.com/docs/ai-knowledge-check'],
    ];

    /** @var array Quick start steps: language string key => link. */
    public const STEPS = [
        'quicklinks' => 'https://lms-labs.com/docs/ai-dashboard-quick-links',
        'centralconfig' => 'https://lms-labs.com/docs/ai-central-config',
        'credits' => self::PRICING,
        'install' => 'https://lms-labs.com/plugins',
    ];

    /** @var int Number of LMS Labs plugins not shown as tiles. */
    public const MORE = 69;

    /**
     * Template data for the banner.
     *
     * @param \renderer_base $output Renderer.
     * @param bool $full Full banner (true) or compact strip (false).
     * @return array
     */
    public static function banner(\renderer_base $output, bool $full): array {
        $tiles = [];
        foreach (self::FEATURED as $key => [$art, $url]) {
            $tiles[] = ['name' => get_string('promo_plugin_' . $key, 'tool_speedup'), 'art' => $art, 'url' => $url];
        }
        $steps = [];
        $number = 0;
        foreach (self::STEPS as $key => $url) {
            $number++;
            $steps[] = ['number' => $number, 'title' => get_string('promo_step_' . $key, 'tool_speedup'),
                'text' => get_string('promo_step_' . $key . '_desc', 'tool_speedup'), 'url' => $url];
        }
        return [
            'full' => $full,
            'steps' => $steps,
            'logourl' => $output->image_url('lmslabs', 'tool_speedup')->out(false),
            'website' => self::WEBSITE,
            'websitelabel' => preg_replace('~^https://~', '', self::WEBSITE),
            'plugins' => self::PLUGINS,
            'pluginslabel' => preg_replace('~^https://~', '', self::PLUGINS),
            'youtube' => self::YOUTUBE,
            'marketplace' => self::MARKETPLACE,
            'tiles' => $tiles,
            'more' => get_string('promo_more', 'tool_speedup', self::MORE),
        ];
    }
}
