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
 * Brings Speed Up's own navigation to the top of the screen, below Moodle's fixed header.
 *
 * @module     tool_speedup/scroll
 * @copyright  2026 LMS Hosting Services <https://lms-labs.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Scroll to Speed Up's content unless the address already points somewhere on the page.
 */
export const init = () => {
    if (window.location.hash) {
        return;
    }
    const target = document.getElementById('tool-speedup');
    if (!target) {
        return;
    }
    const bar = document.querySelector('nav.navbar.fixed-top, .navbar.fixed-top');
    const offset = (bar ? bar.getBoundingClientRect().height : 0) + 12;
    window.scrollTo(0, Math.max(0, target.getBoundingClientRect().top + window.pageYOffset - offset));
};
