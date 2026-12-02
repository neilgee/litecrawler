=== LiteCrawler ===
Tags: cache, litespeed, preload, sitemap, crawler
Requires at least: 5.8
Requires PHP: 7.4
Stable tag: 0.1.36
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Warms public pages listed in XML sitemaps using low-volume HTTP GET requests.

== Installation ==
1. Upload the ZIP using Plugins > Add New > Upload Plugin and activate.
2. Open Settings > LiteCrawler, or LiteSpeed Cache > LiteCrawler when LiteSpeed Cache is active.
3. Confirm the correct sitemap path (Yoast normally /sitemap_index.xml; WordPress core /wp-sitemap.xml).
4. Start with 3 URLs per batch and a 2-second delay.
5. Save settings, then Run One Batch Now. Inspect the results.
6. Enable Automatic warming if working.
7. Once the initial crawl completes, optionally enable Continuous cache maintenance. It is off by default.

== Notes ==
- LiteCrawler is available under Settings > LiteCrawler, with an additional entry under LiteSpeed Cache when active. No top-level menu entry is created.
- This plugin does not replace LiteSpeed Cache. Keep LiteSpeed Cache enabled and page caching configured.
- The Purge & Warm Cache button uses LiteSpeed's public page-cache-only purge method (LSCWP v7.7+), not a full object/CSS/JS cache purge. Automatic warming must be enabled.
- If Continuous cache maintenance is enabled, LiteSpeed full-page-cache purge hooks also restart full warming on the next cron tick, even if the separate Rewarm after full purge option is off. When maintenance is disabled, full-purge rewarming remains opt-in. Neither feature detects CDN-only purges.
- In maintenance mode, known LiteSpeed post/URL/front-page purges queue affected canonical sitemap URLs for priority rewarming; they do not restart the whole sitemap. Purged related archives or tag pages are picked up in a later scan. Without maintenance, original repeat-cycle behaviour is preserved.
- Only public, same-host URLs with no query strings are warmed. No cookies are sent and HTTP redirects are not followed.
- Paths for login, admin, cart, checkout, and account are skipped; extend exclusions for custom protected routes before use.
- XML sitemap indexes and up to 25 sitemap documents / 3,000 URLs are supported.
- Processing is batched every five minutes through WP-Cron. If WP-Cron is disabled, set up a server cron to call wp-cron.php.
- With maintenance disabled, the normal full cycle repeats no more frequently than 24 hours after the previous sitemap refresh, once its queue finishes. With maintenance enabled, scans run on every five-minute cron tick using the existing batch/delay limits, with no pause between passes. Each pass starts with URLs without a confirmed cache HIT, then checks the remaining URLs. Sitemap refresh is still controlled separately (default 24 hours) and does not erase the existing report.
- HTML responses are fully fetched; avoid aggressive settings on shared hosting. Maintenance cannot know whether an arbitrary URL is already cached without a GET: existing HITs are served by LiteSpeed, while MISS responses can warm the cache. This is a rolling cache scan, not a magic server-side cache inventory; a full CDN/proxy purge cannot be detected from LiteSpeed hooks.
- A missing x-litespeed-cache header can mean no caching, bypass, or a proxy stripping the header.
- LiteCrawler's request history is bounded to 3,000 records and approximately 1 MiB of serialized log data. In maintenance, each URL's latest result is replaced rather than creating unbounded rows. The queue is limited to 3,000 sitemap URLs.
- The plugin keeps its settings, queue, logs, and pending-purge flag non-autoloaded in wp_options.
- After a successful Purge & Warm Cache request, existing results and progress are cleared immediately while the next cron run rebuilds the sitemap. An automatic purge during an active batch is shown as a queued, empty cycle until the next run.
- This is an initial testing build; test on a staging/development site before production use.

== Cache warming and verification ==
- LiteCrawler fetches the complete public response with one anonymous GET per eligible URL, recording the initial cache status. It does not automatically make a second request after a MISS.
- A cache HIT confirms that the page was served from LiteSpeed cache. An initial MISS is recorded as Crawled (green), not as a failure; a MISS can be warmed by the request itself.
- The normal warming queue remains a five-minute WP-Cron task. Continuous maintenance uses the same batch and delay limits.
- A single 4-column, paginated report provides All, Cached, Not Cached, Redirects, Cache Unknown, Errors and Crawled filters. Search URLs across the saved results using partial URL matches, optionally combined with a status filter.
- Manual CheckCache remains available for Crawled, Not Cached and Cache Unknown results; Recheck remains available for errors. These manual actions make one GET without changing the scheduled queue, and can confirm Crawled -> Cached or Crawled -> Not Cached.
- The first response and any later manual CheckCache response headers, timestamps, errors and redirect locations remain in the CSV.
- A HIT can vary by device, cookies, CDN, or cache purge state. CheckCache describes the observed response at the time of checking, not a permanent promise that the URL stays cached.

== Changelog ==
= 0.1.36 =
* Maintenance release to verify native WordPress upgrade installation. No changes to core plugin functionality.

= 0.1.35 =
* Add native WordPress update checks for official GitHub releases, cached for 12 hours.
* Validate stable release tags and exact version-specific ZIP URLs; cache failed requests briefly.


= 0.1.34 =
* Harden same-origin URL validation and use WordPress safe HTTP requests without redirects.
* Reject sitemap DTD/entity declarations and oversized XML/HTML responses.
* Serialize crawl and administrative writes using a MySQL/MariaDB advisory lock; fail closed if unavailable.
* Recognize explicit LiteSpeed no-cache directives without adding extra requests. Record cache-control headers in CSV exports.
* Bound remote diagnostic fields, harden CSV export and sanitize server information.
* Preserve settings and existing crawl state. Test on staging before updating production.

= 0.1.33 =
* Remove the redundant Settings link from the dependency error notice.

= 0.1.32 =
* Add native administrator notices for missing or unavailable LiteSpeed Cache.
* Pause scheduled and manual warming, URL checks and purge-and-warm when runtime dependency checks fail; resume when restored without clearing settings or queues.
* Add System Information and warn when saved successful responses contain no LiteSpeed HIT/MISS headers. Missing headers alone do not pause crawling.
* No additional HTTP requests for dependency diagnostics.

= 0.1.31 =
* Rename plugin directory, main file, admin slug, class, options and cron hooks to LiteCrawler.
* Remove legacy migration and obsolete maintenance state. Fresh installation required; previous settings and results are not imported.

= 0.1.30 =
* Start maintenance on the next cron tick after a full crawl and repeat continuously without a six-hour pause.
* Prioritize URLs without confirmed cache HITs at the start of every maintenance round, while checking every URL once per round.
* Remove the maintenance pause setting; preserve existing crawl progress, Settings link and purge handling.

= 0.1.29 =
* Add a Settings action link on the Installed Plugins screen.

= 0.1.28 =
* Remove the optional automatic second GET after initial cache MISSes, including the setting, save handler, and related interface text. Manual CheckCache remains available.
* Add 8px padding to the sitemap URL/path field, and remove the redundant explanatory text below the results.
* Keep existing crawl, maintenance, targeted rewarming, menu placement, LS icon, and saved queue data intact.

= 0.1.23 =
* Fix missing LiteCrawler sidebar icon by using a self-contained LiteSpeed-style SVG data URI rather than reusing the LiteSpeed Cache menu value, which may rely on menu-specific CSS. No crawling, cache, cron, or saved-settings changes.

= 0.1.21 =
* Remove the upgrade-specific note from the Continuous cache maintenance settings description. No behaviour changes.

= 0.1.20 =
* Add a dedicated LiteCrawler WordPress admin menu, reusing the LiteSpeed Cache menu icon when the cache plugin is active. Fall back to the WordPress performance icon when it is not.
* Add LiteSpeed Cache > LiteCrawler as a secondary menu entry. Both open the existing settings and results screen.
* Keep existing Settings > LiteCrawler URLs accessible without showing a third visible menu item; redirect form actions to the top-level LiteCrawler screen. No crawling/cache/cron changes.

= 0.1.19 =
* Add opt-in Continuous cache maintenance. After the initial crawl finishes, cycle through sitemap URLs in limited batches and warm any cache MISSes detected by anonymous GETs. Cache HITs are not forcibly regenerated.
* Add adjustable pause between maintenance sweeps (default 6 hours), with sitemap refresh at its separately configured interval. Ongoing scans are not rewound by the sitemap refresh interval.
* Prioritize single-URL/post/front-page purges from LiteSpeed post-purge hooks, without restarting the entire sitemap. Full LSCache purges still restart the full crawl when maintenance is enabled.
* Keep existing cron, result filters, compact CheckCache actions, CSV, optional verification, security exclusions and current saved settings. Maintenance is disabled by default on upgrade.
* Maintenance results replace each URL's previous record to avoid endlessly growing logs. WP-Cron must be working for automatic maintenance.


= 0.1.18 =
* Rename Crawled - Not Verified results to Crawled, coloured green to indicate a successful HTTP request without claiming a confirmed cache HIT.
* Rename the Not Verified filter to Crawled. Keep the existing internal category key and stored records for backwards compatibility.
* Use compact CheckCache action labels for Crawled, Not Cached and Cache Unknown results; retain Recheck for request errors. Confirmed Cached rows have no action button.
* Make checking and retrying error/unknown records update the visible status using the latest GET, while preserving original and check response details in the CSV.
* Adjust batch summary wording and inline guidance to match the simplified reporting. Scheduled warming, optional automatic second GET and purge logic remain unchanged.

= 0.1.17 =
* Add Verify cache after initial MISS under Batch Settings, off by default. When disabled, LiteCrawler issues only one anonymous GET per eligible URL.
* When enabled, preserve the existing behaviour: delay and make one follow-up GET only for initial 200/MISS responses.
* Distinguish unverified initial misses from actual cache failures in Last Batch reporting; retain Crawled - Not Verified in Request Results.
* Show accurate setting-dependent help text, clarifying that a first MISS does not mean cache warming failed.
* Keep existing settings, queue, current-cycle logs, WP-Cron, manual Recheck, and purge workflow unchanged. On upgrade, the new verification option defaults to off until enabled.

= 0.1.16 =
* Show the installed plugin version dynamically beside the LiteCrawler heading.
* Add an all-results URL search above Request Results status filters, with partial case-insensitive matching, a Clear link, and no-match feedback.
* Combine URL search with status filters, category counts, pagination, page jump and individual Recheck; preserve the search term during navigation.
* Display commas instead of semicolons in the Queue / processed status line.
* Simplify sitemap field example to /sitemap_index.xml.
* Add visible spacing above the Cache Unknown explanation.
* No changes to cache warming requests, scheduled batches, purge handling, settings or stored results.


= 0.1.15 =
* Immediately reset progress and clear the previous Request Results log after LiteSpeed confirms a full purge has been queued for rewarming. Keep the existing sitemap URL count and process new requests on the next cron run.
* Avoid stale results during automatic full purges triggered while a warming batch is active. Prevent manual Purge & Warm Cache while the crawler is busy.
* Place blank-line spacing between the four italic help paragraphs under Request Results.
* Use commas rather than semicolons in the Last Batch status, including older stored batch formats.
* Preserve saved settings, scheduled jobs, regular warming logic and cache-exclusion behaviour.


= 0.1.14 =
* Move Download Results CSV below the results table and pagination, and remove the duplicate count summary above the filters.
* Mark results as belonging to the previous cycle while a full-purge rewarm is queued; retain them until the new sitemap has been read successfully.
* Apply a one-time, backwards-compatible autoload-off migration for the existing settings, queue, request log and pending-purge options.
* Bound each cycle's serialized request log to approximately 1 MiB, in addition to the existing 3,000-record limit. Older records are trimmed first when the cap is reached; previous cycles are still replaced.
* Preserve existing settings, current queue, cron schedule, saved results, and LiteSpeed purge/warming behaviour.


= 0.1.13 =
* Add Purge & Warm Cache using LiteSpeed's page-cache-only purge API, queueing a sitemap rebuild and rate-limited warming for the next cron run.
* Add opt-in automatic queue restart after full LiteSpeed page-cache purges; use documented post-purge hooks and ignore individual post/URL purges.
* Show queued and started after-purge warming status, guard against duplicate manual requests, and retain existing cron, batch settings and security protections.
* Existing installations retain saved settings and queues. Automatic full-purge rewarming defaults to off until explicitly enabled.


= 0.1.12 =
* Position Batch Settings immediately above the introductory warm-cache description and controls.
* Separate Redirects, Cache Unknown, and Errors filters; show mutually exclusive result totals.
* Add First, Previous, page selector with Go, Next, and Last navigation while preserving the chosen filter and Request Results anchor.
* Display the four explanatory sentences on their own italic lines, with CSV information on the final line.
* Keep LiteSpeed Cache and LiteCrawler settings, cron hooks, queue and historical results unchanged.

= 0.1.11 =
* Simplify sitemap field example text by removing the same-hostname note.
* No functional changes.

= 0.1.10 =
* Add a Batch Settings heading above Automatic warming, matching the Status and Request Results headings.
* No changes to settings, queues, cached results, cron schedules, or HTTP request behaviour.

= 0.1.9 =
* Automatically verify each new initial cache MISS with a second complete, rate-limited anonymous request before recording the result.
* Remove the separate manual Verify Next Batch workflow; retain an individual Recheck control for unresolved URLs.
* Simplify the report to Crawled -> Cached / Not Cached / Not Verified statuses and one filtered four-column table.
* Add request-results anchors to filters, pagination and post-action returns.
* Report the last batch using final cached/not-cached counts; preserve previous settings, old log entries, queue positions, and scheduled cron hooks.
* Use a soft processing-time budget to reduce impact on shared PHP hosting.



= 0.1.8 =
* Replace three report tables with one paginated four-column results table and filters for All, Cached, Unverified, Issues and Verified.
* Add a manual choice to verify new cache misses or recheck previously verified MISS to MISS results. Update the saved result and verification time on recheck.
* After verifying, open the Verified filter automatically so results are immediately visible.
* Classify HTTP 301/302/303/307/308 as Redirect instead of HTTP Error; retain redirect locations in CSV output.
* Keep the existing site settings, queue, historical request log, cron hook and cache-warming request behaviour.


= 0.1.7 =
* Reduce all admin results tables to Time, URL, HTTP Status, and Cache Result.
* Combine initial cache state and any verification result into one readable label (for example, MISS → HIT).
* Add Recently Verified URLs, ordered by verification time so results appear immediately after a manual batch.
* Replace repetitive last-response messages with a concise Last Batch summary.
* Keep the detailed cache headers, request errors and verification diagnostics in CSV exports.
* Preserve existing options, current queue, request logs, manual verification and WP-Cron scheduling.


= 0.1.6 =
* Add optional manual batched cache-miss verification, recording status and LiteSpeed cache header per URL.
* Extend the Request Results table and CSV export with verification columns and summary.
* Remove the outdated v0.1.4 logging notice.
* Preserve saved settings, existing request records, queue state, and WP-Cron schedule.


= 0.1.5 =
* Use initial capitals and clearer text in admin notices (Settings Saved, Batch Run Completed, Queue Reset).
* No changes to cache warming, saved settings, or cron jobs.

= 0.1.4 =
* Add per-URL request results with HTTP status, LiteSpeed cache header, and request errors.
* Add an exceptions table and downloadable CSV report.
* Preserve existing settings and queue state when updating; previous cycles cannot be reconstructed.

= 0.1.3 =
* Updated plugin author to Neil Gowran and author website to https://wpbeaches.com.
* No changes to plugin functionality, stored settings, or scheduled jobs.

= 0.1.2 =
* Completed WordPress plugin metadata (minimum WordPress version, author URL, license URL and text domain).
* No changes to caching, cron scheduling, plugin folder, or saved settings.

= 0.1.1 =
* Renamed the plugin to LiteCrawler.
