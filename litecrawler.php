<?php
/**
 * Plugin Name: LiteCrawler
 * Description: Lightweight XML sitemap cache warmer for WordPress, including LiteSpeed Cache sites without server-side crawler access.
 * Version: 0.1.36
 * Update URI: https://updates.wpbeaches.com/litecrawler
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Author: Neil Gowran
 * Author URI: https://wpbeaches.com
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: litecrawler
 */

if (!defined('ABSPATH')) { exit; }

final class LiteCrawler {
    const OPT = 'litecrawler_settings';
    const STATE = 'litecrawler_state';
    const HOOK = 'litecrawler_tick';
    const LOCK = 'litecrawler_lock'; // Legacy transient cleanup on deactivation.
    const MAX_PAGE_BYTES = 16777216; // 16 MiB HTML safety limit.
    private static $lock_name = '';
    const INTERVAL = 300;
    const LOG = 'litecrawler_request_log';
    const MAX_LOG = 3000;
    const MAX_LOG_BYTES = 1048576; // 1 MiB serialized request log
    const REWARM_PENDING = 'litecrawler_rewarm_pending';
    const TARGETS = 'litecrawler_targeted_urls';
    const MAX_TARGETS = 300;
    // Prevent duplicate restarts when LiteSpeed fires several full-purge hooks
    // in one request. Do not start network requests in a purge callback.
    private static $full_purge_seen = false;
    private static $manual_purge = false;

    public static function init() {
        add_filter('cron_schedules', array(__CLASS__, 'schedules'));
        add_action(self::HOOK, array(__CLASS__, 'tick'));
        add_action('admin_notices', array(__CLASS__, 'dependency_notice'));
        add_action('admin_menu', array(__CLASS__, 'menu'), 100);
        add_filter('plugin_action_links_' . plugin_basename(__FILE__), array(__CLASS__, 'plugin_action_links'));
        add_action('admin_head', array(__CLASS__, 'submenu_icon_css'));
        add_action('admin_post_litecrawler_save', array(__CLASS__, 'save'));
        add_action('admin_post_litecrawler_run', array(__CLASS__, 'run_now'));
        add_action('admin_post_litecrawler_reset', array(__CLASS__, 'reset'));
        add_action('admin_post_litecrawler_export', array(__CLASS__, 'export_log'));
        add_action('admin_post_litecrawler_recheck', array(__CLASS__, 'recheck_url'));
        add_action('admin_post_litecrawler_purge_warm', array(__CLASS__, 'purge_and_warm'));
        // LiteSpeed documents these as post-purge hooks. Partial URL/post
        // purges deliberately do not restart the entire sitemap queue.
        add_action('litespeed_purged_all_lscache', array(__CLASS__, 'after_full_page_purge'));
        add_action('litespeed_purged_pages', array(__CLASS__, 'after_all_pages_purge'));
        add_action('litespeed_purged_all', array(__CLASS__, 'after_full_purge'));
        // Per-URL and per-post purges only queue their own canonical sitemap
        // URL; they never reset the full crawl or send requests in the hook.
        add_action('litespeed_purged_link', array(__CLASS__, 'after_url_purge'), 10, 1);
        add_action('litespeed_purged_post', array(__CLASS__, 'after_post_purge'), 10, 1);
        add_action('litespeed_purged_frontpage', array(__CLASS__, 'after_frontpage_purge'));

        add_action('init', array(__CLASS__, 'maybe_schedule'));
    }
    /** Check runtime flags, not the proxy-facing Server HTTP header. */
    private static function dependency_issue() {
        if (!defined('LSCWP_V')) { return 'missing'; }
        if (defined('LITESPEED_DISABLE_ALL') && LITESPEED_DISABLE_ALL) { return 'disabled'; }
        if (defined('LITESPEED_ON') && !LITESPEED_ON) { return 'disabled'; }
        if (defined('LITESPEED_ALLOWED') && !LITESPEED_ALLOWED) { return 'unsupported'; }
        return '';
    }
    private static function dependency_message($issue) {
        $messages = array(
            'missing' => 'The LiteSpeed Cache plugin is not active. Install and activate LiteSpeed Cache.',
            'disabled' => 'LiteSpeed Cache reports that caching is disabled. Enable page caching in LiteSpeed Cache.',
            'unsupported' => 'LiteSpeed Cache reports that the caching environment is unavailable. Check your server or QUIC.cloud configuration.',
        );
        return isset($messages[$issue]) ? $messages[$issue] . ' Crawling is paused.' : '';
    }
    public static function dependency_notice() {
        if (!current_user_can('manage_options')) { return; }
        $issue = self::dependency_issue();
        if (!$issue) { return; }
        echo '<div class="notice notice-error"><p><strong>LiteCrawler:</strong> '.esc_html(self::dependency_message($issue)).'</p></div>';
    }
    /** Existing crawl responses provide evidence without extra HTTP requests. */
    private static function cache_evidence() {
        $log = (array) get_option(self::LOG, array());
        $observed = false;
        foreach ($log as $r) {
            if (!is_array($r)) { continue; }
            foreach (array(array('status', 'cache'), array('verification_status', 'verification_cache')) as $fields) {
                if ((int) ($r[$fields[0]] ?? 0) !== 200) { continue; }
                $observed = true;
                if (preg_match('/(?:^|[,\s])(hit|miss)(?:[,\s]|$)/i', (string) ($r[$fields[1]] ?? ''))) { return 'Detected in saved results'; }
            }
        }
        return $observed ? 'Not detected in saved responses' : 'Not yet verified';
    }
    private static function system_information($settings) {
        $issue = self::dependency_issue();
        $evidence = self::cache_evidence();
        if (!$issue && $evidence === 'Not detected in saved responses') {
            echo '<div class="notice notice-warning inline"><p><strong>LiteCrawler:</strong> No LiteSpeed HIT/MISS headers were found in saved successful responses. Check page caching, exclusions and proxy headers. Crawling is not paused on this evidence alone.</p></div>';
        }
        $rows = array(
            'LiteSpeed Cache plugin' => defined('LSCWP_V') ? 'Active ('.LSCWP_V.')' : 'Inactive or missing',
            'Web server' => isset($_SERVER['SERVER_SOFTWARE']) && is_string($_SERVER['SERVER_SOFTWARE'])
                ? sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE'])) : 'Unknown',
            'LiteSpeed server type' => defined('LITESPEED_SERVER_TYPE') ? (string) LITESPEED_SERVER_TYPE : 'Unknown',
            'LiteSpeed page cache' => $issue ? 'Unavailable according to runtime checks' : $evidence,
            'PHP version' => PHP_VERSION,
            'Crawler availability' => $issue ? 'Paused' : (empty($settings['enabled']) ? 'Manual only (automatic warming off)' : 'Ready'),
        );
        echo '<h2>System Information</h2><table class="widefat striped" style="max-width:760px"><tbody>';
        foreach ($rows as $label => $value) { echo '<tr><th scope="row">'.esc_html($label).'</th><td>'.esc_html($value).'</td></tr>'; }
        echo '</tbody></table>';
    }
    public static function defaults() {
        return array('enabled' => 0, 'rewarm_on_purge' => 0,
            'maintenance' => 0,
            'sitemap' => '/sitemap_index.xml', 'per_batch' => 3, 'delay' => 2, 'refresh_hours' => 24);
    }
    public static function settings() {
        return wp_parse_args((array) get_option(self::OPT, array()), self::defaults());
    }
    public static function schedules($schedules) {
        $schedules['litecrawler_five_min'] = array('interval' => self::INTERVAL, 'display' => 'Every five minutes (LiteCrawler)');
        return $schedules;
    }
    public static function activate() {
        if (!wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(time() + 120, 'litecrawler_five_min', self::HOOK);
        }
    }
    public static function deactivate() {
        wp_clear_scheduled_hook(self::HOOK);
        delete_transient(self::LOCK);
        delete_option(self::REWARM_PENDING);
        delete_option(self::TARGETS);
    }
    /** Serialize workers and manual mutations using a connection-scoped database lock. */
    private static function acquire_lock() {
        global $wpdb;
        if (self::$lock_name !== '') { return false; }
        $name = hash('sha256', DB_NAME . '|' . $wpdb->options . '|litecrawler');
        // MySQL/MariaDB advisory locks are atomic and released on disconnect.
        // Fail closed if the hosting database does not support the lock.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A live advisory lock cannot be cached.
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $name)) !== '1') { return false; }
        self::$lock_name = $name;
        return true;
    }
    private static function release_lock() {
        global $wpdb;
        if (self::$lock_name === '') { return; }
        $name = self::$lock_name;
        self::$lock_name = '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the live connection lock.
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
    }
    public static function maybe_schedule() {
        if (!wp_next_scheduled(self::HOOK)) { self::activate(); }
    }
    private static function queue_after_purge($source) {
        $s = self::settings();
        // An explicit button click works even when automatic purge detection
        // is not enabled. Both modes need a scheduled warming worker.
        if (self::$full_purge_seen || !$s['enabled'] ||
            (!self::$manual_purge && empty($s['rewarm_on_purge']) && empty($s['maintenance']))) {
            return;
        }
        self::$full_purge_seen = true;
        update_option(self::REWARM_PENDING, array(
            'requested_at' => time(),
            'source' => $source,
        ), false);
        delete_option(self::TARGETS);
        // The page cache has been purged. Previous HITs must not be shown as
        // current results. Clear reporting and progress immediately, but wait
        // for cron to rebuild the sitemap and make any network requests.
        // When a crawl is already running, defer the storage reset to cron to
        // avoid racing with the in-flight batch's final state/log writes.
        if (self::$manual_purge && self::$lock_name !== '') {
            self::clear_for_queued_rewarm();
        } elseif (self::acquire_lock()) {
            try { self::clear_for_queued_rewarm(); }
            finally { self::release_lock(); }
        }
    }
    /** Retain the URL count for display but reset progress and old results. */
    private static function clear_for_queued_rewarm() {
        $state = self::state();
        $fresh = self::initial_state();
        $fresh['urls'] = isset($state['urls']) && is_array($state['urls']) ? $state['urls'] : array();
        $fresh['last_result'] = 'Rewarming queued after LiteSpeed purge';
        update_option(self::STATE, $fresh, false);
        delete_option(self::LOG);
    }
    public static function after_full_page_purge() {
        self::queue_after_purge(self::$manual_purge ? 'Purge & Warm Cache' : 'LiteSpeed Purge All LSCache');
    }
    public static function after_all_pages_purge() {
        self::queue_after_purge('LiteSpeed Purge All Pages');
    }
    public static function after_full_purge() {
        self::queue_after_purge('LiteSpeed Purge All');
    }
    /** Enqueue a published, same-site, sitemap-listed URL for the next tick. */
    private static function enqueue_target($url) {
        $s = self::settings();
        if (empty($s['enabled']) || empty($s['maintenance']) ||
            get_option(self::REWARM_PENDING, false)) { return; }
        if (!is_string($url) || $url === '') { return; }
        if ($url[0] === '/' && strpos($url, '//') !== 0) { $url = home_url($url); }
        if (!self::allowed_url($url) || self::excluded($url)) { return; }
        $state = self::state();
        // The initial full crawl is already queued; do not duplicate it.
        if (empty($state['urls']) || $state['cursor'] < count($state['urls']) ||
            !in_array($url, $state['urls'], true)) { return; }
        $targets = (array) get_option(self::TARGETS, array());
        if (in_array($url, $targets, true) || count($targets) >= self::MAX_TARGETS) { return; }
        $targets[] = $url;
        update_option(self::TARGETS, $targets, false);
    }
    public static function after_url_purge($url) {
        self::enqueue_target($url);
    }
    public static function after_post_purge($post_id) {
        if (!is_numeric($post_id) || (int) $post_id <= 0) { return; }
        $url = get_permalink((int) $post_id);
        if (is_string($url)) { self::enqueue_target($url); }
    }
    public static function after_frontpage_purge() {
        self::enqueue_target(home_url('/'));
    }
    /** Replace the last result for an URL during maintenance to keep one row per URL. */
    private static function replace_result(&$log, $record) {
        foreach ($log as $i => $saved) {
            if (is_array($saved) && ($saved['url'] ?? '') === $record['url']) {
                $log[$i] = $record;
                return;
            }
        }
        $log[] = $record;
    }
    public static function purge_and_warm() {
        if (!current_user_can('manage_options')) { wp_die('Not allowed'); }
        check_admin_referer('litecrawler_purge_warm');
        if (self::dependency_issue()) { self::redirect('dependency_paused'); }
        $s = self::settings();
        if (empty($s['enabled'])) { self::redirect('purge_disabled'); }
        if (get_option(self::REWARM_PENDING, false)) { self::redirect('purge_pending'); }
        // Do not purge while a batch is writing results. The manual button
        // will immediately clear the queue and log after LiteSpeed notifies us.
        // Current LSCWP exposes a public page-cache-only purge method (v7.7+),
        // but does not register a litespeed_purge_all_lscache action. Do not
        // fall back to litespeed_purge_all, which also flushes other caches.
        if (!is_callable(array('\LiteSpeed\Purge', 'purge_all_lscache'))) {
            self::redirect('purge_unavailable');
        }
        if (!self::acquire_lock()) { self::redirect('busy'); }
        self::$manual_purge = true;
        try {
            \LiteSpeed\Purge::purge_all_lscache('LiteCrawler Purge & Warm Cache');
        } finally {
            self::$manual_purge = false;
            self::release_lock();
        }
        // A hook's existence doesn't guarantee the purge completed. Require
        // LiteSpeed's post-purge callback before claiming warming was queued.
        self::redirect(get_option(self::REWARM_PENDING, false) ? 'purge_queued' : 'purge_unavailable');
    }
    /** Keep only current-cycle records, up to 3,000 rows or 1 MiB. */
    private static function bound_request_log($records) {
        if (count($records) > self::MAX_LOG) {
            $records = array_slice($records, -self::MAX_LOG);
        }
        // This runs once per batch, not once per URL, to reduce CPU overhead.
        $bytes = strlen(maybe_serialize($records));
        while ($bytes > self::MAX_LOG_BYTES && count($records) > 1) {
            // Remove the oldest records in one slice rather than repeatedly
            // reserializing a very large array record by record.
            $drop = max(1, min(count($records) - 1,
                (int) ceil(count($records) * (1 - self::MAX_LOG_BYTES / $bytes)) + 2));
            $records = array_slice($records, $drop);
            $bytes = strlen(maybe_serialize($records));
        }
        return array_values($records);
    }

    private static function initial_state() {
        return array('urls' => array(), 'cursor' => 0, 'refreshed' => 0, 'completed' => 0,
            'last_run' => 0, 'last_result' => '', 'last_error' => '',
            'hit' => 0, 'miss' => 0, 'other' => 0, 'last_batch' => array(),
            'rewarm_started' => 0, 'rewarm_source' => '',
            'maintenance_cursor' => 0, 'maintenance_started' => 0,
            'maintenance_completed' => 0,
            'maintenance_round' => 0, 'maintenance_hit' => 0,
            'maintenance_miss' => 0, 'maintenance_other' => 0,
            'last_sitemap_attempt' => 0);
    }
    private static function state() {
        return wp_parse_args((array) get_option(self::STATE, array()), self::initial_state());
    }
    private static function allowed_url($url, $allow_query = false) {
        if (!is_string($url) || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url) || strpos($url, '\\') !== false) { return false; }
        $p = wp_parse_url($url);
        $home = wp_parse_url(home_url('/'));
        if (!is_array($p) || !is_array($home) || empty($p['host']) || empty($home['host'])) { return false; }
        $scheme = strtolower($p['scheme'] ?? '');
        if (!in_array($scheme, array('https', 'http'), true) || $scheme !== strtolower($home['scheme'] ?? '')) { return false; }
        if (strcasecmp($p['host'], $home['host']) !== 0) { return false; }
        if (isset($p['user']) || isset($p['pass']) || isset($p['fragment'])) { return false; }
        $port = (int) ($p['port'] ?? ($scheme === 'https' ? 443 : 80));
        $home_port = (int) ($home['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($port !== $home_port || !in_array($port, array(80, 443), true)) { return false; }
        if (!$allow_query && isset($p['query']) && $p['query'] !== '') { return false; }
        $path = (string) ($p['path'] ?? '/');
        // Reject ambiguous encodings and paths that can normalize to excluded endpoints.
        $decoded = rawurldecode($path);
        if (preg_match('~[\x00-\x1f\x7f]|(?:^|/)\.{1,2}(?:/|$)~', $decoded) ||
            strpos($decoded, '\\') !== false || preg_match('/%(?:2f|5c|25|3f|23)/i', $path)) { return false; }
        return true;
    }
    private static function excluded($url) {
        $path = strtolower(rawurldecode((string) wp_parse_url($url, PHP_URL_PATH)));
        return (bool) preg_match('~(?:^|/)(wp-admin|wp-login\.php|wp-json|xmlrpc\.php|wp-cron\.php|wp-signup\.php|wp-activate\.php|wp-comments-post\.php|cart|checkout|my-account|account|login|logout|register|order-pay|order-received)(?:/|$)~i', $path);
    }
    private static function fetch_xml($url) {
        if (!self::allowed_url($url, true) || self::excluded($url)) { return new WP_Error('unsafe_url', 'Sitemap URL is outside the allowed site or path.'); }
        $res = wp_safe_remote_get($url, array('timeout' => 12, 'redirection' => 0, 'limit_response_size' => 2097152, 'user-agent' => 'LiteCrawler/0.1.1 (+'.home_url('/').')', 'headers' => array('Accept' => 'application/xml,text/xml;q=0.9,*/*;q=0.5')));
        if (is_wp_error($res)) { return $res; }
        if (wp_remote_retrieve_response_code($res) !== 200) { return new WP_Error('http', 'Sitemap returned HTTP '.wp_remote_retrieve_response_code($res)); }
        $body = wp_remote_retrieve_body($res);
        // Standard WordPress sitemaps are UTF-8 XML and need no DTD or entities.
        if (strlen($body) >= 2097152) { return new WP_Error('xml', 'Sitemap reached its 2 MiB safety limit.'); }
        $unsupported_encoding = preg_match('/\A(?:\xEF\xBB\xBF)?<\?xml\s[^?]*\bencoding\s*=\s*([\'"])([^\'"]+)\1/i', $body, $encoding) &&
            !in_array(strtoupper($encoding[2]), array('UTF-8', 'US-ASCII'), true);
        if (strpos($body, "\0") !== false || preg_match('//u', $body) !== 1 ||
            $unsupported_encoding || preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', $body)) {
            return new WP_Error('xml', 'Sitemap exceeded its safety limit or contains unsupported XML declarations.');
        }
        if (!function_exists('simplexml_load_string')) { return new WP_Error('xml', 'PHP SimpleXML extension is missing.'); }
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($xml === false) { return new WP_Error('xml', 'Invalid sitemap XML.'); }
        return $xml;
    }
    private static function sitemap_url($setting) {
        if (strpos($setting, '/') === 0 && strpos($setting, '//') !== 0) {
            return home_url($setting);
        }
        return $setting;
    }
    private static function collect($root) {
        $pending = array($root);
        $seen = array(); $urls = array(); $max_indexes = 25; $max_urls = 3000;
        while ($pending && count($seen) < $max_indexes && count($urls) < $max_urls) {
            $sitemap = array_shift($pending);
            if (isset($seen[$sitemap])) { continue; }
            $seen[$sitemap] = true;
            $xml = self::fetch_xml($sitemap);
            if (is_wp_error($xml)) { return $xml; }
            $root_name = strtolower($xml->getName());
            if ($root_name === 'sitemapindex') {
                foreach ($xml->sitemap as $node) {
                    $url = trim((string) $node->loc);
                    if (self::allowed_url($url, true) && !self::excluded($url) && !isset($seen[$url]) && count($pending) < $max_indexes) { $pending[] = $url; }
                }
            } elseif ($root_name === 'urlset') {
                foreach ($xml->url as $node) {
                    $url = trim((string) $node->loc);
                    if (self::allowed_url($url) && !self::excluded($url)) { $urls[$url] = $url; }
                    if (count($urls) >= $max_urls) { break; }
                }
            } else { return new WP_Error('xml', 'Unexpected sitemap XML root element.'); }
        }
        return array_values($urls);
    }
    /** Keep remote diagnostic values bounded and handle repeated HTTP headers. */
    private static function response_header($response, $name, $limit = 1024) {
        $value = wp_remote_retrieve_header($response, $name);
        if (is_array($value)) { $value = implode(', ', array_filter($value, 'is_string')); }
        return substr(trim((string) $value), 0, $limit);
    }
    /** Fetch anonymous HTML, subject to a generous safety limit, before classifying the response. */
    private static function request_page($url) {
        $record = array('status' => 0, 'result' => 'other', 'cache' => '', 'cache_control' => '', 'error' => '', 'location' => '');
        if (!self::allowed_url($url) || self::excluded($url)) {
            $record['error'] = 'URL rejected by same-site safety checks.';
            return $record;
        }
        // Keep this UA stable between releases so the cache does not gain a new
        // User-Agent variant solely because LiteCrawler was updated.
        $response = wp_safe_remote_get($url, array(
            'timeout' => 12,
            'limit_response_size' => self::MAX_PAGE_BYTES,
            'redirection' => 0,
            'user-agent' => 'LiteCrawler',
            'headers' => array('Accept' => 'text/html'),
            'cookies' => array(),
        ));
        if (is_wp_error($response)) {
            $record['error'] = substr($response->get_error_message(), 0, 1024);
            return $record;
        }
        $record['status'] = (int) wp_remote_retrieve_response_code($response);
        $record['cache'] = self::response_header($response, 'x-litespeed-cache');
        $record['cache_control'] = self::response_header($response, 'x-litespeed-cache-control');
        $record['location'] = self::response_header($response, 'location', 2048);
        // A capped response is not proof that the cache was successfully warmed.
        if (strlen(wp_remote_retrieve_body($response)) >= self::MAX_PAGE_BYTES) {
            $record['error'] = 'HTML response reached the 16 MiB safety limit.';
            return $record;
        }
        if ($record['status'] === 200) {
            if (preg_match('/(?:^|[,\s])hit(?:[,\s]|$)/i', $record['cache'])) { $record['result'] = 'hit'; }
            elseif (preg_match('/(?:^|[,\s])no-cache(?:[,\s]|$)/i', $record['cache_control'])) { $record['result'] = 'bypass'; }
            elseif (preg_match('/(?:^|[,\s])miss(?:[,\s]|$)/i', $record['cache'])) { $record['result'] = 'miss'; }
        }
        // Do not return the response body: WordPress has fully downloaded it,
        // then PHP can release it before another URL is requested.
        return $record;
    }
    /** Store the manual CheckCache or Recheck response. */
    private static function attach_verification(&$record, $response) {
        $record['verified_at'] = time();
        $record['verification_status'] = (int) $response['status'];
        $record['verification_cache'] = (string) $response['cache'];
        $record['verification_cache_control'] = (string) ($response['cache_control'] ?? '');
        $record['verification_error'] = (string) $response['error'];
        $record['verification_location'] = (string) $response['location'];
        if ($record['verification_error'] !== '') { $record['verification'] = 'error'; }
        elseif (self::is_redirect($record['verification_status'])) { $record['verification'] = 'redirect'; }
        else { $record['verification'] = $response['result']; }
    }
    /** Prioritize unconfirmed URLs, but visit every URL once per round. */
    private static function maintenance_order($urls, $log) {
        $cached = array();
        foreach ($log as $record) {
            if (is_array($record) && !empty($record['url'])) {
                $cached[$record['url']] = self::category($record) === 'cached';
            }
        }
        $first = array();
        $last = array();
        foreach ($urls as $url) {
            if (empty($cached[$url])) { $first[] = $url; }
            else { $last[] = $url; }
        }
        return array_merge($first, $last);
    }
    /**
     * Five-minute worker. Initial/full-purge warming uses the original cursor.
     * Once finished, maintenance first handles directly purged URLs, then
     * scans the sitemap in bounded batches, where HITs are inexpensive and
     * MISSes are warmed by the same request. No automatic second GET is made.
     */
    public static function tick($forced = false) {
        if (self::dependency_issue()) { return; }
        $s = self::settings();
        if (!$forced && !$s['enabled']) { return; }
        if (!self::acquire_lock()) { return false; }
        try {
            $state = self::state();
            $now = time();
            $pending = (array) get_option(self::REWARM_PENDING, array());
            $after_purge = !empty($pending['requested_at']);
            $full_finished = !empty($state['refreshed']) &&
                $state['cursor'] >= count($state['urls']);
            $maintenance = !empty($s['maintenance']) && !$after_purge && $full_finished;
            $due_for_sitemap = !$state['refreshed'] ||
                $now - (int) $state['refreshed'] >= (int) $s['refresh_hours'] * HOUR_IN_SECONDS;
            $can_retry_sitemap = $now - (int) $state['last_sitemap_attempt'] >= HOUR_IN_SECONDS;

            // Full-purge events and new installations always do the original
            // sitemap discovery + full warming. With maintenance disabled,
            // repeat the full crawl on the configured refresh interval.
            if ($after_purge || !$state['refreshed'] ||
                (!$maintenance && $full_finished && $due_for_sitemap)) {
                $state['last_sitemap_attempt'] = $now;
                $urls = self::collect(self::sitemap_url($s['sitemap']));
                if (is_wp_error($urls)) {
                    $state['last_error'] = substr($urls->get_error_message(), 0, 1024);
                    $state['last_result'] = 'Sitemap refresh failed';
                    $state['last_run'] = $now;
                    update_option(self::STATE, $state, false);
                    return;
                }
                $state['urls'] = $urls;
                $state['cursor'] = 0;
                $state['refreshed'] = $now;
                $state['completed'] = 0;
                $state['last_error'] = '';
                $state['hit'] = 0; $state['miss'] = 0; $state['other'] = 0;
                $state['last_batch'] = array();
                $state['maintenance_cursor'] = 0;
                $state['maintenance_started'] = 0;
                $state['maintenance_round'] = 0;
                $state['maintenance_hit'] = 0;
                $state['maintenance_miss'] = 0;
                $state['maintenance_other'] = 0;
                if ($after_purge) {
                    $state['rewarm_started'] = $now;
                    $state['rewarm_source'] = sanitize_text_field((string) ($pending['source'] ?? 'LiteSpeed full purge'));
                    delete_option(self::REWARM_PENDING);
                }
                delete_option(self::TARGETS);
                delete_option(self::LOG);
                $maintenance = false;
            }

            $targets = array();
            $targeted = false;
            $scanning = false;
            if ($maintenance) {
                $targets = array_values(array_filter((array) get_option(self::TARGETS, array()), 'is_string'));
                // Refresh the sitemap periodically, without wiping the warm
                // history or restarting a full crawl. Newly added URLs enter
                // the next scan. A failed refresh leaves the existing list.
                // Do not restart an in-progress sweep every 24 hours:
                // large sitemaps can take longer than a refresh interval.
                // Retry failed sitemap fetches no more than hourly.
                if ($due_for_sitemap && empty($state['maintenance_started']) && $can_retry_sitemap) {
                    $state['last_sitemap_attempt'] = $now;
                    $urls = self::collect(self::sitemap_url($s['sitemap']));
                    if (is_wp_error($urls)) {
                        $state['last_error'] = substr($urls->get_error_message(), 0, 1024);
                    } else {
                        $added = array_values(array_diff($urls, $state['urls']));
                        $state['urls'] = $urls;
                        $state['cursor'] = count($urls);
                        $state['refreshed'] = $now;
                        // Preserve the next scheduled sweep; newly discovered
                        // URLs are prioritized independently below.
                        $targets = array_values(array_intersect($targets, $urls));
                        foreach ($added as $url) {
                            if (count($targets) >= self::MAX_TARGETS) { break; }
                            if (!in_array($url, $targets, true)) { $targets[] = $url; }
                        }
                        update_option(self::TARGETS, $targets, false);
                        // Prune deleted sitemap URLs from the latest-results report.
                        $old_log = (array) get_option(self::LOG, array());
                        $old_log = array_values(array_filter($old_log, static function ($r) use ($urls) {
                            return is_array($r) && in_array($r['url'] ?? '', $urls, true);
                        }));
                        update_option(self::LOG, $old_log, false);
                        $state['last_error'] = '';
                    }
                }
                $targeted = !empty($targets);
                if (!$targeted) {
                    $scanning = true;
                    if (empty($state['maintenance_started'])) {
                        $state['urls'] = self::maintenance_order($state['urls'], (array) get_option(self::LOG, array()));
                        $state['maintenance_started'] = $now;
                        $state['maintenance_cursor'] = 0;
                        $state['maintenance_hit'] = 0;
                        $state['maintenance_miss'] = 0;
                        $state['maintenance_other'] = 0;
                        $state['maintenance_round']++;
                    }
                }
            }
            if (!$maintenance && $state['cursor'] >= count($state['urls'])) {
                if (!empty($s['maintenance']) && $state['refreshed']) {
                    $state['last_result'] = 'Full crawl finished; maintenance on next cron run';
                } else {
                    $state['last_result'] = 'Cycle finished; awaiting next scheduled refresh';
                }
                $state['last_run'] = $now;
                update_option(self::STATE, $state, false);
                return;
            }
            $batch = max(1, min((int) $s['per_batch'], 10));
            $delay = max(0, (int) $s['delay']);
            $request_log = (array) get_option(self::LOG, array());
            $last_batch = array('time' => 0, 'processed' => 0, 'cached' => 0,
                'not_cached' => 0, 'unverified' => 0, 'other' => 0,
                'mode' => $targeted ? 'Targeted rewarm' : ($scanning ? 'Maintenance scan' : 'Full crawl'));
            $started = microtime(true);
            $processed_target_count = 0;
            for ($i = 0; $i < $batch; $i++) {
                if ($i > 0 && (microtime(true) - $started) >= 70) { break; }
                if ($targeted) {
                    if ($processed_target_count >= count($targets)) { break; }
                    $url = $targets[$processed_target_count++];
                } elseif ($scanning) {
                    if ($state['maintenance_cursor'] >= count($state['urls'])) { break; }
                    $url = $state['urls'][$state['maintenance_cursor']++];
                } else {
                    if ($state['cursor'] >= count($state['urls'])) { break; }
                    $url = $state['urls'][$state['cursor']++];
                }
                if (!self::allowed_url($url) || self::excluded($url)) { continue; }
                $record = self::request_page($url);
                $record['time'] = time();
                $record['url'] = $url;
                if (!$maintenance) {
                    if ($record['status'] === 200 && $record['result'] === 'hit') { $state['hit']++; }
                    elseif ($record['status'] === 200 && $record['result'] === 'miss') { $state['miss']++; }
                    else { $state['other']++; }
                    $request_log[] = $record;
                    $state['completed']++;
                } else {
                    if ($scanning) {
                        if ($record['status'] === 200 && $record['result'] === 'hit') { $state['maintenance_hit']++; }
                        elseif ($record['status'] === 200 && $record['result'] === 'miss') { $state['maintenance_miss']++; }
                        else { $state['maintenance_other']++; }
                    }
                    self::replace_result($request_log, $record);
                }
                if (self::is_cached($record)) { $last_batch['cached']++; }
                elseif (self::is_not_cached($record)) { $last_batch['not_cached']++; }
                elseif (self::is_unverified($record)) { $last_batch['unverified']++; }
                else { $last_batch['other']++; }
                $last_batch['processed']++;
                if ($delay > 0 && $i + 1 < $batch) { sleep($delay); }
            }
            if ($targeted && $processed_target_count) {
                // Re-read the queue so that purges arriving during this tick
                // are retained if they were not among the processed entries.
                $current = (array) get_option(self::TARGETS, array());
                $done = array_slice($targets, 0, $processed_target_count);
                $remaining = array_values(array_filter($current, static function ($url) use ($done) {
                    return !in_array($url, $done, true);
                }));
                update_option(self::TARGETS, $remaining, false);
            }
            if ($scanning && $state['maintenance_cursor'] >= count($state['urls'])) {
                $state['maintenance_completed'] = time();
                $state['maintenance_started'] = 0;
            }
            // The initial full crawl is complete, but retain its progress so
            // existing installations still show 447 / 447, not 0 / 447.
            if (!$maintenance && $state['cursor'] >= count($state['urls']) && !empty($s['maintenance'])) {
            }
            update_option(self::LOG, self::bound_request_log($request_log), false);
            $state['last_run'] = time();
            if ($scanning && empty($state['maintenance_started'])) {
                $state['last_result'] = 'Maintenance scan finished';
            } elseif ($targeted) {
                $state['last_result'] = 'Targeted rewarm processed';
            } elseif ($scanning) {
                $state['last_result'] = 'Maintenance scan processed';
            } elseif ($state['cursor'] >= count($state['urls']) && !empty($s['maintenance'])) {
                $state['last_result'] = 'Full crawl finished; maintenance on next cron run';
            } else {
                $state['last_result'] = 'Batch processed';
            }
            $last_batch['time'] = $state['last_run'];
            $state['last_batch'] = $last_batch;
            // Do not discard a sitemap-refresh error if the old URL queue
            // still produced a successful maintenance batch.
            if (empty($state['last_error']) || !$maintenance) { $state['last_error'] = ''; }
            update_option(self::STATE, $state, false);
        } finally {
            self::release_lock();
        }
    }
    public static function plugin_action_links($links) {
        if (current_user_can('manage_options')) {
            array_unshift($links, '<a href="' . esc_url(admin_url('options-general.php?page=litecrawler')) . '">' . esc_html__('Settings', 'litecrawler') . '</a>');
        }
        return $links;
    }
    public static function menu() {
        global $menu;

        // Primary location: Settings > LiteCrawler.
        add_options_page('LiteCrawler', 'LiteCrawler', 'manage_options', 'litecrawler', array(__CLASS__, 'page'));

        // Second entry under LiteSpeed Cache, when its parent menu is available.
        foreach ((array) $menu as $item) {
            if (isset($item[2]) && $item[2] === 'litespeed') {
                add_submenu_page('litespeed', 'LiteCrawler', 'LiteCrawler', 'manage_options', 'litecrawler-litespeed', array(__CLASS__, 'page'));
                break;
            }
        }
    }
    public static function submenu_icon_css() {
        if (!current_user_can('manage_options')) { return; }
        // Reuse the original LiteSpeed Cache menu glyph and its loaded font.
        // Read the existing admin menu pseudo-element rather than duplicating
        // LiteSpeed's font files or assuming its private Unicode code point.
        ?>
        <style id="litecrawler-submenu-icon">
            #adminmenu .wp-submenu a[href="options-general.php?page=litecrawler"],
            #adminmenu .wp-submenu a[href="admin.php?page=litecrawler-litespeed"] {
                position: relative;
                padding-left: 32px !important;
            }
            #adminmenu .wp-submenu a[href="options-general.php?page=litecrawler"]::before,
            #adminmenu .wp-submenu a[href="admin.php?page=litecrawler-litespeed"]::before {
                position: absolute;
                content: none;
                left: 10px;
                top: 50%;
                transform: translateY(-50%);
                width: 16px;
                height: 16px;
                font-size: 16px;
                line-height: 16px;
                text-align: center;
                font-style: normal;
                font-weight: normal;
                color: inherit;
                opacity: 1;
            }
        </style>
        <script id="litecrawler-submenu-icon-init">
        (function () {
            function setupLiteCrawlerIcon() {
                var original = document.querySelector('#toplevel_page_litespeed .wp-menu-image');
                var sheet = document.getElementById('litecrawler-submenu-icon');
                if (!original || !sheet || !window.getComputedStyle) { return; }
                var glyph = window.getComputedStyle(original, '::before');
                var content = glyph.getPropertyValue('content');
                var font = glyph.getPropertyValue('font-family');
                if (!content || content === 'none' || content === 'normal' || content === '""' || !font) { return; }
                // The original icon font is loaded by LiteSpeed Cache itself.
                // Using the computed declarations preserves its precise symbol.
                var selectors = '#adminmenu .wp-submenu a[href="options-general.php?page=litecrawler"]::before,' +
                    '#adminmenu .wp-submenu a[href="admin.php?page=litecrawler-litespeed"]::before';
                sheet.appendChild(document.createTextNode(selectors +
                    '{content:' + content + ' !important;font-family:' + font + ' !important;}'));
            }
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', setupLiteCrawlerIcon);
            } else {
                setupLiteCrawlerIcon();
            }
        }());
        </script>
        <?php
    }
    private static function redirect($message, $view = 'all', $page = 1, $search = '') {
        $params = array('page' => 'litecrawler', 'litecrawler_msg' => $message);
        if (in_array($message, array('run', 'rechecked'), true)) {
            $params['lc_view'] = $view;
            $params['lc_page'] = max(1, (int) $page);
            if ($search !== '') { $params['lc_search'] = $search; }
        }
        $url = add_query_arg($params, admin_url('options-general.php'));
        if (in_array($message, array('run', 'rechecked'), true)) { $url .= '#lc-results'; }
        wp_safe_redirect($url);
        exit;
    }
    public static function save() {
        if (!current_user_can('manage_options')) { wp_die('Not allowed'); }
        check_admin_referer('litecrawler_save');
        $old = self::settings();
        $sitemap = isset($_POST['sitemap']) ? trim(sanitize_text_field(wp_unslash($_POST['sitemap']))) : $old['sitemap'];
        $url = self::sitemap_url($sitemap);
        if (!self::allowed_url($url, true)) { self::redirect('invalid'); }
        $new = array(
            'enabled' => isset($_POST['enabled']) ? 1 : 0,
            'rewarm_on_purge' => isset($_POST['rewarm_on_purge']) ? 1 : 0,
            'maintenance' => isset($_POST['maintenance']) ? 1 : 0,
            'sitemap' => $sitemap,
            'per_batch' => max(1, min(10, absint($_POST['per_batch'] ?? 3))),
            'delay' => max(0, min(10, absint($_POST['delay'] ?? 2))),
            'refresh_hours' => max(6, min(168, absint($_POST['refresh_hours'] ?? 24)))
        );
        if (!self::acquire_lock()) { self::redirect('busy'); }
        try {
            update_option(self::OPT, $new, false);
            if (!$new['enabled'] || !$new['maintenance']) { delete_option(self::TARGETS); }
            if (!$new['enabled']) { delete_option(self::REWARM_PENDING); }
            // Opting in on a previously completed crawl starts a first scan on
            // the next worker tick, without re-running the initial full crawl.
            if ($new['maintenance'] && !$old['maintenance']) {
                $state = self::state();
                $state['maintenance_started'] = 0;
                $state['maintenance_cursor'] = 0;
                update_option(self::STATE, $state, false);
            }
            if ($new['sitemap'] !== $old['sitemap']) { delete_option(self::STATE); }
        } finally { self::release_lock(); }
        self::redirect('saved');
    }
    public static function run_now() {
        if (!current_user_can('manage_options')) { wp_die('Not allowed'); }
        check_admin_referer('litecrawler_run');
        if (self::dependency_issue()) { self::redirect('dependency_paused'); }
        if (self::tick(true) === false) { self::redirect('busy'); }
        self::redirect('run');
    }
    public static function reset() {
        if (!current_user_can('manage_options')) { wp_die('Not allowed'); }
        check_admin_referer('litecrawler_reset');
        if (!self::acquire_lock()) { self::redirect('busy'); }
        try {
            delete_option(self::STATE);
            delete_option(self::LOG);
            delete_option(self::REWARM_PENDING);
            delete_option(self::TARGETS);
        } finally { self::release_lock(); }
        self::redirect('reset');
    }
    /** Check or retry one saved URL, without affecting the crawl queue. */
    public static function recheck_url() {
        if (!current_user_can('manage_options')) { wp_die('Not allowed'); }
        $key = isset($_POST['entry']) ? absint($_POST['entry']) : -1;
        check_admin_referer('litecrawler_recheck_'.$key);
        if (self::dependency_issue()) { self::redirect('dependency_paused'); }
        $record_id = isset($_POST['record_id']) ? sanitize_key(wp_unslash($_POST['record_id'])) : '';
        $view = isset($_POST['lc_view']) ? sanitize_key(wp_unslash($_POST['lc_view'])) : 'all';
        $page = isset($_POST['lc_page']) ? max(1, absint($_POST['lc_page'])) : 1;
        $search = isset($_POST['lc_search']) && is_string($_POST['lc_search'])
            ? substr(trim(sanitize_text_field(wp_unslash($_POST['lc_search']))), 0, 255) : '';
        if (!self::acquire_lock()) { self::redirect('busy'); }
        $message = 'rechecked';
        try {
            $log = (array) get_option(self::LOG, array());
            if (!isset($log[$key]) || !is_array($log[$key]) ||
                !in_array(self::category($log[$key]), array('unverified', 'not_cached', 'unknown', 'errors'), true) ||
                !hash_equals(hash('sha256', (string) ($log[$key]['url'] ?? '').'|'.(int) ($log[$key]['time'] ?? 0)), $record_id)) {
                $message = 'not_found';
            } else {
                $url = (string) ($log[$key]['url'] ?? '');
                if (!self::allowed_url($url) || self::excluded($url)) {
                    $message = 'not_found';
                } else {
                    self::attach_verification($log[$key], self::request_page($url));
                    update_option(self::LOG, self::bound_request_log($log), false);
                }
            }
        } finally {
            self::release_lock();
        }
        self::redirect($message, $view, $page, $search);
    }

    public static function export_log() {
        if (!current_user_can('manage_options')) { wp_die('Not allowed'); }
        check_admin_referer('litecrawler_export');
        $log = (array) get_option(self::LOG, array());
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="litecrawler-results-'.gmdate('Y-m-d').'.csv"');
        $stream = fopen('php://output', 'w');
        if (!$stream) { exit; }
        fputcsv($stream, array('Time (UTC)', 'URL', 'HTTP status', 'Result', 'X-LiteSpeed-Cache', 'Request error', 'Redirect location', 'Verified (UTC)', 'Verification HTTP', 'Verification result', 'Verification X-LiteSpeed-Cache', 'Verification error', 'Verification redirect location', 'X-LiteSpeed-Cache-Control', 'Verification X-LiteSpeed-Cache-Control'), ',', '"', '');
        foreach ($log as $r) {
            // Protect spreadsheet applications against formula injection in URL/error fields.
            $row = array(
                gmdate('Y-m-d H:i:s', (int) ($r['time'] ?? 0)),
                (string) ($r['url'] ?? ''),
                (string) ($r['status'] ?? 0),
                (string) ($r['result'] ?? ''),
                (string) ($r['cache'] ?? ''),
                (string) ($r['error'] ?? ''),
                (string) ($r['location'] ?? ''),
                !empty($r['verified_at']) ? gmdate('Y-m-d H:i:s', (int) $r['verified_at']) : '',
                isset($r['verified_at']) ? (string) ($r['verification_status'] ?? 0) : '',
                (string) ($r['verification'] ?? ''),
                (string) ($r['verification_cache'] ?? ''),
                (string) ($r['verification_error'] ?? ''),
                (string) ($r['verification_location'] ?? ''),
                (string) ($r['cache_control'] ?? ''),
                (string) ($r['verification_cache_control'] ?? '')
            );
            foreach ($row as &$value) {
                if (preg_match('/^(?:(?:[\x00-\x20]|\xEF\xBB\xBF)*[=+@-]|[\t\r\n])/', $value)) { $value = "'".$value; }
            }
            unset($value);
            fputcsv($stream, $row, ',', '"', '');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing php://output, not a filesystem file.
        fclose($stream);
        exit;
    }
    private static function is_redirect($status) {
        return in_array((int) $status, array(301, 302, 303, 307, 308), true);
    }
    private static function is_cached($r) {
        return ((int) ($r['status'] ?? 0) === 200 && ($r['result'] ?? '') === 'hit') ||
            (!empty($r['verified_at']) && (int) ($r['verification_status'] ?? 0) === 200 &&
                ($r['verification'] ?? '') === 'hit');
    }
    private static function is_not_cached($r) {
        $verified = !empty($r['verified_at']);
        if ((int) ($r[$verified ? 'verification_status' : 'status'] ?? 0) === 200 &&
            ($r[$verified ? 'verification' : 'result'] ?? '') === 'bypass') { return true; }
        return (int) ($r['status'] ?? 0) === 200 && ($r['result'] ?? '') === 'miss' &&
            !empty($r['verified_at']) && (int) ($r['verification_status'] ?? 0) === 200 &&
            ($r['verification'] ?? '') === 'miss';
    }
    private static function is_unverified($r) {
        if (!empty($r['verified_at'])) {
            // A retry that newly returns MISS (after an error or a missing
            // header) has only warmed, not confirmed, the cache. It is Crawled.
            return (int) ($r['verification_status'] ?? 0) === 200 &&
                ($r['verification'] ?? '') === 'miss' && !self::is_not_cached($r);
        }
        return (int) ($r['status'] ?? 0) === 200 && ($r['result'] ?? '') === 'miss';
    }
    /** A single, mutually exclusive category for each recorded request.
     * If the user has checked/retried a URL, use that latest response to
     * classify errors/redirects, while preserving both attempts in the CSV.
     */
    private static function category($r) {
        if (!empty($r['verified_at'])) {
            $status = (int) ($r['verification_status'] ?? 0);
            if (self::is_redirect($status)) { return 'redirects'; }
            if ($status !== 200 || !empty($r['verification_error'])) { return 'errors'; }
        } else {
            $status = (int) ($r['status'] ?? 0);
            if (self::is_redirect($status)) { return 'redirects'; }
            if ($status !== 200 || !empty($r['error'])) { return 'errors'; }
        }
        if (self::is_cached($r)) { return 'cached'; }
        if (self::is_not_cached($r)) { return 'not_cached'; }
        if (self::is_unverified($r)) { return 'unverified'; }
        // Missing/unrecognised LiteSpeed cache headers are not proof of an error.
        // They can occur on URLs deliberately excluded by LiteSpeed Cache.
        return 'unknown';
    }
    /** Four-column table with optional CheckCache and error Recheck actions. */
    private static function results_table($rows, $view, $page_num, $search = '') {
        echo '<table class="widefat striped" style="max-width:1200px"><thead><tr><th style="width:165px">Time</th><th>URL</th><th style="width:100px">HTTP Status</th><th style="width:270px">Cache Result</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            if (!is_array($r)) { continue; }
            $time = !empty($r['verified_at']) ? (int) $r['verified_at'] : (int) ($r['time'] ?? 0);
            $status = (int) ($r['status'] ?? 0);
            $code = !empty($r['verified_at']) ? (int) ($r['verification_status'] ?? 0) : $status;
            $category = self::category($r);
            $label = 'Crawled · Cache Unknown'; $color = '#996800';
            if ($category === 'redirects') {
                $label = !empty($r['verified_at']) ? 'Verification Redirect' : 'Redirect';
                $color = '#646970';
            } elseif ($category === 'errors') {
                $label = !empty($r['verified_at']) && $status === 200 ? 'Crawled · Verification Error' : (!empty($r['error']) ? 'Request Error' : ($code > 0 ? 'HTTP Error' : 'Request Error'));
                $color = '#b32d2e';
            } elseif ($category === 'cached') {
                $label = 'Crawled → Cached'; $color = '#008a20';
            } elseif ($category === 'not_cached') {
                $label = 'Crawled → Not Cached'; $color = '#996800';
            } elseif ($category === 'unverified') {
                $label = 'Crawled'; $color = '#008a20';
            }
            $details = array();
            if (!empty($r['cache'])) { $details[] = 'First cache header: '.$r['cache']; }
            if (!empty($r['cache_control'])) { $details[] = 'First cache control: '.$r['cache_control']; }
            if (!empty($r['error'])) { $details[] = 'First error: '.$r['error']; }
            if (!empty($r['location'])) { $details[] = 'Redirect to: '.$r['location']; }
            if (!empty($r['verified_at'])) {
                $details[] = 'Checked: '.wp_date('Y-m-d H:i:s T', (int) $r['verified_at']);
                $details[] = 'Latest HTTP: '.(int) ($r['verification_status'] ?? 0);
                if (!empty($r['verification_cache'])) { $details[] = 'Latest cache header: '.$r['verification_cache']; }
                if (!empty($r['verification_cache_control'])) { $details[] = 'Latest cache control: '.$r['verification_cache_control']; }
                if (!empty($r['verification_location'])) { $details[] = 'Latest redirect to: '.$r['verification_location']; }
                if (!empty($r['verification_error'])) { $details[] = 'Latest error: '.$r['verification_error']; }
            }
            $tooltip = implode(' | ', $details);
            echo '<tr><td>'.($time ? esc_html(wp_date('Y-m-d H:i:s', $time)) : '—').'</td>';
            echo '<td style="overflow-wrap:anywhere"><a href="'.esc_url((string) ($r['url'] ?? '')).'" target="_blank" rel="noopener noreferrer">'.esc_html((string) ($r['url'] ?? '')).'</a></td>';
            echo '<td>'.($code > 0 ? esc_html((string) $code) : '—').'</td>';
            echo '<td><span style="font-weight:600;color:'.esc_attr($color).'"'.($tooltip ? ' title="'.esc_attr($tooltip).'"' : '').'>'.esc_html($label).'</span>';
            if (in_array($category, array('unverified', 'not_cached', 'unknown', 'errors'), true) && isset($r['lc_key'])) {
                $key = (int) $r['lc_key'];
                echo '<form style="display:inline-block;margin-left:8px" method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
                echo '<input type="hidden" name="action" value="litecrawler_recheck">';
                echo '<input type="hidden" name="entry" value="'.esc_attr((string) $key).'">';
                echo '<input type="hidden" name="record_id" value="'.esc_attr(hash('sha256', (string) ($r['url'] ?? '').'|'.(int) ($r['time'] ?? 0))).'">';
                echo '<input type="hidden" name="lc_view" value="'.esc_attr($view).'">';
                echo '<input type="hidden" name="lc_page" value="'.esc_attr((string) $page_num).'">';
                if ($search !== '') { echo '<input type="hidden" name="lc_search" value="'.esc_attr($search).'">'; }
                wp_nonce_field('litecrawler_recheck_'.$key);
                echo '<button type="submit" class="button button-small">'.($category === 'errors' ? 'Recheck' : 'CheckCache').'</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Administrator-only read-only display filters; mutations use separate nonce-protected handlers.
    public static function page() {
        if (!current_user_can('manage_options')) { return; }
        $s = self::settings(); $st = self::state();
        // If an automatic purge happens mid-batch, its pending flag may exist
        // before that running batch has finished writing state. Show an empty
        // cycle instead of stale green cache HITs until cron rebuilds the list.
        $pending = (array) get_option(self::REWARM_PENDING, array());
        if (!empty($pending['requested_at'])) {
            $visible = self::initial_state();
            $visible['urls'] = is_array($st['urls']) ? $st['urls'] : array();
            $st = $visible;
        }
        $plugin_data = get_file_data(__FILE__, array('version' => 'Version'));
        $version = isset($plugin_data['version']) ? $plugin_data['version'] : '';
        echo '<div class="wrap"><h1>LiteCrawler <span style="font-size:.6em;font-weight:400;color:#646970;margin-left:6px">v'.esc_html($version).'</span></h1>';
        // Read-only display parameters do not modify stored state.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['litecrawler_msg']) && is_string($_GET['litecrawler_msg'])) {
            $messages = array(
                'dependency_paused' => 'Crawling Paused: Check LiteSpeed Cache Requirements',
                'saved' => 'Settings Saved', 'run' => 'Batch Run Completed', 'reset' => 'Queue Reset',
                'invalid' => 'Invalid Sitemap URL', 'rechecked' => 'URL Check Completed',
                'not_found' => 'URL Not Available For Check', 'busy' => 'LiteCrawler Is Already Running Or The Database Lock Is Unavailable',
                'purge_queued' => 'LiteSpeed Page Cache Purge Requested; Rewarming Queued For The Next Cron Run',
                'purge_pending' => 'A Full-Purge Rewarm Is Already Queued',
                'purge_disabled' => 'Enable Automatic Warming Before Using Purge & Warm Cache',
                'purge_unavailable' => 'LiteSpeed Page-Cache Purge API Is Not Available; No Rewarm Queued',
            );
            $code = sanitize_key(wp_unslash($_GET['litecrawler_msg']));
            if (isset($messages[$code])) { echo '<div class="notice notice-info is-dismissible"><p>'.esc_html($messages[$code]).'</p></div>'; }
        }
        self::system_information($s);
        echo '<h2>Batch Settings</h2>';
        echo '<p>Warms public sitemap URLs using anonymous requests. Start with a small batch on shared hosting.</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        echo '<input type="hidden" name="action" value="litecrawler_save">'; wp_nonce_field('litecrawler_save');
        echo '<table class="form-table"><tr><th>Automatic warming</th><td><label><input type="checkbox" name="enabled" value="1" '.checked($s['enabled'], 1, false).'> Enabled (every 5 minutes)</label></td></tr>';
        echo '<tr><th>Rewarm after full LiteSpeed purge</th><td><label><input type="checkbox" name="rewarm_on_purge" value="1" '.checked($s['rewarm_on_purge'], 1, false).'> Enabled (requires Automatic warming)</label><p class="description">Restarts the queue after a LiteSpeed full page-cache purge. Individual post or URL purges do not restart the entire sitemap.</p></td></tr>';
        echo '<tr><th>Continuous cache maintenance</th><td><label><input type="checkbox" name="maintenance" value="1" '.checked($s['maintenance'], 1, false).'> Enabled (requires Automatic warming)</label><p class="description">After the initial full crawl, scan URLs continuously on each cron run, prioritizing URLs without a confirmed cache HIT at the start of each round. Each GET cheaply checks existing HITs and warms MISSes. Known LiteSpeed post/URL purges are queued first. A full purge starts a full rewarm automatically.</p></td></tr>';
        echo '<tr><th><label for="litecrawler_sitemap">Sitemap URL or path</label></th><td><input id="litecrawler_sitemap" class="regular-text" name="sitemap" style="padding:8px" value="'.esc_attr($s['sitemap']).'"><p class="description">Example: /sitemap_index.xml</p></td></tr>';
        echo '<tr><th>URLs per batch</th><td><input type="number" name="per_batch" min="1" max="10" value="'.esc_attr($s['per_batch']).'"></td></tr>';
        echo '<tr><th>Delay between requests (seconds)</th><td><input type="number" name="delay" min="0" max="10" value="'.esc_attr($s['delay']).'"></td></tr>';
        echo '<tr><th>Refresh sitemap / full repeat when maintenance is off (hours)</th><td><input type="number" name="refresh_hours" min="6" max="168" value="'.esc_attr($s['refresh_hours']).'"></td></tr></table>';
        submit_button('Save Settings'); echo '</form>';
        echo '<h2>Status</h2>';
        echo '<p>Queue: <strong>'.count($st['urls']).'</strong> URLs, processed: <strong>'.(int) $st['cursor'].'</strong>.</p>';
        if (!empty($s['maintenance']) && !empty($s['enabled']) && (int) $st['cursor'] >= count($st['urls']) && !empty($st['refreshed'])) {
            $target_count = count((array) get_option(self::TARGETS, array()));
            echo '<p><strong>Maintenance:</strong> ';
            if (!empty($st['maintenance_started'])) {
                echo 'Scanning, '.(int) $st['maintenance_cursor'].' / '.count($st['urls']).' URLs checked this round';
            } else {
                echo 'Ready to scan on the next cron run';
            }
            echo '. Targeted rewarms queued: '.(int) $target_count.'.</p>';
            if (!empty($st['maintenance_started']) || !empty($st['maintenance_completed'])) {
                echo '<p><strong>Current maintenance round:</strong> '.(int) ($st['maintenance_hit'] ?? 0).' cache HITs, '.(int) ($st['maintenance_miss'] ?? 0).' MISSes warmed, '.(int) ($st['maintenance_other'] ?? 0).' other responses.';
                if (!empty($st['maintenance_completed'])) { echo ' Last completed '.esc_html(wp_date('Y-m-d H:i:s T', (int) $st['maintenance_completed'])).'.'; }
                echo '</p>';
            }
        }
        $last_batch = isset($st['last_batch']) && is_array($st['last_batch']) ? $st['last_batch'] : array();
        if (!empty($last_batch['time'])) {
            echo '<p><strong>Last Batch:</strong> '.esc_html(wp_date('Y-m-d H:i:s T', (int) $last_batch['time']));
            if (!empty($last_batch['mode'])) { echo ' ('.esc_html($last_batch['mode']).')'; }
            echo ' — '.(int) $last_batch['processed'].' crawled, '.(int) $last_batch['cached'].' cached, '.(int) $last_batch['not_cached'].' not cached, '.(int) $last_batch['unverified'].' crawled only, '.(int) $last_batch['other'].' other/errors.';
            echo '</p>';
        } else { echo '<p><strong>Last Batch:</strong> Not recorded yet.</p>'; }
        if ($st['last_result'] === 'Cycle finished; awaiting next scheduled refresh') {
            echo '<p>Cycle finished; awaiting next scheduled refresh.</p>';
        } elseif ($st['last_result'] === 'Sitemap refresh failed') {
            echo '<p>Sitemap refresh failed.</p>';
        }
        if ($st['last_error']) { echo '<p style="color:#b32d2e">Error: '.esc_html($st['last_error']).'</p>'; }
        if (!empty($pending['requested_at'])) {
            echo '<p><strong>After-Purge Rewarming:</strong> Queued since '.esc_html(wp_date('Y-m-d H:i:s T', (int) $pending['requested_at'])).' ('.esc_html((string) ($pending['source'] ?? 'Full purge')).'). The next cron run will rebuild the sitemap and start warming.</p>';
        } elseif (!empty($st['rewarm_started'])) {
            echo '<p><strong>After-Purge Rewarming:</strong> Started '.esc_html(wp_date('Y-m-d H:i:s T', (int) $st['rewarm_started'])).' ('.esc_html((string) ($st['rewarm_source'] ?? 'Full purge')).').</p>';
        }
        echo '<p>Next cron: '.(wp_next_scheduled(self::HOOK) ? esc_html(wp_date('Y-m-d H:i:s T', wp_next_scheduled(self::HOOK))) : 'Not scheduled').'</p>';
        echo '<form style="display:inline-block;margin-right:12px" method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="litecrawler_run">'; wp_nonce_field('litecrawler_run'); submit_button('Run One Batch Now', 'secondary', 'submit', false); echo '</form>';
        echo '<form style="display:inline-block;margin-right:12px" method="post" action="'.esc_url(admin_url('admin-post.php')).'" onsubmit="return confirm(&quot;Purge all LiteSpeed page cache and restart warming on the next cron run?&quot;)">';
        echo '<input type="hidden" name="action" value="litecrawler_purge_warm">'; wp_nonce_field('litecrawler_purge_warm');
        submit_button('Purge & Warm Cache', 'secondary', 'submit', false); echo '</form>';
        echo '<form style="display:inline-block" method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="litecrawler_reset">'; wp_nonce_field('litecrawler_reset'); submit_button('Reset Queue', 'secondary', 'submit', false); echo '</form>';
        echo '<p class="description">Purge & Warm Cache clears LiteSpeed page cache only, then warms the sitemap in normal batches. It requires Automatic warming; CDN caches are not purged.</p>';
        $log = empty($pending['requested_at'])
            ? array_values(array_filter((array) get_option(self::LOG, array()), 'is_array'))
            : array();
        $views = array(
            'all' => 'All', 'cached' => 'Cached', 'not_cached' => 'Not Cached',
            'redirects' => 'Redirects', 'unknown' => 'Cache Unknown',
            'errors' => 'Errors', 'unverified' => 'Crawled'
        );
        $view = isset($_GET['lc_view']) && is_string($_GET['lc_view'])
            ? sanitize_key(wp_unslash($_GET['lc_view'])) : 'all';
        if (!isset($views[$view])) { $view = 'all'; }
        $search = isset($_GET['lc_search']) && is_string($_GET['lc_search'])
            ? substr(trim(sanitize_text_field(wp_unslash($_GET['lc_search']))), 0, 255) : '';
        // Apply the URL query to the complete saved cycle, BEFORE status filters
        // and pagination, so searching can find records on any results page.
        $matches = array();
        $counts = array_fill_keys(array_keys($views), 0);
        foreach ($log as $key => $r) {
            if ($search !== '' && stripos((string) ($r['url'] ?? ''), $search) === false) { continue; }
            $r['lc_key'] = $key; // Preserve original position for individual URL checks.
            $matches[] = $r;
            $counts['all']++;
            $counts[self::category($r)]++;
        }
        echo '<section id="lc-results" style="scroll-margin-top:40px"><h2>Request Results</h2>';
        echo '<form method="get" action="'.esc_url(admin_url('options-general.php')).'#lc-results" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:0 0 12px">';
        echo '<input type="hidden" name="page" value="litecrawler">';
        echo '<input type="hidden" name="lc_view" value="'.esc_attr($view).'">';
        echo '<label class="screen-reader-text" for="lc-url-search">Search URLs</label>';
        echo '<input type="search" id="lc-url-search" name="lc_search" placeholder="Search URLs..." value="'.esc_attr($search).'" maxlength="255" style="width:300px;max-width:100%">';
        echo '<button type="submit" class="button">Search</button>';
        if ($search !== '') {
            $clear_url = add_query_arg(array('page' => 'litecrawler', 'lc_view' => $view), admin_url('options-general.php')).'#lc-results';
            echo '<a class="button" href="'.esc_url($clear_url).'">Clear</a>';
        }
        echo '</form>';
        echo '<p class="subsubsub" style="float:none;margin:0 0 12px;display:block">';
        $i = 0;
        foreach ($views as $key => $caption) {
            if ($i++) { echo ' | '; }
            $params = array('page' => 'litecrawler', 'lc_view' => $key);
            if ($search !== '') { $params['lc_search'] = $search; }
            $href = add_query_arg($params, admin_url('options-general.php')).'#lc-results';
            if ($view === $key) { echo '<strong>'.esc_html($caption).' ('.(int) $counts[$key].')</strong>'; }
            else { echo '<a href="'.esc_url($href).'">'.esc_html($caption).' ('.(int) $counts[$key].')</a>'; }
        }
        echo '</p>';
        $filtered = array();
        foreach ($matches as $r) {
            if ($view !== 'all' && self::category($r) !== $view) { continue; }
            $filtered[] = $r;
        }
        usort($filtered, static function ($a, $b) {
            $aa = !empty($a['verified_at']) ? (int) $a['verified_at'] : (int) ($a['time'] ?? 0);
            $bb = !empty($b['verified_at']) ? (int) $b['verified_at'] : (int) ($b['time'] ?? 0);
            return $bb <=> $aa;
        });
        $page_size = 20;
        $total = count($filtered);
        $num_pages = max(1, (int) ceil($total / $page_size));
        $page_num = isset($_GET['lc_page']) ? max(1, absint($_GET['lc_page'])) : 1;
        $page_num = min($page_num, $num_pages);
        $rows = array_slice($filtered, ($page_num - 1) * $page_size, $page_size);
        if ($rows) { self::results_table($rows, $view, $page_num, $search); }
        else { echo '<p>'.($search !== '' ? 'No matching results.' : 'No results in this view.').'</p>'; }
        if ($total > $page_size) {
            $from = ($page_num - 1) * $page_size + 1;
            $to = min($total, $page_num * $page_size);
            $page_url = static function ($number) use ($view, $search) {
                $params = array('page' => 'litecrawler', 'lc_view' => $view, 'lc_page' => (int) $number);
                if ($search !== '') { $params['lc_search'] = $search; }
                return add_query_arg($params, admin_url('options-general.php')).'#lc-results';
            };
            echo '<div class="tablenav" style="height:auto;min-height:36px;max-width:1200px;display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin:14px 0">';
            echo '<span>Showing '.(int) $from.'–'.(int) $to.' of '.(int) $total.' URLs</span>';
            if ($page_num > 1) {
                echo '<a class="button" href="'.esc_url($page_url(1)).'">&laquo; First</a>';
                echo '<a class="button" href="'.esc_url($page_url($page_num - 1)).'">&lsaquo; Previous</a>';
            } else {
                echo '<span class="button disabled" aria-disabled="true">&laquo; First</span>';
                echo '<span class="button disabled" aria-disabled="true">&lsaquo; Previous</span>';
            }
            // A standard GET form works without JavaScript and retains the current filter.
            echo '<form method="get" action="'.esc_url(admin_url('options-general.php')).'#lc-results" style="display:inline-flex;align-items:center;gap:6px;margin:0">';
            echo '<input type="hidden" name="page" value="litecrawler">';
            echo '<input type="hidden" name="lc_view" value="'.esc_attr($view).'">';
            if ($search !== '') { echo '<input type="hidden" name="lc_search" value="'.esc_attr($search).'">'; }
            echo '<label for="lc-jump-page">Page</label><select id="lc-jump-page" name="lc_page" aria-label="Jump to results page">';
            for ($n = 1; $n <= $num_pages; $n++) {
                echo '<option value="'.(int) $n.'"'.selected($page_num, $n, false).'>'.(int) $n.'</option>';
            }
            echo '</select><span>of '.(int) $num_pages.'</span>';
            echo '<button type="submit" class="button">Go</button></form>';
            if ($page_num < $num_pages) {
                echo '<a class="button" href="'.esc_url($page_url($page_num + 1)).'">Next &rsaquo;</a>';
                echo '<a class="button" href="'.esc_url($page_url($num_pages)).'">Last &raquo;</a>';
            } else {
                echo '<span class="button disabled" aria-disabled="true">Next &rsaquo;</span>';
                echo '<span class="button disabled" aria-disabled="true">Last &raquo;</span>';
            }
            echo '</div>';
        }
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="margin-top:14px;margin-bottom:12px">';
        echo '<input type="hidden" name="action" value="litecrawler_export">'; wp_nonce_field('litecrawler_export');
        submit_button('Download Results CSV', 'secondary', 'submit', false);
        echo '</form>';
        echo '<div class="description" style="max-width:1200px;font-style:italic">';
        echo '<p style="margin:0 0 1em">One anonymous GET warms each eligible sitemap URL. In maintenance, each GET checks the cache and warms MISSes.</p>';
        echo '<p style="margin:0 0 1em">An initial MISS does not mean warming failed; use CheckCache to check a URL.</p>';
        echo '<p style="margin:0">Detailed headers and errors remain in the CSV.</p>';
        echo '</div>';
        echo '<p class="description" style="max-width:1200px;margin-top:20px">Not Cached includes an explicit LiteSpeed no-cache response. Cache Unknown means no recognised cache status or bypass header was returned. Neither by itself indicates an HTTP error.</p>';
        echo '</section></div>';
    }

    // phpcs:enable WordPress.Security.NonceVerification.Recommended
}

LiteCrawler::init();
register_activation_hook(__FILE__, array('LiteCrawler', 'activate'));
register_deactivation_hook(__FILE__, array('LiteCrawler', 'deactivate'));

/**
 * Native WordPress update integration for the official public GitHub repository.
 * No credentials, background auto-installation or site data sent.
 */
final class LiteCrawler_Updates {
    const VERSION = '0.1.36';
    const SLUG = 'litecrawler';
    const REPO = 'https://github.com/neilgee/litecrawler';
    const CACHE = 'litecrawler_github_release_v1';

    public static function init() {
        add_filter('update_plugins_updates.wpbeaches.com', array(__CLASS__, 'check'), 10, 4);
        add_filter('plugins_api', array(__CLASS__, 'details'), 10, 3);
    }

    public static function check($update, $plugin_data, $plugin_file, $locales) {
        if ($plugin_file !== plugin_basename(__FILE__)) { return $update; }
        $installed = isset($plugin_data['Version']) ? (string) $plugin_data['Version'] : self::VERSION;
        $release = self::release();
        if (!$release || !version_compare($release['version'], $installed, '>')) { return false; }
        return array(
            'id' => self::REPO,
            'slug' => self::SLUG,
            'version' => $release['version'],
            'url' => self::REPO . '/releases/tag/v' . $release['version'],
            'package' => $release['package'],
            'requires' => '5.8',
            'requires_php' => '7.4',
        );
    }


    public static function details($result, $action, $args) {
        if ('plugin_information' !== $action || !is_object($args) || ($args->slug ?? '') !== self::SLUG) {
            return $result;
        }
        $release = self::release();
        $version = $release ? $release['version'] : self::VERSION;
        $url = self::REPO . '/releases/tag/v' . $version;
        $notes = $release && isset($release['notes']) ? $release['notes'] : '';
        $changelog = $notes !== '' ? '<p>' . nl2br(esc_html($notes)) . '</p>' : '';
        $changelog .= '<p><a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">View release on GitHub</a></p>';
        return (object) array(
            'name' => 'LiteCrawler',
            'slug' => self::SLUG,
            'version' => $version,
            'author' => '<a href="https://wpbeaches.com">Neil Gowran</a>',
            'homepage' => self::REPO,
            'requires' => '5.8',
            'requires_php' => '7.4',
            'download_link' => $release ? $release['package'] : '',
            'sections' => array(
                'description' => 'Lightweight XML sitemap cache warmer and maintenance crawler for WordPress.',
                'changelog' => $changelog,
            ),
        );
    }

    private static function release() {
        $cached = get_site_transient(self::CACHE);
        if (is_array($cached)) { return $cached ?: false; }

        $response = wp_safe_remote_get('https://api.github.com/repos/neilgee/litecrawler/releases/latest', array(
            'timeout' => 5,
            'redirection' => 0,
            'sslverify' => true,
            'limit_response_size' => 262144,
            'user-agent' => 'litecrawler/' . self::VERSION,
            'headers' => array('Accept' => 'application/vnd.github+json'),
        ));
        // Cache failures briefly, not for the full successful-check interval.
        if (is_wp_error($response) || 200 !== wp_remote_retrieve_response_code($response)) {
            set_site_transient(self::CACHE, array(), 30 * MINUTE_IN_SECONDS);
            return false;
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($data) || !empty($data['draft']) || !empty($data['prerelease']) ||
            !isset($data['tag_name']) || !is_string($data['tag_name']) ||
            !preg_match('/^v([0-9]+\.[0-9]+\.[0-9]+)$/D', $data['tag_name'], $matches) ||
            empty($data['assets']) || !is_array($data['assets'])) {
            set_site_transient(self::CACHE, array(), 30 * MINUTE_IN_SECONDS);
            return false;
        }
        $package = self::REPO . '/releases/download/' . $data['tag_name'] . '/' . self::SLUG . '.zip';
        foreach ($data['assets'] as $asset) {
            if (is_array($asset) && ($asset['name'] ?? '') === self::SLUG . '.zip' &&
                ($asset['state'] ?? '') === 'uploaded' &&
                ($asset['browser_download_url'] ?? '') === $package) {
                $notes = isset($data['body']) && is_string($data['body']) ? substr($data['body'], 0, 16000) : '';
                $result = array('version' => $matches[1], 'package' => $package, 'notes' => $notes);
                set_site_transient(self::CACHE, $result, 12 * HOUR_IN_SECONDS);
                return $result;
            }
        }
        set_site_transient(self::CACHE, array(), 30 * MINUTE_IN_SECONDS);
        return false;
    }
}
LiteCrawler_Updates::init();
