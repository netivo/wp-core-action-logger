<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\ErrorLog;

use Netivo\Module\ActionLogger\Payload\ErrorPayload;
use Netivo\Module\ActionLogger\Payload\Redactor;
use Netivo\Module\ActionLogger\Transport\ErrorSink;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class DatabaseErrorMonitor
 *
 * Inspects `$GLOBALS['EZSQL_ERROR']` and `$wpdb->last_error` on `shutdown`
 * so database failures (deadlocks, missing tables, lost connections) are
 * captured regardless of `WP_DEBUG` or `display_errors`.
 */
final class DatabaseErrorMonitor {

	/**
	 * Transient tracking recent database error events for client-side throttling.
	 */
	public const RATE_CAP_TRANSIENT = 'nt_action_logger_db_err_cap';

	/**
	 * Maximum database error events dispatched per 5-minute window.
	 */
	public const RATE_CAP_LIMIT = 20;

	/**
	 * Rate-limit window in seconds (5 minutes).
	 */
	private const RATE_CAP_WINDOW_SECONDS = 300;

	/**
	 * Maximum unique SQL errors dispatched per PHP request.
	 */
	public const MAX_ERRORS_PER_REQUEST = 10;

	/**
	 * Whether register() has already run.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * DatabaseErrorMonitor constructor.
	 *
	 * @param ErrorSink $sink Receives captured database error events.
	 */
	public function __construct( private readonly ErrorSink $sink ) {
	}

	/**
	 * Hooks the shutdown database error inspection callback.
	 *
	 * @return void
	 */
	public function register(): void {
		if ( $this->registered ) {
			return;
		}
		$this->registered = true;

		add_action( 'shutdown', [ $this, 'inspect' ], 2 );
	}

	/**
	 * Collects unique SQL errors recorded during this request and dispatches them. Never throws.
	 *
	 * @return void
	 */
	public function inspect(): void {
		try {
			$entries = $this->collect_errors();
			if ( [] === $entries ) {
				return;
			}

			$count = 0;
			foreach ( $entries as $entry ) {
				if ( $count >= self::MAX_ERRORS_PER_REQUEST ) {
					break;
				}
				if ( ! $this->consume_rate_cap() ) {
					break;
				}

				++$count;
				$level    = self::classify_level( $entry['error'] );
				$metadata = self::request_metadata();
				if ( '' !== $entry['query'] ) {
					$metadata['query_normalized'] = self::normalize_query( $entry['query'] );
				}

				$this->sink->dispatch(
					ErrorPayload::create(
						'wpdb_error',
						$level,
						$entry['error'],
						null,
						null,
						null,
						$metadata
					)
				);
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Strips literals and collapses IN lists before sending a query snapshot to telemetry.
	 *
	 * @param string $query Raw SQL query string.
	 *
	 * @return string Normalized, credential-masked query truncated to 1000 characters.
	 */
	public static function normalize_query( string $query ): string {
		$normalized = (string) preg_replace( '/\s+/', ' ', trim( $query ) );
		$normalized = (string) preg_replace( "/'(?:[^'\\\\]|\\\\.)*'/", "'?'", $normalized );
		$normalized = (string) preg_replace( '/"(?:[^"\\\\]|\\\\.)*"/', '"?"', $normalized );
		$normalized = (string) preg_replace( '/\b\d+(?:\.\d+)?\b/', '?', $normalized );
		$normalized = (string) preg_replace( '/\bIN\s*\(\s*(?:\'?\\?\'?\s*,\s*)+\'?\\?\'?\s*\)/i', 'IN (?)', $normalized );
		$normalized = Redactor::mask_credentials( $normalized );

		return substr( $normalized, 0, 1000 );
	}

	/**
	 * Collects deduplicated database errors from `$GLOBALS['EZSQL_ERROR']` and `$GLOBALS['wpdb']`.
	 *
	 * @return array<int, array{error: string, query: string}>
	 */
	private function collect_errors(): array {
		$dedup   = [];
		$entries = [];

		$ezsql = $GLOBALS['EZSQL_ERROR'] ?? null;
		if ( is_array( $ezsql ) ) {
			foreach ( $ezsql as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$error = isset( $item['error_str'] ) && is_string( $item['error_str'] ) ? trim( $item['error_str'] ) : '';
				if ( '' === $error ) {
					continue;
				}
				$query = isset( $item['query'] ) && is_string( $item['query'] ) ? $item['query'] : '';
				$key   = md5( $error . '|' . self::normalize_query( $query ) );
				if ( ! isset( $dedup[ $key ] ) ) {
					$dedup[ $key ] = true;
					$entries[]     = [
						'error' => $error,
						'query' => $query,
					];
				}
			}
		}

		$wpdb = $GLOBALS['wpdb'] ?? null;
		if ( is_object( $wpdb ) && isset( $wpdb->last_error ) && is_string( $wpdb->last_error ) ) {
			$error = trim( $wpdb->last_error );
			if ( '' !== $error ) {
				$query = isset( $wpdb->last_query ) && is_string( $wpdb->last_query ) ? $wpdb->last_query : '';
				$key   = md5( $error . '|' . self::normalize_query( $query ) );
				if ( ! isset( $dedup[ $key ] ) ) {
					$dedup[ $key ] = true;
					$entries[]     = [
						'error' => $error,
						'query' => $query,
					];
				}
			}
		}

		return $entries;
	}

	/**
	 * Maps severe connectivity/deadlock database failures to `critical`, others to `error`.
	 *
	 * @param string $message Database error message.
	 *
	 * @return string
	 */
	private static function classify_level( string $message ): string {
		if ( 1 === preg_match( '/MySQL server has gone away|Lost connection|Deadlock found|server has gone away|Too many connections/i', $message ) ) {
			return 'critical';
		}

		return 'error';
	}

	/**
	 * Checks and increments the 5-minute client-side rate cap transient.
	 *
	 * @return bool True when dispatching is allowed.
	 */
	private function consume_rate_cap(): bool {
		if ( ! function_exists( 'get_transient' ) || ! function_exists( 'set_transient' ) ) {
			return true;
		}

		try {
			$recent = (int) get_transient( self::RATE_CAP_TRANSIENT );
			if ( $recent >= self::RATE_CAP_LIMIT ) {
				return false;
			}
			set_transient( self::RATE_CAP_TRANSIENT, $recent + 1, self::RATE_CAP_WINDOW_SECONDS );
		} catch ( Throwable $e ) {
			unset( $e );
		}

		return true;
	}

	/**
	 * Collects safe request context metadata without query arguments.
	 *
	 * @return array<string, mixed>
	 */
	private static function request_metadata(): array {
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

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Normalized below.
		$raw_method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : 'GET';
		$method     = (string) preg_replace( '/[^A-Z]/', '', $raw_method );
		if ( '' === $method ) {
			$method = 'GET';
		}

		return [
			'request_uri'     => substr( $path, 0, 500 ),
			'request_method'  => substr( $method, 0, 16 ),
			'request_context' => self::request_context(),
		];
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
	 * Safely evaluates a WordPress boolean helper without throwing in test or early-shutdown states.
	 *
	 * @param string $fn WordPress helper name.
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
