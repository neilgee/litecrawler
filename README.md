# LiteCrawler

A lightweight, sitemap-based cache warming and maintenance plugin for WordPress websites running LiteSpeed Cache.

LiteCrawler keeps your LiteSpeed page cache populated without requiring the native LiteSpeed crawler to be enabled at server level.

## Features

- XML sitemap and sitemap index support.
- Compatible with Yoast SEO and Rank Math.
- Automatic cache warming following a full cache purge.
- Continuous uncached-first maintenance crawling.
- Immediate transition into maintenance mode after the initial crawl.
- Scheduled batch processing at five-minute intervals.
- Configurable batch settings.
- LiteSpeed cache HIT/MISS detection.
- Cache coverage and crawl progress reporting.
- Manual cache verification.
- URL blocklist.
- Error reporting and diagnostics.
- LiteSpeed Cache dependency checks.
- Native WordPress admin warnings.
- Automatic crawling protection and resumption.
- System information and cache availability reporting.
- WooCommerce compatible.
- No external services, API keys or subscriptions.

## Requirements

- WordPress.
- LiteSpeed or OpenLiteSpeed with page caching enabled.
- LiteSpeed Cache WordPress plugin.
- A functioning WordPress cron or server-level cron.
- An accessible XML sitemap.

The native LiteSpeed crawler does not need to be enabled.

## Installation

### Manual installation

1. Download the ZIP from the [latest release](https://github.com/neilgee/litecrawler/releases/latest).
2. Navigate to Plugins → Add New → Upload Plugin.
3. Upload and activate the plugin.
4. Navigate to Settings → LiteCrawler.

### WP-CLI installation

```bash
wp plugin install https://github.com/neilgee/litecrawler/releases/latest/download/litecrawler.zip --activate
```

### WP-CLI update

```bash
wp plugin install https://github.com/neilgee/litecrawler/releases/latest/download/litecrawler.zip --force
```

## How it works

LiteCrawler discovers URLs from your XML sitemap and requests them in configurable batches to populate the LiteSpeed page cache.

Once the initial crawl is complete, LiteCrawler enters continuous maintenance mode, prioritising uncached URLs.

Following a full LiteSpeed cache purge, LiteCrawler initiates a new full crawl.

If required LiteSpeed functionality becomes unavailable, crawling is paused until the requirements are restored.

## Compatibility

Successfully tested on production WordPress and WooCommerce websites running LiteSpeed and OpenLiteSpeed.

## Releases

See the [release history](https://github.com/neilgee/litecrawler/releases) for downloads and version-specific changes.

## Related plugins

- [LiteWebP](https://github.com/neilgee/litewebp) — lightweight automatic image resizing and WebP conversion for WordPress.

## Philosophy

Lightweight, focused and simple. No unnecessary features or external dependencies.
