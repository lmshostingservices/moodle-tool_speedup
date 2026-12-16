# Changelog

All notable changes to Speed Up are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [2.0.2] - 2026-12-16

Moodle Marketplace review fixes (MMR-819). Nothing to do after upgrading.

- The LMS Labs banner on Speed Up's pages is now off by default. Sites that already show it keep their choice; turn it on or off under Speed Up settings, "Show the LMS Labs banner".
- The banner no longer links to LMS Labs pricing or sales pages. Its plugin links now open the LMS Labs page on the Moodle Marketplace, and the quick start has three steps instead of four.
- Language strings are plain text with no PHP joins.
- The default buffer folder is created through Moodle's File API (make_temp_directory).
- The scroll-to-Speed-Up behaviour is now an AMD module (tool_speedup/scroll) instead of inline JavaScript.

## [2.0.1] - 2026-12-07

- Code-quality release: passes Moodle's plugin checks (coding style, documentation comments, stylesheet). No changes to features or settings.

## [v2.0.0] - 2026-11-01

### Added

- Guided plan as the home page: four steps (Set up, Quick Check, Collect, Fix), one screen at a time.
- Fixes shown one at a time, ranked by impact, with plain step-by-step instructions, "Show me how" technical detail and a way to confirm each fix worked.
- Fix steps for server set-up problems (OPcache, cache stores, sessions, debug settings, log size) and for every Quick Check result rated fair or poor.
- Live Excimer status in the header, with install instructions and links.
- Start fresh: clear all measurements and fixes and measure again from now.
- Pages open scrolled to Speed Up's own content.

### Changed

- Detailed reports moved behind "All reports".
- Measurements are written after the response is sent and the session is released, with a non-blocking lock and an automatic pause if storage is slow.
- Buffer processing uses one database transaction per run with bulk reads and inserts.
- Site-wide hourly totals, daily roll-up of older page statistics and cached report queries keep admin pages fast on large sites.
- Plugins and tasks that have been uninstalled are hidden, and findings refresh after plugin changes.
- Quick Check's web server test is limited to 20 seconds; Speed Up's own pages and test requests are not recorded.

## [v1.0.0] - 2026-11-01

### Added

First release.

- Always-on, low-overhead recording of every page request: stage timings, database time and queries, session lock wait and hold time, memory, CPU and server errors.
- Plugin attribution from sampled call stacks (Excimer PHP extension), with time split into database, external calls, cache, files, session and PHP code, and the entry point into each plugin.
- Reports: overview, plugins, pages with response time distribution and call trees, background tasks, software security, findings and Quick Check.
- Hourly analysis with evidence grades, impact estimates and verification steps.
- Quick Check: safe, bounded infrastructure probes.
- Daily PHP security release and end-of-life check.
- Performance overview and security checks integrated with Moodle's Check API.
- Supports Moodle 4.4 to 5.3 on PostgreSQL, MySQL and MariaDB.
