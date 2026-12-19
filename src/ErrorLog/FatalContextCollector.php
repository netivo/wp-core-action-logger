<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\ErrorLog;

use Netivo\Module\ActionLogger\Payload\Redactor;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class FatalContextCollector
 *
 * Collects zero-overhead, strictly in-memory diagnostic context when a PHP fatal
 * error (such as `Maximum execution time exceeded`) or uncaught exception occurs.
 * Tracks outbound WordPress HTTP calls via lightweight hook observers (excluding
 * calls targeting the Action Logger API origin) and snapshots timing limits,
 * active WordPress hooks, safe endpoint identity, and `$wpdb` state on demand.
 */
final class FatalContextCollector {

	/**
	 * Maximum concurrent in-flight outbound HTTP calls tracked in memory.
	 */
	public const MAX_IN_FLIGHT = 20;

	/**
	 * Minimum duration (ms) for a completed outbound HTTP call to be reported as `http_slowest`.
	 */
	public const SLOW_HTTP_THRESHOLD_MS = 500;

	/**
	 * Maximum number of innermost active WordPress hooks kept from `$GLOBALS['wp_current_filter']`.
	 */
	public const MAX_ACTIVE_HOOKS = 10;

	/**
	 * Shutdown/error-handler hooks stripped from the active hook stack because they
	 * only reflect the fatal-reporting path itself.
	 *
	 * @var string[]
	 */
	private const IGNORED_HOOKS = [
		'shutdown',
		'wp_should_handle_php_error',
		'wp_php_error_message',
		'wp_php_error_args',
	];

	/**
	 * Generic WordPress bootstrap hooks skipped when deriving `cron_hook`.
	 *
	 * @var string[]
	 */
	private const BOOTSTRAP_HOOKS = [
		'muplugins_loaded',
		'plugins_loaded',
		'setup_theme',
		'after_setup_theme',
		'init',
		'wp_loaded',
	];

	/**
	 * Lowercased `scheme://host[:port]` origin of the Action Logger API to exclude from HTTP tracking.
	 *
	 * @var string|null
	 */
	private ?string $excluded_origin = null;

	/**
	 * Whether outbound HTTP hooks have already been registered.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * Currently in-flight outbound HTTP requests keyed by raw URL.
	 *
	 * @var array<string, array{target: string, started_at: float}>
	 */
	private array $in_flight = [];

	/**
	 * Count of completed outbound HTTP calls observed during this request.
	 *
	 * @var int
	 */
	private int $http_call_count = 0;

	/**
	 * Cumulative duration (ms) of completed outbound HTTP calls in this request.
	 *
	 * @var float
	 */
	private float $http_total_ms = 0.0;

	/**
	 * Slowest completed outbound HTTP call observed during this request.
	 *
	 * @var array{target: string, duration_ms: int}|null
	 */
	private ?array $slowest_http = null;

	/**
	 * FatalContextCollector constructor.
	 *
	 * @param string $excluded_endpoint Action Logger API endpoint URL to exclude from HTTP tracking.
	 */
	public function __construct( string $excluded_endpoint = '' ) {
		$this->set_excluded_endpoint( $excluded_endpoint );
	}

	/**
	 * Updates the excluded API origin once full configuration is resolved.
	 *
	 * @param string $endpoint Action Logger API endpoint URL.
	 *
	 * @return void
	 */
	public function set_excluded_endpoint( string $endpoint ): void {
		$this->excluded_origin = self::extract_origin( $endpoint );
	}

	/**
	 * Registers lightweight outbound HTTP timing observers. Idempotent and safe pre-boot.
	 *
	 * @return void
	 */
	public function register(): void {
		if ( $this->registered ) {
			return;
		}
		if ( ! function_exists( 'add_filter' ) || ! function_exists( 'add_action' ) ) {
			return;
		}

		$this->registered = true;

		// phpcs:ignore WordPressVIPMinimum.Hooks.RestrictedHooks.http_request_args -- Read-only timing observer; returns $args unchanged without modifying timeouts.
		add_filter( 'http_request_args', [ $this, 'on_http_request_args' ], 10, 2 );
		add_action( 'http_api_debug', [ $this, 'on_http_api_debug' ], 10, 5 );
	}

	/**
	 * Records the start of an outbound WordPress HTTP API request without modifying `$args`.
	 *
	 * @param mixed  $args Request arguments array.
	 * @param string $url  Target URL.
	 *
	 * @return mixed The unchanged `$args`.
	 */
	public function on_http_request_args( mixed $args, string $url = '' ): mixed {
		try {
			if ( '' === $url || $this->is_excluded_url( $url ) ) {
				return $args;
			}

			$method = is_array( $args ) && isset( $args['method'] ) && is_string( $args['method'] )
				? strtoupper( $args['method'] )
				: 'GET';

			if ( count( $this->in_flight ) >= self::MAX_IN_FLIGHT && ! isset( $this->in_flight[ $url ] ) ) {
				array_shift( $this->in_flight );
			}

			$this->in_flight[ $url ] = [
				'target'     => self::sanitize_http_target( $method, $url ),
				'started_at' => microtime( true ),
			];
		} catch ( Throwable $e ) {
			unset( $e );
		}

		return $args;
	}

	/**
	 * Completes timing for a tracked outbound WordPress HTTP API request.
	 *
	 * @param mixed  $response    Response array or `WP_Error` (unused).
	 * @param string $context     WordPress HTTP debug context (unused).
	 * @param string $transport   Transport class name (unused).
	 * @param mixed  $parsed_args Parsed request arguments (unused).
	 * @param string $url         Target request URL.
	 *
	 * @return void
	 */
	public function on_http_api_debug( mixed $response, string $context = '', string $transport = '', mixed $parsed_args = [], string $url = '' ): void {
		unset( $response, $context, $transport, $parsed_args );

		try {
			if ( '' === $url || $this->is_excluded_url( $url ) || ! isset( $this->in_flight[ $url ] ) ) {
				return;
			}

			$entry = $this->in_flight[ $url ];
			unset( $this->in_flight[ $url ] );

			$duration_ms = max( 0.0, ( microtime( true ) - $entry['started_at'] ) * 1000.0 );
			++$this->http_call_count;
			$this->http_total_ms += $duration_ms;

			$rounded_ms = (int) round( $duration_ms );
			if ( null === $this->slowest_http || $rounded_ms > $this->slowest_http['duration_ms'] ) {
				$this->slowest_http = [
					'target'      => $entry['target'],
					'duration_ms' => $rounded_ms,
				];
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Collects a safe, strictly in-memory diagnostic snapshot for fatal errors and exceptions.
	 * Never executes database queries and never throws.
	 *
	 * @param float|null  $now                Optional microtime override for deterministic tests.
	 * @param int|null    $max_execution_time Optional `max_execution_time` override (seconds) for tests.
	 * @param string|null $memory_limit_raw   Optional `memory_limit` INI override for tests.
	 * @param bool|null   $savequeries        Optional override for `SAVEQUERIES` constant in tests.
	 *
	 * @return array<string, mixed>
	 */
	public function collect(
		?float $now = null,
		?int $max_execution_time = null,
		?string $memory_limit_raw = null,
		?bool $savequeries = null
	): array {
		$now_ts  = $now ?? microtime( true );
		$context = self::request_context();
		$path    = self::sanitize_request_path();
		$method  = self::sanitize_request_method();

		$metadata = [
			'php_version'     => PHP_VERSION,
			'memory_peak_mb'  => round( memory_get_peak_usage( true ) / 1048576, 2 ),
			'request_uri'     => $path,
			'request_method'  => $method,
			'request_context' => $context,
		];

		$this->attach_limits_and_timing( $metadata, $now_ts, $max_execution_time, $memory_limit_raw );
		$this->attach_hooks( $metadata, $context );
		$this->attach_target_identity( $metadata, $context, $path );
		$this->attach_database_snapshot( $metadata, $savequeries );
		$this->attach_http_snapshot( $metadata, $now_ts );

		return $metadata;
	}

	/**
	 * Adds memory limit, `max_execution_time`, and wall-clock elapsed time to `$metadata`.
	 *
	 * @param array<string, mixed> $metadata           Metadata map modified in place.
	 * @param float                $now_ts             Current microtime timestamp.
	 * @param int|null             $max_execution_time Optional override for `max_execution_time`.
	 * @param string|null          $memory_limit_raw   Optional override for `memory_limit`.
	 *
	 * @return void
	 */
	private function attach_limits_and_timing(
		array &$metadata,
		float $now_ts,
		?int $max_execution_time,
		?string $memory_limit_raw
	): void {
		try {
			$limit_raw   = $memory_limit_raw ?? (string) ini_get( 'memory_limit' );
			$limit_bytes = self::parse_bytes( $limit_raw );
			if ( $limit_bytes > 0 ) {
				$metadata['memory_limit_mb'] = round( $limit_bytes / 1048576, 1 );
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}

		try {
			$exec_limit = $max_execution_time ?? (int) ini_get( 'max_execution_time' );
			if ( $exec_limit >= 0 ) {
				$metadata['max_execution_time'] = $exec_limit;
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}

		try {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- REQUEST_TIME_FLOAT is numeric runtime timing.
			if ( isset( $_SERVER['REQUEST_TIME_FLOAT'] ) && is_numeric( $_SERVER['REQUEST_TIME_FLOAT'] ) ) {
				$elapsed_ms = (int) round( ( $now_ts - (float) $_SERVER['REQUEST_TIME_FLOAT'] ) * 1000.0 );
				if ( $elapsed_ms >= 0 ) {
					$metadata['elapsed_ms'] = $elapsed_ms;
				}
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Extracts the active WordPress hook stack and cron hook from `$GLOBALS['wp_current_filter']`.
	 *
	 * @param array<string, mixed> $metadata Metadata map modified in place.
	 * @param string               $context  Resolved request context.
	 *
	 * @return void
	 */
	private function attach_hooks( array &$metadata, string $context ): void {
		try {
			$raw_filters = $GLOBALS['wp_current_filter'] ?? null;
			if ( ! is_array( $raw_filters ) || [] === $raw_filters ) {
				return;
			}

			$hooks = [];
			foreach ( $raw_filters as $hook ) {
				if ( ! is_string( $hook ) ) {
					continue;
				}
				$clean = (string) preg_replace( '/[^\x20-\x7E]/', '', trim( $hook ) );
				if ( '' === $clean || in_array( $clean, self::IGNORED_HOOKS, true ) ) {
					continue;
				}
				$hooks[] = substr( $clean, 0, 120 );
			}

			if ( [] === $hooks ) {
				return;
			}

			$tail                     = array_slice( $hooks, -self::MAX_ACTIVE_HOOKS );
			$metadata['active_hooks'] = mb_substr( implode( ' → ', $tail ), 0, 500 );

			if ( 'cron' === $context ) {
				foreach ( $hooks as $hook ) {
					if ( ! in_array( $hook, self::BOOTSTRAP_HOOKS, true ) ) {
						$metadata['cron_hook'] = $hook;
						break;
					}
				}
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Adds allowlisted AJAX, wp-admin, or REST target identifiers without exposing raw query strings.
	 *
	 * @param array<string, mixed> $metadata Metadata map modified in place.
	 * @param string               $context  Resolved request context.
	 * @param string               $path     Sanitized request URI path.
	 *
	 * @return void
	 */
	private function attach_target_identity( array &$metadata, string $context, string $path ): void {
		try {
			if ( 'ajax' === $context ) {
				$action = self::sanitize_identifier( self::read_post_or_get_string( 'action' ), 120 );
				if ( '' !== $action ) {
					$metadata['ajax_action'] = $action;
				}

				return;
			}

			if ( 'admin' === $context ) {
				$pagenow = isset( $GLOBALS['pagenow'] ) && is_string( $GLOBALS['pagenow'] ) ? $GLOBALS['pagenow'] : '';
				$page_id = self::sanitize_identifier( '' !== $pagenow ? basename( $pagenow ) : '', 100 );
				$subpage = self::sanitize_identifier( self::read_get_string( 'page' ), 100 );
				$ptype   = self::sanitize_identifier( self::read_get_string( 'post_type' ), 100 );

				$params = [];
				if ( '' !== $subpage ) {
					$params[] = 'page=' . $subpage;
				}
				if ( '' !== $ptype ) {
					$params[] = 'post_type=' . $ptype;
				}

				if ( '' !== $page_id ) {
					$admin_page             = '' !== implode( '&', $params )
						? $page_id . '?' . implode( '&', $params )
						: $page_id;
					$metadata['admin_page'] = substr( $admin_page, 0, 200 );
				}

				return;
			}

			if ( 'rest' === $context ) {
				$route = self::resolve_rest_route( $path );
				if ( '' !== $route ) {
					$metadata['route'] = substr( $route, 0, 300 );
				}
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Snapshots in-memory `$wpdb` query count, parameterized `last_query`, and (when
	 * `SAVEQUERIES` is already active) top 3 slowest SQL shapes. Never runs a query.
	 *
	 * @param array<string, mixed> $metadata    Metadata map modified in place.
	 * @param bool|null            $savequeries Optional override for `SAVEQUERIES`.
	 *
	 * @return void
	 */
	private function attach_database_snapshot( array &$metadata, ?bool $savequeries ): void {
		try {
			$wpdb = $GLOBALS['wpdb'] ?? null;

			$num_queries = 0;
			if ( function_exists( 'get_num_queries' ) ) {
				$num_queries = (int) get_num_queries();
			} elseif ( is_object( $wpdb ) && isset( $wpdb->num_queries ) && is_numeric( $wpdb->num_queries ) ) {
				$num_queries = (int) $wpdb->num_queries;
			}

			if ( $num_queries > 0 ) {
				$metadata['db_queries'] = $num_queries;
			}

			if ( is_object( $wpdb ) && isset( $wpdb->last_query ) && is_string( $wpdb->last_query ) && '' !== trim( $wpdb->last_query ) ) {
				$metadata['last_query'] = self::parameterize_sql( $wpdb->last_query, 500 );
			}

			$has_savequeries = $savequeries ?? ( defined( 'SAVEQUERIES' ) && SAVEQUERIES );
			if ( $has_savequeries && is_object( $wpdb ) && isset( $wpdb->queries ) && is_array( $wpdb->queries ) && [] !== $wpdb->queries ) {
				$top = self::extract_top_slow_queries( $wpdb->queries );
				if ( [] !== $top ) {
					$metadata['top_slow_queries'] = $top;
				}
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Adds outbound HTTP call count, total elapsed ms, slowest completed call, and
	 * oldest in-flight call (if PHP timed out while waiting for an external response).
	 *
	 * @param array<string, mixed> $metadata Metadata map modified in place.
	 * @param float                $now_ts   Current microtime timestamp.
	 *
	 * @return void
	 */
	private function attach_http_snapshot( array &$metadata, float $now_ts ): void {
		try {
			$in_flight_count = count( $this->in_flight );
			$total_calls     = $this->http_call_count + $in_flight_count;
			if ( $total_calls <= 0 ) {
				return;
			}

			$in_flight_ms = 0.0;
			$oldest       = null;
			foreach ( $this->in_flight as $entry ) {
				$in_flight_ms += max( 0.0, ( $now_ts - $entry['started_at'] ) * 1000.0 );
				if ( null === $oldest || $entry['started_at'] < $oldest['started_at'] ) {
					$oldest = $entry;
				}
			}

			$metadata['http_calls_count'] = $total_calls;
			$metadata['http_total_ms']    = (int) round( $this->http_total_ms + $in_flight_ms );

			if ( null !== $oldest ) {
				$elapsed_ms                 = (int) round( max( 0.0, ( $now_ts - $oldest['started_at'] ) * 1000.0 ) );
				$metadata['http_in_flight'] = substr( sprintf( '%s (%dms)', $oldest['target'], $elapsed_ms ), 0, 250 );
			}

			if ( null !== $this->slowest_http && $this->slowest_http['duration_ms'] >= self::SLOW_HTTP_THRESHOLD_MS ) {
				$metadata['http_slowest'] = substr( sprintf( '%s (%dms)', $this->slowest_http['target'], $this->slowest_http['duration_ms'] ), 0, 250 );
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Extracts the top 3 slowest parameterized SQL entries from `$wpdb->queries`.
	 *
	 * @param array<int|string, mixed> $queries Raw `$wpdb->queries` entries.
	 *
	 * @return string[]
	 */
	private static function extract_top_slow_queries( array $queries ): array {
		$items = [];
		foreach ( $queries as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry[0], $entry[1] ) || ! is_string( $entry[0] ) || ! is_numeric( $entry[1] ) ) {
				continue;
			}
			$items[] = [
				'sql' => self::parameterize_sql( $entry[0], 220 ),
				'ms'  => max( 0.0, (float) $entry[1] * 1000.0 ),
			];
		}

		if ( [] === $items ) {
			return [];
		}

		usort( $items, static fn ( array $a, array $b ): int => $b['ms'] <=> $a['ms'] );

		$result = [];
		foreach ( array_slice( $items, 0, 3 ) as $item ) {
			$result[] = substr( sprintf( '%.1fms: %s', $item['ms'], $item['sql'] ), 0, 250 );
		}

		return $result;
	}

	/**
	 * Collapses whitespace, strips quoted string and numeric literals, and masks credentials.
	 *
	 * @param string $sql        Raw SQL query string.
	 * @param int    $max_length Maximum returned byte length.
	 *
	 * @return string
	 */
	public static function parameterize_sql( string $sql, int $max_length = 500 ): string {
		$collapsed = (string) preg_replace( '/\s+/', ' ', trim( $sql ) );
		$no_single = (string) preg_replace( "/'(?:[^'\\\\]|\\\\.)*'/", '?', $collapsed );
		$no_double = (string) preg_replace( '/"(?:[^"\\\\]|\\\\.)*"/', '?', $no_single );
		$no_num    = (string) preg_replace( '/\b\d+\b/', '?', $no_double );

		return substr( Redactor::mask_credentials( $no_num ), 0, $max_length );
	}

	/**
	 * Formats an outbound HTTP target as `{METHOD} {host}{path}` with credentials, query, and fragment stripped.
	 *
	 * @param string $method HTTP method.
	 * @param string $url    Outbound URL.
	 *
	 * @return string
	 */
	public static function sanitize_http_target( string $method, string $url ): string {
		$norm_method = (string) preg_replace( '/[^A-Z]/', '', strtoupper( $method ) );
		if ( '' === $norm_method ) {
			$norm_method = 'GET';
		}

		$parts = self::parse_url_parts( $url );
		$host  = isset( $parts['host'] ) && is_string( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		$path  = isset( $parts['path'] ) && is_string( $parts['path'] ) ? $parts['path'] : '/';
		if ( '' === $path ) {
			$path = '/';
		}

		$target = '' !== $host ? $host . $path : $path;

		return substr( Redactor::mask_credentials( $norm_method . ' ' . $target ), 0, 200 );
	}

	/**
	 * Checks whether an outbound URL shares the excluded Action Logger API origin.
	 *
	 * @param string $url Outbound URL.
	 *
	 * @return bool
	 */
	private function is_excluded_url( string $url ): bool {
		if ( null === $this->excluded_origin ) {
			return false;
		}

		$origin = self::extract_origin( $url );

		return null !== $origin && $origin === $this->excluded_origin;
	}

	/**
	 * Extracts a lowercased `scheme://host[:port]` origin from a URL, or null when invalid.
	 *
	 * @param string $url Raw URL.
	 *
	 * @return string|null
	 */
	private static function extract_origin( string $url ): ?string {
		$trimmed = trim( $url );
		if ( '' === $trimmed ) {
			return null;
		}

		$parts  = self::parse_url_parts( $trimmed );
		$scheme = isset( $parts['scheme'] ) && is_string( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : '';
		$host   = isset( $parts['host'] ) && is_string( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		if ( '' === $scheme || '' === $host ) {
			return null;
		}

		$port = isset( $parts['port'] ) && is_int( $parts['port'] ) ? ':' . $parts['port'] : '';

		return $scheme . '://' . $host . $port;
	}

	/**
	 * Parses URL components using `wp_parse_url()` when available, falling back to `parse_url()` pre-boot.
	 *
	 * @param string $url URL to parse.
	 *
	 * @return array<string, int|string>
	 */
	private static function parse_url_parts( string $url ): array {
		if ( function_exists( 'wp_parse_url' ) ) {
			$parts = wp_parse_url( $url );

			return is_array( $parts ) ? $parts : [];
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- fallback before wp-includes formatting helpers load.
		$parts = parse_url( $url );

		return is_array( $parts ) ? $parts : [];
	}

	/**
	 * Parses a PHP shorthand memory value (`128M`, `1G`, `512K`, `-1`) into bytes.
	 * Returns `0` for unlimited (`-1` or `<= 0`).
	 *
	 * @param string $value Raw INI memory value.
	 *
	 * @return int
	 */
	public static function parse_bytes( string $value ): int {
		$trimmed = trim( $value );
		if ( '' === $trimmed || '-1' === $trimmed ) {
			return 0;
		}

		if ( 1 !== preg_match( '/^(\d+)\s*([kmg]?)/i', $trimmed, $matches ) ) {
			return 0;
		}

		$bytes = (int) $matches[1];
		if ( $bytes <= 0 ) {
			return 0;
		}

		$unit = strtolower( $matches[2] );

		return match ( $unit ) {
			'g'     => $bytes * 1024 * 1024 * 1024,
			'm'     => $bytes * 1024 * 1024,
			'k'     => $bytes * 1024,
			default => $bytes,
		};
	}

	/**
	 * Resolves the REST route without query arguments from `$GLOBALS['wp']`, `$_GET['rest_route']`, or URI path.
	 *
	 * @param string $path Sanitized request URI path.
	 *
	 * @return string
	 */
	private static function resolve_rest_route( string $path ): string {
		$route = '';
		$wp    = $GLOBALS['wp'] ?? null;
		if ( is_object( $wp ) && isset( $wp->query_vars ) && is_array( $wp->query_vars ) && isset( $wp->query_vars['rest_route'] ) && is_string( $wp->query_vars['rest_route'] ) ) {
			$route = $wp->query_vars['rest_route'];
		} else {
			$from_get = self::read_get_string( 'rest_route' );
			if ( '' !== $from_get ) {
				$route = $from_get;
			} elseif ( 1 === preg_match( '#/wp-json(/.*)?$#i', $path, $matches ) ) {
				$route = $matches[1] ?? '/';
			}
		}

		$route = explode( '?', $route, 2 )[0];
		$route = explode( '#', $route, 2 )[0];
		$route = (string) preg_replace( '/[^\x20-\x7E]/', '', trim( $route ) );

		return Redactor::mask_credentials( $route );
	}

	/**
	 * Reads a string parameter from `$_POST` first, falling back to `$_GET` (never `$_REQUEST` cookies).
	 *
	 * @param string $key Parameter name.
	 *
	 * @return string
	 */
	private static function read_post_or_get_string( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only fatal context inspection; callers apply strict allowlist sanitization.
		if ( isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Unslashed and allowlist-sanitized by caller.
			$raw = $_POST[ $key ];

			return function_exists( 'wp_unslash' ) ? wp_unslash( $raw ) : $raw;
		}

		return self::read_get_string( $key );
	}

	/**
	 * Reads a string parameter from `$_GET`.
	 *
	 * @param string $key Parameter name.
	 *
	 * @return string
	 */
	private static function read_get_string( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only fatal context inspection; callers apply strict allowlist sanitization.
		if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Unslashed and allowlist-sanitized by caller.
			$raw = $_GET[ $key ];

			return function_exists( 'wp_unslash' ) ? wp_unslash( $raw ) : $raw;
		}

		return '';
	}

	/**
	 * Restricts an identifier (AJAX action, admin page, post type) to safe characters.
	 *
	 * @param string $value      Raw value.
	 * @param int    $max_length Maximum returned length.
	 *
	 * @return string
	 */
	private static function sanitize_identifier( string $value, int $max_length ): string {
		$clean = (string) preg_replace( '/[^a-zA-Z0-9_\-:.]/', '', $value );

		return substr( $clean, 0, $max_length );
	}

	/**
	 * Returns the current request URI path with query string, fragment, and scheme/host stripped.
	 *
	 * @return string
	 */
	private static function sanitize_request_path(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized immediately below.
		$raw_uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '/';
		if ( function_exists( 'wp_unslash' ) ) {
			$raw_uri = wp_unslash( $raw_uri );
		}
		$path = explode( '?', $raw_uri, 2 )[0];
		$path = explode( '#', $path, 2 )[0];
		$path = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://[^/]*#i', '', $path );
		if ( '' === $path ) {
			$path = '/';
		}

		return substr( $path, 0, 500 );
	}

	/**
	 * Returns the normalized uppercase HTTP request method.
	 *
	 * @return string
	 */
	private static function sanitize_request_method(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Normalized with strtoupper/preg_replace.
		$raw_method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : 'GET';
		$method     = (string) preg_replace( '/[^A-Z]/', '', $raw_method );
		if ( '' === $method ) {
			$method = 'GET';
		}

		return substr( $method, 0, 16 );
	}

	/**
	 * Resolves the execution context (`cron`, `cli`, `ajax`, `rest`, `admin`, or `front`).
	 *
	 * @return string
	 */
	private static function request_context(): string {
		if ( self::call_flag( 'wp_doing_cron' ) ) {
			return 'cron';
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'cli';
		}
		if ( self::call_flag( 'wp_doing_ajax' ) ) {
			return 'ajax';
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'rest';
		}
		if ( self::call_flag( 'is_admin' ) ) {
			return 'admin';
		}

		return 'front';
	}

	/**
	 * Safely evaluates a WordPress boolean context helper without throwing during early crashes.
	 *
	 * @param string $fn Function name (`wp_doing_cron`, `wp_doing_ajax`, `is_admin`).
	 *
	 * @return bool
	 */
	private static function call_flag( string $fn ): bool {
		if ( ! function_exists( $fn ) ) {
			return false;
		}

		try {
			return (bool) $fn();
		} catch ( Throwable $e ) {
			unset( $e );

			return false;
		}
	}
}
