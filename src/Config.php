<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger;

use Netivo\Core\Theme;
use Netivo\Module\ActionLogger\Payload\EventPayload;
use ReflectionException;
use ReflectionProperty;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class Config
 *
 * Immutable module configuration. Values are resolved from (lowest to highest priority):
 * the `netivo_action_logger_config` filter, theme options stored in the database,
 * the Netivo theme configuration (`<theme>/config/*.config.php`, key `action_logger`)
 * and finally `NETIVO_ACTION_LOGGER_*` constants. There is intentionally no writable
 * admin form. Defining `NETIVO_ACTION_LOGGER_LOCK_CONFIG` as true makes the database
 * theme options (editable by any administrator) irrelevant for `api_url`, `api_key`
 * and `enabled`, so only code and constants can redirect or disable logging.
 */
final class Config {

	/**
	 * Deliver events at the end of the request, after the response was sent when possible.
	 */
	public const DELIVERY_SHUTDOWN = 'shutdown';

	/**
	 * Write every event to the local queue and let the cron worker deliver it.
	 */
	public const DELIVERY_QUEUE = 'queue';

	/**
	 * Default total HTTP timeout in seconds.
	 */
	public const DEFAULT_TIMEOUT = 3;

	/**
	 * Default cooldown in seconds between emergency direct HTTP fatal reports.
	 */
	public const DEFAULT_EMERGENCY_FATAL_COOLDOWN = 60;

	/**
	 * Default slow-request threshold in ms (enabled by default; 0 or false disables).
	 */
	public const DEFAULT_SLOW_REQUEST_MS = 1500;

	/**
	 * Default memory peak warning threshold (% of memory_limit; 0 disables).
	 */
	public const DEFAULT_MEMORY_WARN_PERCENT = 80;

	/**
	 * Default memory peak threshold percentage for the on-pressure memory profiler (40-99).
	 */
	public const DEFAULT_MEMORY_PROFILER_THRESHOLD_PERCENT = 70;

	/**
	 * Valid remote or local operating modes for the memory profiler.
	 */
	public const MEMORY_PROFILER_MODES = [ 'off', 'on_pressure', 'debug_window' ];

	/**
	 * Valid WooCommerce collection modes for automatic activity filtering.
	 */
	public const WC_COLLECTION_MODES = [ 'all', 'manual_only', 'off' ];

	/**
	 * Valid request contexts that may be excluded from logging (`admin` is always tracked).
	 */
	public const EXCLUDABLE_CONTEXTS = [ 'front', 'cron', 'rest', 'cli', 'ajax' ];

	/**
	 * Logged-in users with this capability are not measured by the Web Vitals
	 * collector (administrators skew real-user data; customers are kept).
	 */
	public const DEFAULT_VITALS_EXCLUDE_CAPABILITY = 'manage_options';

	/**
	 * Constant that, when true, stops database theme options from supplying the
	 * API URL, key and enabled flag.
	 */
	public const LOCK_CONSTANT = 'NETIVO_ACTION_LOGGER_LOCK_CONFIG';

	/**
	 * Site token format issued by the dashboard.
	 */
	private const KEY_PATTERN = '/^nt_live_[0-9a-f]{32}$/';

	/**
	 * Configuration key => constant name.
	 */
	private const CONSTANTS = [
		'api_url'         => 'NETIVO_ACTION_LOGGER_API_URL',
		'api_key'         => 'NETIVO_ACTION_LOGGER_API_KEY',
		'enabled'         => 'NETIVO_ACTION_LOGGER_ENABLED',
		'delivery'        => 'NETIVO_ACTION_LOGGER_DELIVERY',
		'timeout'         => 'NETIVO_ACTION_LOGGER_TIMEOUT',
		'trusted_proxies' => 'NETIVO_ACTION_LOGGER_TRUSTED_PROXIES',
		'vitals_enabled'            => 'NETIVO_ACTION_LOGGER_VITALS_ENABLED',
		'vitals_sample_rate'        => 'NETIVO_ACTION_LOGGER_VITALS_SAMPLE_RATE',
		'vitals_exclude_capability' => 'NETIVO_ACTION_LOGGER_VITALS_EXCLUDE_CAPABILITY',
		'file_integrity_enabled'    => 'NETIVO_ACTION_LOGGER_FILE_INTEGRITY_ENABLED',
		'mail_tracking'             => 'NETIVO_ACTION_LOGGER_MAIL_TRACKING',
		'http_failures_enabled'     => 'NETIVO_ACTION_LOGGER_HTTP_FAILURES_ENABLED',
		'slow_request_ms'           => 'NETIVO_ACTION_LOGGER_SLOW_REQUEST_MS',
		'slow_request_sample_rate'          => 'NETIVO_ACTION_LOGGER_SLOW_REQUEST_SAMPLE_RATE',
		'slow_query_explain'                => 'NETIVO_ACTION_LOGGER_SLOW_QUERY_EXPLAIN',
		'emergency_fatal_cooldown'  => 'NETIVO_ACTION_LOGGER_EMERGENCY_FATAL_COOLDOWN',
		'capture_runtime_errors'    => 'NETIVO_ACTION_LOGGER_CAPTURE_RUNTIME_ERRORS',
		'capture_db_errors'         => 'NETIVO_ACTION_LOGGER_CAPTURE_DB_ERRORS',
		'capture_endpoint_errors'   => 'NETIVO_ACTION_LOGGER_CAPTURE_ENDPOINT_ERRORS',
		'memory_warn_percent'       => 'NETIVO_ACTION_LOGGER_MEMORY_WARN_PERCENT',
		'wc_stock_changes'          => 'NETIVO_ACTION_LOGGER_WC_STOCK_CHANGES',
		'wc_order_status_changes'   => 'NETIVO_ACTION_LOGGER_WC_ORDER_STATUS_CHANGES',
		'excluded_roles'            => 'NETIVO_ACTION_LOGGER_EXCLUDED_ROLES',
		'excluded_contexts'         => 'NETIVO_ACTION_LOGGER_EXCLUDED_CONTEXTS',
		'disabled_categories'               => 'NETIVO_ACTION_LOGGER_DISABLED_CATEGORIES',
		'disabled_actions'                  => 'NETIVO_ACTION_LOGGER_DISABLED_ACTIONS',
		'memory_profiler_mode'              => 'NETIVO_ACTION_LOGGER_MEMORY_PROFILER_MODE',
		'memory_profiler_threshold_percent' => 'NETIVO_ACTION_LOGGER_MEMORY_PROFILER_THRESHOLD_PERCENT',
	];

	/**
	 * Configuration key => key inside the `theme_options` option.
	 */
	private const THEME_OPTIONS = [
		'api_url' => 'action_logger_api_url',
		'api_key' => 'action_logger_api_key',
		'enabled' => 'action_logger_enabled',
	];

	/**
	 * Config constructor.
	 *
	 * @param string   $api_url         Base URL of the Action Logger API.
	 * @param string   $api_key         Site token (`nt_live_...`).
	 * @param bool     $enabled         Whether logging is switched on.
	 * @param string   $delivery        One of the DELIVERY_* constants.
	 * @param int      $timeout         Total HTTP timeout in seconds.
	 * @param string[] $trusted_proxies Proxy IPs whose X-Forwarded-For header is trusted.
	 * @param bool       $vitals_enabled            Whether the Web Vitals collector may load on front-end pages.
	 * @param float|null $vitals_sample_rate        Local sample rate (0-1); null defers to the dashboard value.
	 * @param string     $vitals_exclude_capability Capability whose logged-in holders are not measured ('' = measure everyone).
	 * @param bool       $file_integrity_enabled    Whether the daily file integrity monitor is enabled.
	 * @param bool       $mail_tracking             Whether outgoing `wp_mail_failed` tracking is enabled.
	 * @param bool       $http_failures_enabled     Whether outbound `http_api_debug` failure tracking is enabled.
	 * @param int        $slow_request_ms           Slow request threshold in ms (default 1500; 0 or false disables).
	 * @param float      $slow_request_sample_rate  Slow request sampling rate (0-1).
	 * @param int        $emergency_fatal_cooldown  Cooldown in seconds between emergency HTTP fatal reports (0 = disabled).
	 * @param bool       $capture_runtime_errors    Whether non-fatal runtime PHP errors are captured via set_error_handler().
	 * @param bool       $capture_db_errors         Whether `$wpdb` / `$EZSQL_ERROR` SQL errors are captured on shutdown.
	 * @param bool          $capture_endpoint_errors   Whether REST API (`>= 500`, `401`, `403`, `429`) and AJAX failures are captured.
	 * @param int           $memory_warn_percent       Peak memory warning threshold percentage (0 = disabled; positive clamped to 50-99).
	 * @param string|null   $wc_stock_changes          Local override for WooCommerce stock tracking (`all`, `manual_only`, `off`, or null for remote).
	 * @param string|null   $wc_order_status_changes   Local override for WooCommerce order status tracking (`all`, `manual_only`, `off`, or null for remote).
	 * @param string[]|null $excluded_roles            Local override of excluded user roles (null defers to remote).
	 * @param string[]|null $excluded_contexts         Local override of excluded request contexts (null defers to remote).
	 * @param string[]|null $disabled_categories               Local override of disabled categories (null defers to remote).
	 * @param string[]|null $disabled_actions                  Local override of disabled action slugs (null defers to remote).
	 * @param string|null   $memory_profiler_mode              Local override for memory profiler mode (`off`, `on_pressure`, `debug_window`, or null for remote).
	 * @param int|null      $memory_profiler_threshold_percent Local override for memory profiler pressure threshold (40-99, or null for remote).
	 * @param bool          $slow_query_explain                Opt-in safe EXPLAIN plans on slow SELECT queries.
	 */
	public function __construct(
		private readonly string $api_url,
		private readonly string $api_key,
		private readonly bool $enabled,
		private readonly string $delivery,
		private readonly int $timeout,
		private readonly array $trusted_proxies,
		private readonly bool $vitals_enabled = true,
		private readonly ?float $vitals_sample_rate = null,
		private readonly string $vitals_exclude_capability = self::DEFAULT_VITALS_EXCLUDE_CAPABILITY,
		private readonly bool $file_integrity_enabled = true,
		private readonly bool $mail_tracking = true,
		private readonly bool $http_failures_enabled = true,
		private readonly int $slow_request_ms = self::DEFAULT_SLOW_REQUEST_MS,
		private readonly float $slow_request_sample_rate = 1.0,
		private readonly int $emergency_fatal_cooldown = self::DEFAULT_EMERGENCY_FATAL_COOLDOWN,
		private readonly bool $capture_runtime_errors = true,
		private readonly bool $capture_db_errors = true,
		private readonly bool $capture_endpoint_errors = true,
		private readonly int $memory_warn_percent = self::DEFAULT_MEMORY_WARN_PERCENT,
		private readonly ?string $wc_stock_changes = null,
		private readonly ?string $wc_order_status_changes = null,
		private readonly ?array $excluded_roles = null,
		private readonly ?array $excluded_contexts = null,
		private readonly ?array $disabled_categories = null,
		private readonly ?array $disabled_actions = null,
		private readonly ?string $memory_profiler_mode = null,
		private readonly ?int $memory_profiler_threshold_percent = null,
		private readonly bool $slow_query_explain = false
	) {
	}

	/**
	 * Resolves the configuration from `NETIVO_ACTION_LOGGER_*` constants and
	 * defaults only, without calling WordPress hooks or reading theme/DB options.
	 * Safe during early bootstrap before the theme loads.
	 *
	 * @return self
	 */
	public static function from_constants_only(): self {
		return self::from_array( array_merge( self::defaults(), self::from_constants() ) );
	}

	/**
	 * Resolves the configuration from all supported sources.
	 *
	 * @return self
	 */
	public static function load(): self {
		$values = self::defaults();

		$filtered = apply_filters( 'netivo_action_logger_config', $values );
		if ( is_array( $filtered ) ) {
			$values = array_merge( $values, self::known( $filtered ) );
		}

		$values = array_merge(
			$values,
			self::is_locked() ? [] : self::from_theme_options(),
			self::from_theme_config(),
			self::from_constants()
		);

		return self::from_array( $values );
	}

	/**
	 * Builds a configuration from raw values, normalizing types.
	 *
	 * @param array<string, mixed> $values Raw configuration values.
	 *
	 * @return self
	 */
	public static function from_array( array $values ): self {
		$values = array_merge( self::defaults(), $values );

		$delivery = is_string( $values['delivery'] ) ? strtolower( trim( $values['delivery'] ) ) : '';
		if ( ! in_array( $delivery, [ self::DELIVERY_SHUTDOWN, self::DELIVERY_QUEUE ], true ) ) {
			$delivery = self::DELIVERY_SHUTDOWN;
		}

		$timeout = is_numeric( $values['timeout'] ) ? (int) $values['timeout'] : self::DEFAULT_TIMEOUT;

		$proxies = $values['trusted_proxies'];
		if ( is_string( $proxies ) ) {
			$proxies = explode( ',', $proxies );
		}
		$proxies = is_array( $proxies ) ? array_values( array_filter( array_map( 'trim', array_filter( $proxies, 'is_string' ) ) ) ) : [];

		return new self(
			is_string( $values['api_url'] ) ? trim( $values['api_url'] ) : '',
			is_string( $values['api_key'] ) ? trim( $values['api_key'] ) : '',
			self::to_bool( $values['enabled'] ),
			$delivery,
			max( 1, min( 10, $timeout ) ),
			$proxies,
			self::to_bool( $values['vitals_enabled'] ?? true ),
			self::to_rate( $values['vitals_sample_rate'] ?? null ),
			self::to_capability( $values['vitals_exclude_capability'] ?? self::DEFAULT_VITALS_EXCLUDE_CAPABILITY ),
			self::to_bool( $values['file_integrity_enabled'] ?? true ),
			self::to_bool( $values['mail_tracking'] ?? true ),
			self::to_bool( $values['http_failures_enabled'] ?? true ),
			self::to_slow_request_ms( $values['slow_request_ms'] ?? null ),
			self::to_rate( $values['slow_request_sample_rate'] ?? 1.0 ) ?? 1.0,
			self::to_cooldown( $values['emergency_fatal_cooldown'] ?? self::DEFAULT_EMERGENCY_FATAL_COOLDOWN ),
			self::to_bool( $values['capture_runtime_errors'] ?? true ),
			self::to_bool( $values['capture_db_errors'] ?? true ),
			self::to_bool( $values['capture_endpoint_errors'] ?? true ),
			self::to_memory_warn_percent( $values['memory_warn_percent'] ?? self::DEFAULT_MEMORY_WARN_PERCENT ),
			self::to_wc_mode( $values['wc_stock_changes'] ?? null ),
			self::to_wc_mode( $values['wc_order_status_changes'] ?? null ),
			self::to_slug_list( $values['excluded_roles'] ?? null, true ),
			self::to_slug_list( $values['excluded_contexts'] ?? null, true, self::EXCLUDABLE_CONTEXTS ),
			self::to_slug_list( $values['disabled_categories'] ?? null, true, EventPayload::CATEGORIES ),
			self::to_slug_list( $values['disabled_actions'] ?? null, false ),
			self::to_memory_profiler_mode( $values['memory_profiler_mode'] ?? null ),
			self::to_memory_profiler_threshold_percent( $values['memory_profiler_threshold_percent'] ?? null ),
			self::to_bool( $values['slow_query_explain'] ?? false )
		);
	}

	/**
	 * Normalizes `slow_request_ms`: defaults to `DEFAULT_SLOW_REQUEST_MS` (1500);
	 * explicit `0`, `false`, `'0'`, `'false'`, `'off'`, or `'no'` disables it.
	 *
	 * @param mixed $value Raw configuration value.
	 *
	 * @return int
	 */
	private static function to_slow_request_ms( mixed $value ): int {
		if ( null === $value || '' === $value ) {
			return self::DEFAULT_SLOW_REQUEST_MS;
		}
		if ( false === $value ) {
			return 0;
		}
		if ( is_string( $value ) ) {
			$normalized = strtolower( trim( $value ) );
			if ( in_array( $normalized, [ '0', 'false', 'off', 'no' ], true ) ) {
				return 0;
			}
			if ( '' === $normalized ) {
				return self::DEFAULT_SLOW_REQUEST_MS;
			}

			return is_numeric( $normalized ) ? max( 0, (int) $normalized ) : self::DEFAULT_SLOW_REQUEST_MS;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return max( 0, (int) $value );
		}

		return self::DEFAULT_SLOW_REQUEST_MS;
	}

	/**
	 * Normalizes the memory profiler mode, or returns null to defer to remote settings.
	 *
	 * @param mixed $value Raw value.
	 *
	 * @return string|null
	 */
	private static function to_memory_profiler_mode( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$normalized = strtolower( trim( $value ) );

		return in_array( $normalized, self::MEMORY_PROFILER_MODES, true ) ? $normalized : null;
	}

	/**
	 * Normalizes the memory profiler threshold percentage (40-99), or returns null to defer to remote settings.
	 *
	 * @param mixed $value Raw value.
	 *
	 * @return int|null
	 */
	private static function to_memory_profiler_threshold_percent( mixed $value ): ?int {
		if ( ! is_numeric( $value ) ) {
			return null;
		}

		return max( 40, min( 99, (int) $value ) );
	}

	/**
	 * Normalizes a WooCommerce collection mode, or returns null to defer to remote settings.
	 *
	 * @param mixed $value Raw value.
	 *
	 * @return string|null
	 */
	private static function to_wc_mode( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$normalized = strtolower( trim( $value ) );

		return in_array( $normalized, self::WC_COLLECTION_MODES, true ) ? $normalized : null;
	}

	/**
	 * Normalizes a comma-separated string or string array into deduplicated slugs;
	 * returns null when unset, or `[]` for `'none'`.
	 *
	 * @param mixed         $value     Raw value.
	 * @param bool          $lowercase Whether to lowercase slugs.
	 * @param string[]|null $allowed   Optional allowlist of slugs.
	 *
	 * @return string[]|null
	 */
	private static function to_slug_list( mixed $value, bool $lowercase, ?array $allowed = null ): ?array {
		if ( null === $value ) {
			return null;
		}
		if ( is_string( $value ) ) {
			$trimmed = trim( $value );
			if ( '' === $trimmed ) {
				return null;
			}
			if ( 'none' === strtolower( $trimmed ) ) {
				return [];
			}
			$items = preg_split( '/[\s,]+/', $trimmed ) ?: [];
		} elseif ( is_array( $value ) ) {
			$items = array_filter( $value, 'is_string' );
		} else {
			return null;
		}

		$result = [];
		foreach ( $items as $item ) {
			$clean = $lowercase ? strtolower( trim( $item ) ) : trim( $item );
			if ( '' === $clean || ( null !== $allowed && ! in_array( $clean, $allowed, true ) ) ) {
				continue;
			}
			$result[ $clean ] = $clean;
		}

		return array_values( $result );
	}

	/**
	 * Normalizes the peak memory warning threshold percentage; 0 disables it, positive values clamp to 50-99.
	 *
	 * @param mixed $value Raw value.
	 *
	 * @return int
	 */
	private static function to_memory_warn_percent( mixed $value ): int {
		if ( ! is_numeric( $value ) ) {
			return self::DEFAULT_MEMORY_WARN_PERCENT;
		}
		$percent = (int) $value;
		if ( $percent <= 0 ) {
			return 0;
		}

		return max( 50, min( 99, $percent ) );
	}

	/**
	 * Normalizes the emergency fatal cooldown in seconds; 0 disables it, positive values clamp to 10-3600s.
	 *
	 * @param mixed $value Raw value.
	 *
	 * @return int
	 */
	private static function to_cooldown( mixed $value ): int {
		if ( ! is_numeric( $value ) ) {
			return self::DEFAULT_EMERGENCY_FATAL_COOLDOWN;
		}
		$seconds = (int) $value;
		if ( $seconds <= 0 ) {
			return 0;
		}

		return max( 10, min( 3600, $seconds ) );
	}

	/**
	 * Normalizes a sample rate to 0-1; null when unset or not numeric.
	 *
	 * @param mixed $value Raw value (float, int or numeric string).
	 *
	 * @return float|null
	 */
	private static function to_rate( mixed $value ): ?float {
		if ( ! is_numeric( $value ) ) {
			return null;
		}

		return max( 0.0, min( 1.0, (float) $value ) );
	}

	/**
	 * Normalizes the excluded capability; `none` (or an empty value) measures everyone.
	 *
	 * @param mixed $value Raw value.
	 *
	 * @return string
	 */
	private static function to_capability( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return self::DEFAULT_VITALS_EXCLUDE_CAPABILITY;
		}
		$value = trim( $value );

		return 'none' === strtolower( $value ) ? '' : $value;
	}

	/**
	 * Default values used when no source provides a setting.
	 *
	 * @return array<string, mixed>
	 */
	private static function defaults(): array {
		return [
			'api_url'         => '',
			'api_key'         => '',
			'enabled'         => true,
			'delivery'        => self::DELIVERY_SHUTDOWN,
			'timeout'         => self::DEFAULT_TIMEOUT,
			'trusted_proxies' => [],
			'vitals_enabled'            => true,
			'vitals_sample_rate'        => null,
			'vitals_exclude_capability' => self::DEFAULT_VITALS_EXCLUDE_CAPABILITY,
			'file_integrity_enabled'    => true,
			'mail_tracking'             => true,
			'http_failures_enabled'     => true,
			'slow_request_ms'                   => self::DEFAULT_SLOW_REQUEST_MS,
			'slow_request_sample_rate'          => 1.0,
			'slow_query_explain'                => false,
			'emergency_fatal_cooldown'  => self::DEFAULT_EMERGENCY_FATAL_COOLDOWN,
			'capture_runtime_errors'    => true,
			'capture_db_errors'         => true,
			'capture_endpoint_errors'   => true,
			'memory_warn_percent'       => self::DEFAULT_MEMORY_WARN_PERCENT,
			'wc_stock_changes'          => null,
			'wc_order_status_changes'   => null,
			'excluded_roles'            => null,
			'excluded_contexts'         => null,
			'disabled_categories'               => null,
			'disabled_actions'                  => null,
			'memory_profiler_mode'              => null,
			'memory_profiler_threshold_percent' => null,
		];
	}

	/**
	 * Keeps only recognized, non-null configuration keys.
	 *
	 * @param array<mixed> $values Values from an external source.
	 *
	 * @return array<string, mixed>
	 */
	private static function known( array $values ): array {
		$result = [];
		foreach ( array_keys( self::defaults() ) as $key ) {
			if ( array_key_exists( $key, $values ) && null !== $values[ $key ] && '' !== $values[ $key ] ) {
				$result[ $key ] = $values[ $key ];
			}
		}

		return $result;
	}

	/**
	 * Whether theme options in the database are ignored (`NETIVO_ACTION_LOGGER_LOCK_CONFIG`).
	 *
	 * @return bool
	 */
	public static function is_locked(): bool {
		return defined( self::LOCK_CONSTANT ) && self::to_bool( constant( self::LOCK_CONSTANT ) );
	}

	/**
	 * Reads `action_logger_*` keys from the `theme_options` option.
	 *
	 * @return array<string, mixed>
	 */
	private static function from_theme_options(): array {
		$options = get_option( 'theme_options', [] );
		if ( ! is_array( $options ) ) {
			return [];
		}

		$values = [];
		foreach ( self::THEME_OPTIONS as $key => $option_key ) {
			if ( array_key_exists( $option_key, $options ) ) {
				$values[ $key ] = $options[ $option_key ];
			}
		}

		return self::known( $values );
	}

	/**
	 * Reads the `action_logger` section of the active Netivo theme configuration.
	 *
	 * `Theme::get_instance()` cannot be called on the abstract base class, so the
	 * already-created theme instance is looked up instead. It exists once the theme's
	 * functions.php has run, which is why the module resolves its configuration on
	 * `after_setup_theme`.
	 *
	 * @return array<string, mixed>
	 */
	private static function from_theme_config(): array {
		if ( ! class_exists( Theme::class ) ) {
			return [];
		}

		try {
			$instances = ( new ReflectionProperty( Theme::class, 'instances' ) )->getValue();
		} catch ( ReflectionException ) {
			return [];
		}

		if ( ! is_array( $instances ) ) {
			return [];
		}

		foreach ( $instances as $instance ) {
			if ( $instance instanceof Theme ) {
				$section = $instance->get_configuration()['action_logger'] ?? [];

				return is_array( $section ) ? self::known( $section ) : [];
			}
		}

		return [];
	}

	/**
	 * Reads `NETIVO_ACTION_LOGGER_*` constants.
	 *
	 * @return array<string, mixed>
	 */
	private static function from_constants(): array {
		$values = [];
		foreach ( self::CONSTANTS as $key => $constant ) {
			if ( defined( $constant ) ) {
				$values[ $key ] = constant( $constant );
			}
		}

		return self::known( $values );
	}

	/**
	 * Interprets booleans written as strings or numbers in config files.
	 *
	 * @param mixed $value Raw value.
	 *
	 * @return bool
	 */
	private static function to_bool( mixed $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) || is_int( $value ) ) {
			return filter_var( $value, FILTER_VALIDATE_BOOLEAN );
		}

		return (bool) $value;
	}

	/**
	 * Returns the configured API base URL.
	 *
	 * @return string
	 */
	public function api_url(): string {
		return $this->api_url;
	}

	/**
	 * Returns the configured site token.
	 *
	 * @return string
	 */
	public function api_key(): string {
		return $this->api_key;
	}

	/**
	 * Whether logging is switched on (independent of validity).
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return $this->enabled;
	}

	/**
	 * Returns the delivery mode (one of the DELIVERY_* constants).
	 *
	 * @return string
	 */
	public function delivery(): string {
		return $this->delivery;
	}

	/**
	 * Returns the total HTTP timeout in seconds (1-10).
	 *
	 * @return int
	 */
	public function timeout(): int {
		return $this->timeout;
	}

	/**
	 * Returns proxy IPs whose forwarded-for header is trusted.
	 *
	 * @return string[]
	 */
	public function trusted_proxies(): array {
		return $this->trusted_proxies;
	}

	/**
	 * Full URL of the ingestion endpoint.
	 *
	 * @return string
	 */
	public function endpoint(): string {
		$base = rtrim( $this->api_url, '/' );
		if ( ! str_ends_with( $base, '/api/v1' ) ) {
			$base .= '/api/v1';
		}

		return $base . '/ingest';
	}

	/**
	 * Full URL of the error-log ingestion endpoint.
	 *
	 * @return string
	 */
	public function errors_endpoint(): string {
		return $this->endpoint() . '/errors';
	}

	/**
	 * Full URL of the background health snapshot endpoint.
	 *
	 * @return string
	 */
	public function health_endpoint(): string {
		return $this->endpoint() . '/health';
	}

	/**
	 * Full URL of the public browser JS error beacon endpoint.
	 *
	 * @return string
	 */
	public function browser_errors_endpoint(): string {
		return $this->endpoint() . '/browser-errors';
	}

	/**
	 * Full URL of the slow server request telemetry endpoint.
	 *
	 * @return string
	 */
	public function slow_requests_endpoint(): string {
		return $this->endpoint() . '/slow-requests';
	}

	/**
	 * Full URL of the memory profile snapshot ingestion endpoint.
	 *
	 * @return string
	 */
	public function memory_profiles_endpoint(): string {
		return $this->endpoint() . '/memory-profiles';
	}

	/**
	 * Full URL of the endpoint returning the site's memory profiler mode and threshold.
	 *
	 * @return string
	 */
	public function memory_profiler_config_endpoint(): string {
		return $this->endpoint() . '/memory-profiler-config';
	}

	/**
	 * Full URL of the endpoint claiming a pending on-demand hook profile job.
	 *
	 * @return string
	 */
	public function hook_profile_endpoint(): string {
		return $this->endpoint() . '/hook-profile';
	}

	/**
	 * Full URL of the endpoint reporting an on-demand hook profile result.
	 *
	 * @return string
	 */
	public function hook_profile_report_endpoint(): string {
		return $this->endpoint() . '/hook-profile/report';
	}

	/**
	 * Full URL of the public Web Vitals beacon endpoint browsers post to.
	 *
	 * @return string
	 */
	public function vitals_endpoint(): string {
		return $this->endpoint() . '/vitals';
	}

	/**
	 * Full URL of the endpoint returning the site's Web Vitals settings and public key.
	 *
	 * @return string
	 */
	public function vitals_config_endpoint(): string {
		return $this->endpoint() . '/vitals-config';
	}

	/**
	 * Full URL of the endpoint returning the site's collection granularity settings.
	 *
	 * @return string
	 */
	public function collection_config_endpoint(): string {
		return $this->endpoint() . '/collection-config';
	}

	/**
	 * Whether the Web Vitals collector may load (the dashboard can still disable it).
	 *
	 * @return bool
	 */
	public function vitals_enabled(): bool {
		return $this->vitals_enabled;
	}

	/**
	 * Local sample-rate override (0-1), or null to use the dashboard value.
	 *
	 * @return float|null
	 */
	public function vitals_sample_rate(): ?float {
		return $this->vitals_sample_rate;
	}

	/**
	 * Capability whose logged-in holders are not measured; '' measures everyone.
	 *
	 * @return string
	 */
	public function vitals_exclude_capability(): string {
		return $this->vitals_exclude_capability;
	}

	/**
	 * Whether the opt-in daily file integrity monitor is enabled.
	 *
	 * @return bool
	 */
	public function file_integrity_enabled(): bool {
		return $this->file_integrity_enabled;
	}

	/**
	 * Whether outgoing `wp_mail_failed` tracking is enabled.
	 *
	 * @return bool
	 */
	public function mail_tracking_enabled(): bool {
		return $this->mail_tracking;
	}

	/**
	 * Whether outbound `http_api_debug` failure tracking is enabled.
	 *
	 * @return bool
	 */
	public function http_failures_enabled(): bool {
		return $this->http_failures_enabled;
	}

	/**
	 * Slow request threshold in milliseconds (0 = disabled).
	 *
	 * @return int
	 */
	public function slow_request_ms(): int {
		return $this->slow_request_ms;
	}

	/**
	 * Slow request sampling rate (0-1).
	 *
	 * @return float
	 */
	public function slow_request_sample_rate(): float {
		return $this->slow_request_sample_rate;
	}

	/**
	 * Whether opt-in safe EXPLAIN plans should be collected on slow SELECT queries.
	 *
	 * @return bool
	 */
	public function slow_query_explain(): bool {
		return $this->slow_query_explain;
	}

	/**
	 * Minimum seconds between direct emergency HTTP fatal reports (0 = disabled).
	 *
	 * @return int
	 */
	public function emergency_fatal_cooldown(): int {
		return $this->emergency_fatal_cooldown;
	}

	/**
	 * Whether non-fatal PHP runtime errors are captured via `set_error_handler()`
	 * regardless of `error_reporting()`.
	 *
	 * @return bool
	 */
	public function capture_runtime_errors(): bool {
		return $this->capture_runtime_errors;
	}

	/**
	 * Whether `$wpdb` / `$EZSQL_ERROR` database errors are captured on shutdown.
	 *
	 * @return bool
	 */
	public function capture_db_errors(): bool {
		return $this->capture_db_errors;
	}

	/**
	 * Whether REST API (`>= 500`, `401`, `403`, `429`) and AJAX failures are captured.
	 *
	 * @return bool
	 */
	public function capture_endpoint_errors(): bool {
		return $this->capture_endpoint_errors;
	}

	/**
	 * Peak memory warning threshold percentage (0 = disabled; positive values 50-99).
	 *
	 * @return int
	 */
	public function memory_warn_percent(): int {
		return $this->memory_warn_percent;
	}

	/**
	 * Local override for WooCommerce stock tracking mode, or null to defer to remote settings.
	 *
	 * @return string|null
	 */
	public function wc_stock_changes(): ?string {
		return $this->wc_stock_changes;
	}

	/**
	 * Local override for WooCommerce order status tracking mode, or null to defer to remote settings.
	 *
	 * @return string|null
	 */
	public function wc_order_status_changes(): ?string {
		return $this->wc_order_status_changes;
	}

	/**
	 * Local override of excluded WordPress user roles, or null to defer to remote settings.
	 *
	 * @return string[]|null
	 */
	public function excluded_roles(): ?array {
		return $this->excluded_roles;
	}

	/**
	 * Local override of excluded request contexts, or null to defer to remote settings.
	 *
	 * @return string[]|null
	 */
	public function excluded_contexts(): ?array {
		return $this->excluded_contexts;
	}

	/**
	 * Local override of disabled event categories, or null to defer to remote settings.
	 *
	 * @return string[]|null
	 */
	public function disabled_categories(): ?array {
		return $this->disabled_categories;
	}

	/**
	 * Local override of disabled action slugs, or null to defer to remote settings.
	 *
	 * @return string[]|null
	 */
	public function disabled_actions(): ?array {
		return $this->disabled_actions;
	}

	/**
	 * Local override for memory profiler operating mode (`off`, `on_pressure`, `debug_window`), or null to defer to remote settings.
	 *
	 * @return string|null
	 */
	public function memory_profiler_mode(): ?string {
		return $this->memory_profiler_mode;
	}

	/**
	 * Local override for memory profiler pressure threshold percentage (40-99), or null to defer to remote settings.
	 *
	 * @return int|null
	 */
	public function memory_profiler_threshold_percent(): ?int {
		return $this->memory_profiler_threshold_percent;
	}

	/**
	 * Lists configuration problems that prevent delivery.
	 *
	 * @return string[]
	 */
	public function errors(): array {
		$errors = [];

		if ( '' === $this->api_url ) {
			$errors[] = 'API URL is not configured (NETIVO_ACTION_LOGGER_API_URL).';
		} elseif ( ! self::is_valid_url( $this->api_url ) ) {
			$errors[] = 'API URL must be an absolute http(s) URL.';
		} elseif ( ! self::is_secure_enough( $this->api_url ) ) {
			$errors[] = 'API URL must use https:// (http:// is accepted only for localhost, 127.0.0.1, ::1, *.test, *.local or a local/development environment).';
		}

		if ( '' === $this->api_key ) {
			$errors[] = 'API key is not configured (NETIVO_ACTION_LOGGER_API_KEY).';
		} elseif ( 1 !== preg_match( self::KEY_PATTERN, $this->api_key ) ) {
			$errors[] = 'API key must have the format nt_live_ followed by 32 hex characters.';
		}

		return $errors;
	}

	/**
	 * Whether the module should capture and deliver events.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return $this->enabled && [] === $this->errors();
	}

	/**
	 * Site token with the middle part hidden, safe to display.
	 *
	 * @return string
	 */
	public function masked_key(): string {
		if ( strlen( $this->api_key ) <= 16 ) {
			return '' === $this->api_key ? '' : str_repeat( '•', 8 );
		}

		return substr( $this->api_key, 0, 12 ) . '…' . substr( $this->api_key, -4 );
	}

	/**
	 * Whether the URL may carry the Bearer token: https always, plain http only
	 * for loopback/dev hosts or a local/development WordPress environment.
	 *
	 * @param string $url Valid absolute http(s) URL.
	 *
	 * @return bool
	 */
	private static function is_secure_enough( string $url ): bool {
		if ( 'https' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
			return true;
		}

		$host = strtolower( trim( (string) wp_parse_url( $url, PHP_URL_HOST ), '[]' ) );
		if ( in_array( $host, [ 'localhost', '127.0.0.1', '::1' ], true ) || str_ends_with( $host, '.test' ) || str_ends_with( $host, '.local' ) ) {
			return true;
		}

		$environment = function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production';

		return in_array( $environment, [ 'local', 'development' ], true );
	}

	/**
	 * Checks for an absolute http(s) URL with a host.
	 *
	 * @param string $url URL to check.
	 *
	 * @return bool
	 */
	private static function is_valid_url( string $url ): bool {
		if ( false === filter_var( $url, FILTER_VALIDATE_URL ) ) {
			return false;
		}
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );

		return in_array( $scheme, [ 'http', 'https' ], true ) && '' !== (string) wp_parse_url( $url, PHP_URL_HOST );
	}
}
