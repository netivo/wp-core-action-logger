# Netivo Action Logger Module for WordPress

This module captures administrative actions on WordPress websites and streams them to the Netivo Action Logger central API. It is a Composer module for Netivo themes (`netivo/wp-core`).

## Features
- **Zero UI Disruption**: Events are buffered during the request and sent once on `shutdown`, after the response has been delivered (PHP-FPM/LiteSpeed). Failed deliveries fall back to a local queue (`wp_nt_action_log_queue`) drained by WP-Cron.
- **Granular Coverage**: Auth events, user management, plugin/theme/core changes, critical settings, posts/pages/media/terms, and WooCommerce orders, products, coupons and settings.
- **Privacy by default**: Passwords, tokens, cookies and card numbers are redacted before anything leaves the site; post content and customer details are never sent.
- **Hardcoded Configuration**: Controlled via `wp-config.php` constants or the theme configuration to prevent client tampering; there is no settings form.
- **Admin Status View**: Settings → Action Logger shows connection health, the masked key, queue backlog and the last error, with a test ping.

## Requirements
- PHP 8.2 – 8.5
- WordPress 6.3+
- `netivo/wp-core` ^1.1 (PHP 8.2/8.3 sites resolve 1.2.x; 1.3+ requires PHP 8.4)

## Installation

The package and its `netivo/wp-core` dependency are distributed from Netivo's Git repositories. Composer ignores the `repositories` of dependencies, so the theme's own `composer.json` must list both:

```json
"repositories": [
    { "type": "vcs", "url": "git@github.com:netivo/wp-core-action-logger.git" },
    { "type": "vcs", "url": "git@github.com:netivo/wp-core.git" }
]
```

```bash
composer require netivo/wp-core-action-logger
```

Releases are the `v*.*.*` tags mirrored from the monorepo; `composer.json` deliberately has no `version` field, so the tag is the version.

Then create the module once from the theme, e.g. in `functions.php` or the theme class:

```php
new \Netivo\Module\ActionLogger\Module();
```

The module resolves its configuration on `after_setup_theme`. When it is disabled or misconfigured it captures nothing, and the status page explains why.

## Configuration
Use the values from the dashboard's **Add site** dialog (also in **Site settings → Setup**, with the key as a placeholder). In `wp-config.php` (highest priority):

```php
define( 'NETIVO_ACTION_LOGGER_API_URL', 'https://logger.netivo.pl' );
define( 'NETIVO_ACTION_LOGGER_API_KEY', 'nt_live_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx' );
```

Or in the theme configuration (`<theme>/config/main.config.php`):

```php
return [
    'action_logger' => [
        'api_url' => 'https://logger.netivo.pl',
        'api_key' => 'nt_live_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
        'enabled' => true,
    ],
];
```

| Setting | Constant | Default | |
|---|---|---|---|
| `api_url` | `NETIVO_ACTION_LOGGER_API_URL` | — | API origin; `/api/v1` is appended when missing |
| `api_key` | `NETIVO_ACTION_LOGGER_API_KEY` | — | Site token (`nt_live_` + 32 hex characters) |
| `enabled` | `NETIVO_ACTION_LOGGER_ENABLED` | `true` | Kill switch |
| `delivery` | `NETIVO_ACTION_LOGGER_DELIVERY` | `shutdown` | `shutdown` or `queue` (see below) |
| `timeout` | `NETIVO_ACTION_LOGGER_TIMEOUT` | `3` | HTTP timeout in seconds (1–10) |
| `trusted_proxies` | `NETIVO_ACTION_LOGGER_TRUSTED_PROXIES` | `[]` | Proxy IPs whose `X-Forwarded-For` is trusted for the client IP |
| `vitals_enabled` | `NETIVO_ACTION_LOGGER_VITALS_ENABLED` | `true` | Load the Web Vitals collector on front-end pages |
| `vitals_sample_rate` | `NETIVO_ACTION_LOGGER_VITALS_SAMPLE_RATE` | — | 0–1; overrides the dashboard sample rate (default 100 %) |
| `vitals_exclude_capability` | `NETIVO_ACTION_LOGGER_VITALS_EXCLUDE_CAPABILITY` | `manage_options` | Logged-in users with this capability are not measured (customers are); `none` measures everyone |
| `file_integrity_enabled` | `NETIVO_ACTION_LOGGER_FILE_INTEGRITY_ENABLED` | `true` | Daily WP-Cron SHA-256 baseline monitor for critical files (set `false` to disable) |
| `mail_tracking` | `NETIVO_ACTION_LOGGER_MAIL_TRACKING` | `true` | Log `wp_mail_failed` errors (domains + redacted error metadata only) |
| `http_failures_enabled` | `NETIVO_ACTION_LOGGER_HTTP_FAILURES_ENABLED` | `true` | Logger for external HTTP API 5xx / 429 / transport failures (set `false` to disable) |
| `slow_request_ms` | `NETIVO_ACTION_LOGGER_SLOW_REQUEST_MS` | `1500` | Threshold (ms) for `Performance\SlowRequestMonitor` (enabled by default; `0` or `false` disables) |
| `slow_query_explain` | `NETIVO_ACTION_LOGGER_SLOW_QUERY_EXPLAIN` | `false` | Opt-in read-only `EXPLAIN` plans on slow `SELECT` queries via `Performance\SqlExplainRunner` (requires `SAVEQUERIES` already active) |
| `slow_request_sample_rate` | `NETIVO_ACTION_LOGGER_SLOW_REQUEST_SAMPLE_RATE` | `1.0` | Fraction (`0`–`1`) of slow requests sampled when `slow_request_ms > 0` |
| `emergency_fatal_cooldown` | `NETIVO_ACTION_LOGGER_EMERGENCY_FATAL_COOLDOWN` | `60` | Minimum seconds between direct emergency HTTP fatal reports (`0` disables; `10`–`3600`) |
| `capture_runtime_errors` | `NETIVO_ACTION_LOGGER_CAPTURE_RUNTIME_ERRORS` | `true` | Capture warnings, notices, deprecations and recoverable errors via `set_error_handler()` even when `error_reporting(0)` / `WP_DEBUG = false` |
| `capture_db_errors` | `NETIVO_ACTION_LOGGER_CAPTURE_DB_ERRORS` | `true` | Capture `$wpdb->last_error` and `$GLOBALS['EZSQL_ERROR']` database failures on `shutdown` |
| `capture_endpoint_errors` | `NETIVO_ACTION_LOGGER_CAPTURE_ENDPOINT_ERRORS` | `true` | Capture WordPress REST API (`>= 500`, `401`, `403`, `429`; `404` excluded by default) and `admin-ajax.php` failures |
| `memory_warn_percent` | `NETIVO_ACTION_LOGGER_MEMORY_WARN_PERCENT` | `80` | Peak memory warning threshold in % (`0` disables, `50`–`99`; `>= 95%` sets `metadata.pressure_severity = 'critical'`) |
| `memory_profiler_mode` | `NETIVO_ACTION_LOGGER_MEMORY_PROFILER_MODE` | *(remote)* | Override remote memory profiler mode (`off`, `on_pressure`, `debug_window`) |
| `memory_profiler_threshold_percent` | `NETIVO_ACTION_LOGGER_MEMORY_PROFILER_THRESHOLD_PERCENT` | *(remote)* | Override `on_pressure` memory profiler threshold (`40`–`99`, default `70`) |
| `wc_stock_changes` | `NETIVO_ACTION_LOGGER_WC_STOCK_CHANGES` | *(remote)* | Override WooCommerce product stock change tracking (`all`, `manual_only`, `off`) |
| `wc_order_status_changes` | `NETIVO_ACTION_LOGGER_WC_ORDER_STATUS_CHANGES` | *(remote)* | Override WooCommerce order status transition tracking (`all`, `manual_only`, `off`) |
| `excluded_roles` | `NETIVO_ACTION_LOGGER_EXCLUDED_ROLES` | *(remote)* | Comma-separated role slugs or array excluded from routine auth/user logging (`none` clears remote rules) |
| `excluded_contexts` | `NETIVO_ACTION_LOGGER_EXCLUDED_CONTEXTS` | *(remote)* | Comma-separated contexts (`front,cron,rest,cli,ajax`) or array to ignore (`none` clears remote rules) |
| `disabled_categories` | `NETIVO_ACTION_LOGGER_DISABLED_CATEGORIES` | *(remote)* | Comma-separated categories or array to mute (`none` clears remote rules) |
| `disabled_actions` | `NETIVO_ACTION_LOGGER_DISABLED_ACTIONS` | *(remote)* | Comma-separated action slugs or array to mute (`none` clears remote rules) |

Priority, highest first: constants, theme configuration, `theme_options` (`action_logger_api_url`, `action_logger_api_key`, `action_logger_enabled`), then the `netivo_action_logger_config` filter.

Any administrator can edit `theme_options` in the database. To make sure only code can redirect or disable logging, lock the configuration in `wp-config.php`:

```php
define( 'NETIVO_ACTION_LOGGER_LOCK_CONFIG', true );
```

With the lock, `theme_options` are ignored for `api_url`, `api_key` and `enabled`; constants, the theme configuration and the filter still apply.

### Delivery modes
- **`shutdown`** (default): events are sent at the end of the request with a blocking request whose result is checked; failures are queued and retried by WP-Cron every 5 minutes. Under PHP-FPM or LiteSpeed the response is finished first, so visitors never wait.
- **`queue`**: every event is queued and only WP-Cron sends. Use this on hosts without PHP-FPM (e.g. Apache mod_php), where an unreachable API could otherwise add up to `timeout` seconds to the end of a request.
- **Emergency fatal delivery**: when constructed with `wp-config.php` constants, `ErrorLog\EmergencyFatalReporter` registers an early `register_shutdown_function()` and `wp_should_handle_php_error` hook, sending permanent fatal errors directly over HTTP at most once per `emergency_fatal_cooldown` seconds (60 s by default) so alerts arrive even if `wp-cron.php` is down. Fatal and uncaught-exception payloads also include in-memory diagnostic metadata from `ErrorLog\FatalContextCollector` (elapsed time vs `max_execution_time`, `memory_limit_mb`, active WordPress hooks, safe AJAX/admin/REST/cron target, `$wpdb` query count and parameterized `last_query`, optional `SAVEQUERIES` top slow queries, and outbound HTTP call summary/in-flight request).
- **Runtime error capture (`capture_runtime_errors`)**: `set_error_handler()` captures `E_WARNING`, `E_USER_WARNING`, `E_RECOVERABLE_ERROR`, `E_NOTICE`, `E_USER_NOTICE`, `E_DEPRECATED` and `E_USER_DEPRECATED` (pre-boot and after boot) even when `error_reporting(0)`, `log_errors = Off` or `WP_DEBUG = false` is set, skipping PHP 8 `@`-silenced calls, deduplicating repeats per request (max 50 unique entries), and attaching argument-free backtraces and request metadata.
- **Additional diagnostics & security**: `ErrorLog\DatabaseErrorMonitor` (`wpdb_error`), `ErrorLog\EndpointFailureMonitor` (`rest_api_error`, `ajax_error`), `Performance\ResourcePressureMonitor` (`resource_pressure`), `Health\CronMonitor` Object Cache health check (`object_cache` + snapshot telemetry), extended `AuthListener` (`rest_auth_failed`, `xmlrpc_called`), `SystemListener` (`db_upgraded`), `WooCommerceListener` (`wc_db_upgraded`, `webhook_delivery_failed`, `webhook_disabled`, `payment_gateway_option_changed_oob`; variation removals cascaded from a deleted parent product are suppressed and standalone variation removals are capped at 10 per request), and uploads PHP scanner (`suspicious_upload_file`) in `Security\FileIntegrityMonitor`.

WP-Cron runs on page visits; on low-traffic sites consider triggering `wp-cron.php` from a system cron.

## Web Vitals
Every public front-end page loads `assets/js/netivo-vitals.min.js` (handle `netivo-vitals`, deferred, ~7.0 KB gzip, built from `packages/vitals-collector` with Google's `web-vitals` 6.2.3). It reports LCP, INP, CLS, FCP and TTFB—and browser JS errors when `capture_js_errors` is enabled (enabled by default in the dashboard)—straight from the visitor's browser to the API with a public, write-only key, so measuring adds no PHP work beyond one script tag.

- No extra configuration: a twice-daily WP-Cron job fetches the public key and sample rate from the API with the site token (`wp action-logger vitals-config --refresh` does it immediately). Until then the script is not printed.
- Logged-in administrators (`manage_options`) are excluded from Core Web Vitals metrics and Live Mode pings (`measureVitals: false`); WooCommerce customers and other visitors are measured. When **Capture browser JS errors** (`capture_js_errors`, enabled by default in the dashboard) is active, the script also loads in errors-only mode for `wp-admin` screens and logged-in admins (capturing runtime exceptions, unhandled promise rejections, failed `<script>`/`<link>`/same-origin `<img>` assets, and same-origin `fetch()` 5xx/network failures).
- Exclude the `netivo-vitals` handle from JS "combine/delay" optimizations, and purge the page cache after rotating the key in the dashboard.
- Return `false` from `netivo_action_logger_vitals_should_load` to skip front-end loading (e.g. until cookie consent), or `netivo_action_logger_admin_js_errors_should_load` to skip `wp-admin` error capture on specific admin screens. If the theme's `vendor/` directory is outside the web root, provide the script URL with `netivo_action_logger_vitals_script_url`.

See `docs/architecture/web-vitals.md` in the monorepo for the full design.

## Hooks
| Filter | Purpose |
|---|---|
| `netivo_action_logger_config` | Lowest-priority configuration values |
| `netivo_action_logger_defer_to_mu_plugin` | Return `false` to disable automatic deferral when `wp-mu-plugin` is active in the same request (default: `true`) |
| `netivo_action_logger_should_log_event` | `(bool $should_log, EventPayload $event, string $context)` — return `false` to skip non-protected events |
| `netivo_action_logger_tracked_post_types` | Post types the content listener logs (default: types with an admin UI or a public front end) |
| `netivo_action_logger_ignored_post_types` | Post types the content listener skips, even when tracked |
| `netivo_action_logger_tracked_options` | Options (name => severity) the settings listener logs |
| `netivo_action_logger_vitals_should_load` | Return `false` to skip the Web Vitals collector on a front-end request |
| `netivo_action_logger_skip_vitals_for_bot` | `(bool $skip, ?string $bot_slug)` — return `false` to measure Web Vitals for an identified bot |
| `netivo_action_logger_bot_signatures` | Extend or adjust the UA fragment => bot slug map used by `Vitals\BotClassifier` |
| `netivo_action_logger_skip_slow_request_for_bot` | `(bool $skip, ?string $bot_slug)` — return `false` to log non-5xx front-end slow requests for bots |
| `netivo_action_logger_error_log_paths` | `array<string, string>` (`path => source`) — add custom server log files or exclude detected paths in `ErrorLog\FileScanner` |
| `netivo_action_logger_admin_js_errors_should_load` | Return `false` to skip browser JS error capture on a `wp-admin` screen |
| `netivo_action_logger_vitals_script_url` | Override the collector script URL |
| `netivo_action_logger_file_integrity_paths` | Customize file paths hashed by `Security\FileIntegrityMonitor` |
| `netivo_action_logger_allowed_upload_php_paths` | Relative upload paths exempt from suspicious PHP upload detection |
| `netivo_action_logger_allowed_theme_php_paths` | Relative active-theme PHP paths exempt from webshell heuristic alerts (`suspicious_theme_file`) |
| `netivo_action_logger_mail_failed_severity` | Customize severity assigned to `mail_send_failed` events |
| `netivo_action_logger_ignored_http_hosts` | Hostnames excluded from `HttpFailureListener` logging |
| `netivo_action_logger_tracked_rest_4xx_statuses` | REST 4xx status codes logged as warnings (default `[401, 403, 429]`; `404` excluded) |
| `netivo_action_logger_ignored_rest_routes` | REST API route prefixes excluded from `EndpointFailureMonitor` |

## Development
```bash
composer install
composer test           # PHPUnit + Brain Monkey
composer phpstan        # PHPStan level 7
composer lint           # WordPress VIP coding standards
composer compatibility  # PHPCompatibility 8.2 – 8.5
```

See [`docs/architecture/wordpress-module.md`](../../docs/architecture/wordpress-module.md) for the full list of tracked events.
