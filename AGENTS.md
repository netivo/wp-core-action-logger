# packages/wp-module: agent guide

Composer module for Netivo themes (`netivo/wp-core-action-logger`) that captures WordPress admin actions, PHP errors and Web Vitals settings and sends them to the API. Guide: [docs/packages/wp-module.md](../../docs/packages/wp-module.md).

## Stack

PHP 8.2 – 8.5, WordPress 6.3+, `netivo/wp-core`, Composer, PHPUnit with Brain Monkey, PHPStan, PHP_CodeSniffer (WordPress VIP standards, PHPCompatibility).

## Rules

- Target PHP 8.5 typing and conventions, but every file must still parse and run on PHP 8.2: no typed class constants, property hooks, asymmetric visibility or other 8.3+ syntax. Check with `composer compatibility`.
- Follow `netivo/wp-core` module patterns. Namespace `Netivo\Module\ActionLogger\*`.
- Never slow down or break the site: events are buffered and delivered once on `shutdown` after the response is finished; failures go to the local queue (`{prefix}nt_action_log_queue`) and WP-Cron retries. Errors inside the module are caught and never reach visitors.
- No writable settings form in wp-admin. Configuration is read from `NETIVO_ACTION_LOGGER_*` constants, the theme config (`<theme>/config/*.config.php`, key `action_logger`), theme options and the `netivo_action_logger_config` filter, in that order.
- Redact passwords, tokens, cookies and card numbers before anything leaves the site (`src/Payload/`); never send post content or customer details.
- Every PHP class and method has a PHPDoc block with parameter and return types.
- Every listener has a Brain Monkey unit test in `tests/`.
- New constants, filters or tracked events go into `README.md` and `docs/architecture/wordpress-module.md`.
- `packages/wp-mu-plugin` mirrors most of this code under its own namespace and prefixes; port fixes to both.
- The package is mirrored to its own repository on every push to `main` (`split-wp-module.yml`); files in `.gitattributes` `export-ignore` stay out of Composer archives.

## Layout

- `src/Module.php`: bootstrap. `src/Config.php`: configuration resolution.
- `src/Listeners/`: auth, content, system, user, settings and WooCommerce hooks. `src/Payload/`: event and error payloads, redaction.
- `src/Transport/`: client, dispatcher and queue. `src/ErrorLog/`: error and log file collection. `src/Vitals/`: collector settings and script loading.
- `src/Admin/`: status page. `src/Cli/`: WP-CLI commands. `assets/js/`: the committed Web Vitals bundle (built from `packages/vitals-collector`).

## Commands

```bash
cd packages/wp-module
composer install
composer test           # PHPUnit + Brain Monkey
composer phpstan        # PHPStan
composer lint           # WordPress VIP coding standards
composer compatibility  # PHPCompatibility 8.2 – 8.5
```
