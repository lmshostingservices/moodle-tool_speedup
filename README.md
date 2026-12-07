# Speed Up for Moodle™

**Find out exactly what is slowing your Moodle down, and which plugin is responsible.**

## Summary

Speed Up is a free Moodle admin tool from [LMS Labs](https://lms-labs.com) by LMS Hosting Services. It measures every real page request with very low overhead, attributes time to the plugin that caused it, checks your server configuration, and turns all of that into ranked findings with evidence, a fix, and a way to confirm the fix worked.

## Description

Speed Up is free forever, a gift to the Moodle community.

> **One server requirement for plugin names.** Speed Up works on any Moodle 4.4 to 5.3 site straight away. To see *which plugin* is slowing a page, the server also needs the free **Excimer** PHP extension (from the Wikimedia Foundation, used on Wikipedia's live servers). Your host installs it with one command, for example `sudo apt install php8.3-excimer`, then restarts PHP-FPM. Without it, everything else still works.

## How you use it

Open *Site administration > Reports > Speed Up* and follow four steps, one screen at a time:

1. **Set up.** Speed Up checks that recording is on, cron is processing the data and Excimer is installed. Anything not ready shows plain steps to fix it.
2. **Quick Check.** A one-minute, safe test of your database, storage, cache and web server, rated good, fair or poor, with fixes for anything slow.
3. **Collect.** Real users do the testing. Results are reliable after a day of normal use.
4. **Fix.** One fix per screen, ranked by how many hours of waiting it costs your users each day, with numbered steps, "Show me how" technical detail and a way to confirm the fix worked.

The detailed reports (overview, plugins, pages, call trees, background tasks, security, findings, Quick Check results) are one click away under *All reports*.

## What it does

- **Measures real traffic, not a synthetic benchmark.** Every request is timed by stage: start-up, session lock wait, database time and query count, memory, and server errors.
- **Names the plugin that costs time.** With the Excimer PHP extension, Speed Up samples the call stack of a share of requests and charges each sample to the plugin closest to the running code. If a block asks the database for data, that database time counts against the block.
- **Shows where users wait.** Pages are ranked by total waiting time, with typical (median) and slowest-5% times, a response time distribution, the components that own each page's time, and call trees of the slowest requests.
- **Finds problems for you.** An hourly analysis produces findings such as "this plugin adds 160 ms to every request", "requests wait for each other on the session lock", "very many queries on this page" or "background tasks are queued for hours". Each finding has an evidence grade (observed, possible cause, strongly supported), an estimated impact in user-hours per day, what to change, what to keep, and how to confirm it worked.
- **Quick Check.** A safe, bounded set of infrastructure measurements (database round trip and commit, storage latency per folder with fsync, cache store, login page over HTTP with every redirect recorded) that replaces benchmark scores with numbers you can act on.
- **Software security.** A daily check tells you if the PHP serving your web pages is missing security releases (from php.net's security-tagged release list) and whether PHP, Moodle and your database are near end of life. Distribution PHP builds (Ubuntu, Debian, Red Hat) are handled honestly, because they receive fixes without changing the version number.
- **Performance and security checks in core reports.** Speed Up adds checks for OPcache, cache store mappings, session storage, development settings and log table size to *Site administration > Reports > Performance overview*, and a software support check to *Security checks*.
- **Honest about blind spots.** Anything Speed Up cannot measure with its current access is listed as "not observable", never reported as healthy.

## Safety by design

Speed Up runs on live sites, so it is built to never slow them down or break them:

- **Nothing happens while the user waits.** Each measurement is written after the page has been sent and the session released, as one short line in a buffer file. No database writes, network calls or directory scans during page requests. A scheduled task processes the buffer later.
- **Never waits for a lock.** If a buffer file is busy, the measurement is dropped instead. If writing is ever slow (for example a stalled network share), recording pauses on that server for five minutes.
- **Every hook is wrapped** so an unexpected error inside Speed Up can never affect a page.
- **Sampled profiling.** Only a share of requests (5% by default) is profiled, and profiling is skipped automatically when the server is busy. Measured overhead on a Moodle 5.3 test site: about 1 to 2 ms on a typical page (around 1%).
- **Bounded disk use.** If cron stops, the buffer is capped (100 MB by default): the oldest data is discarded and recording pauses. Recording also stops by itself if the buffer has not been processed for two hours.
- **Measured overhead.** Speed Up reports its own cost per request on the dashboard.
- **One switch turns it off.** No core changes, no `config.php` edits, and it never writes to core tables.

## Requirements

- Moodle 4.4, 4.5, 5.0, 5.1, 5.2 or 5.3
- PHP 8.1 or later (as required by your Moodle version)
- PostgreSQL, MySQL or MariaDB
- Optional but recommended: the [Excimer](https://www.mediawiki.org/wiki/Excimer) PHP extension for plugin attribution (`apt install php-excimer` or `pecl install excimer`, then restart PHP). Everything else works without it.

## Installation

1. Download the ZIP and install it from *Site administration > Plugins > Install plugins*, or unzip it into `admin/tool/speedup` (`public/admin/tool/speedup` on Moodle 5.1 and later).
2. Complete the upgrade.
3. Make sure cron runs every minute.
4. Open *Site administration > Reports > Speed Up*. The first results appear a few minutes after cron runs.

## Settings

*Site administration > Plugins > Admin tools > Speed Up settings*

| Setting | Default | Purpose |
| --- | --- | --- |
| Recording | On | Measure page requests. |
| Record requests | 100% | Share of requests measured. Recording adds well under a millisecond. |
| Profile requests | 5% | Share of requests whose call stacks are sampled (needs Excimer). |
| Sampling interval | 10 ms | How often a profiled request's stack is sampled. |
| Skip profiling above this load per CPU | 4 | Automatic back-off on busy servers. |
| Slow request threshold | 2000 ms | Slower requests are kept individually for inspection. |
| Buffer limit | 100 MB | Disk cap if cron stops. |
| Keep statistics | 35 days | Retention of hourly statistics. |
| Keep slow request details | 7 days | Retention of individual requests and call trees. |
| Daily security check | On | Download public PHP release and end-of-life data. |
| Show the LMS Labs banner | On | Information about LMS Labs plugins on Speed Up's pages. |

## How it works

1. **Recording.** Speed Up starts at Moodle's `after_config` hook (the legacy callback on Moodle 4.4). It reads the request start time from PHP, and at shutdown collects timings Moodle already tracks: database reads, writes and time, session lock wait and hold times, peak memory, CPU time and the HTTP status. If the web server sends an `X-Request-Start` header, queue time before PHP started is recorded too.
2. **Profiling.** For sampled requests, Excimer interrupts PHP on a timer and records the call stack. Stacks are compacted to file paths relative to the Moodle code and function names only, never line numbers, arguments or values.
3. **Buffering.** Each request appends one line, with an exclusive append lock, to one of 16 small files per web server in `$CFG->tempdir/tool_speedup/buffer`. Files rotate at 8 MB, so a single server never holds more than 128 MB before cron processes it, and the *Buffer limit* setting caps the total.
4. **Processing.** Every minute a scheduled task renames buffer files and processes files renamed in the previous run, so no file is read while a process might still write to it. Records become hourly statistics per page and user group, with a fixed-bucket histogram so percentiles can be merged across hours.
5. **Attribution.** Each stack sample is mapped to Moodle components using Moodle's own plugin directory list. The owner is the plugin closest to the running code; cache stores and log stores are treated as working on behalf of their caller. The innermost frame decides whether time was database, external call, cache, file, session or PHP code.
6. **Analysis.** Hourly, rules with minimum sample sizes turn statistics into findings, which are updated, reopened or resolved automatically.

## Privacy

Speed Up records page paths (for example `/course/view.php`, or a web service function name), timings and a user group (guest or signed-in user). It never stores user IDs, IP addresses, parameter values, cookies, form content or page content. The plugin implements the Privacy API as storing no personal data.

## External connections

Speed Up makes no external connections during page requests and sends no information about your site to anyone. The optional daily security check downloads public data from:

- `https://www.php.net/releases/index.php` (PHP releases, including security tags)
- `https://endoflife.date/api/` (support dates for PHP, Moodle and your database)

You can turn it off with the *Daily security check* setting. The LMS Labs banner uses images bundled with the plugin and loads nothing from external servers; it can be turned off with *Show the LMS Labs banner*.

## Support

- Documentation and tutorials: [lms-labs.com](https://lms-labs.com) and [YouTube](https://www.youtube.com/@LMSHostingServices)
- More plugins: [lms-labs.com/plugins](https://lms-labs.com/plugins) and the [Moodle Marketplace](https://marketplace.moodle.com/user/31)

## License

Copyright 2026 LMS Hosting Services.

This program is free software: you can redistribute it and/or modify it under the terms of the GNU General Public License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any later version.

Moodle™ is a registered trademark of Moodle Pty Ltd. LMS Labs is not affiliated with or endorsed by Moodle Pty Ltd.
