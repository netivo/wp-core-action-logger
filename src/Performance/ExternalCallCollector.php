<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Performance;

use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class ExternalCallCollector
 *
 * Lightweight, strictly in-memory observer for outbound WordPress HTTP API calls
 * during a single request. Records only lowercased hostnames (never paths, query
 * strings, or headers), timing, blocking/error counts, preempted requests, and
 * best-effort plugin/theme attribution for slow-request summaries.
 */
final class ExternalCallCollector {

	/**
	 * Maximum concurrent in-flight outbound HTTP calls kept on the stack.
	 */
	public const MAX_STACK_DEPTH = 20;

	/**
	 * Maximum number of aggregated `by_host` buckets included in the summary.
	 */
	public const MAX_BUCKETS = 5;

	/**
	 * Lowercased `scheme://host[:port]` origin of the Action Logger API to skip.
	 *
	 * @var string|null
	 */
	private ?string $excluded_origin = null;

	/**
	 * Whether WordPress HTTP hooks have already been attached.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * Bounded stack of in-flight outbound HTTP calls.
	 *
	 * @var array<int, array{url: string, host: string, source: string, blocking: bool, started_at: float}>
	 */
	private array $stack = [];

	/**
	 * Total completed outbound HTTP calls.
	 *
	 * @var int
	 */
	private int $total_count = 0;

	/**
	 * Completed blocking outbound HTTP calls.
	 *
	 * @var int
	 */
	private int $blocking_count = 0;

	/**
	 * Requests short-circuited via `pre_http_request`.
	 *
	 * @var int
	 */
	private int $preempted_count = 0;

	/**
	 * Completed calls that returned a `WP_Error` or HTTP >= 400.
	 *
	 * @var int
	 */
	private int $error_count = 0;

	/**
	 * Cumulative elapsed time (ms) across completed calls.
	 *
	 * @var float
	 */
	private float $total_ms = 0.0;

	/**
	 * Slowest completed call.
	 *
	 * @var array{host: string, source: string, ms: float, blocking: bool, status_code: int|null}|null
	 */
	private ?array $slowest = null;

	/**
	 * Aggregated buckets keyed by `host|source`.
	 *
	 * @var array<string, array{host: string, source: string, count: int, total_ms: float, error_count: int}>
	 */
	private array $buckets = [];

	/**
	 * ExternalCallCollector constructor.
	 *
	 * @param string $excluded_endpoint Action Logger API endpoint URL to exclude from tracking.
	 */
	public function __construct( string $excluded_endpoint = '' ) {
		$this->excluded_origin = self::extract_origin( $excluded_endpoint );
	}

	/**
	 * Registers read-only `pre_http_request` and `http_api_debug` observers. Idempotent.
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

		add_filter( 'pre_http_request', [ $this, 'on_pre_http_request' ], PHP_INT_MAX, 3 );
		add_action( 'http_api_debug', [ $this, 'on_http_api_debug' ], 10, 5 );
	}

	/**
	 * Observes outbound HTTP requests right before transport; returns `$preempt` unchanged.
	 *
	 * @param mixed      $preempt     Short-circuit value from earlier filters (false to proceed).
	 * @param mixed      $parsed_args Parsed HTTP request arguments.
	 * @param string     $url         Target URL.
	 * @param float|null $now         Optional microtime override for unit tests.
	 *
	 * @return mixed The unchanged `$preempt` value.
	 */
	public function on_pre_http_request( mixed $preempt, mixed $parsed_args = [], string $url = '', ?float $now = null ): mixed {
		try {
			if ( '' === $url || $this->is_excluded_url( $url ) ) {
				return $preempt;
			}

			if ( false !== $preempt ) {
				++$this->preempted_count;

				return $preempt;
			}

			$host = self::extract_host( $url );
			if ( '' === $host ) {
				return $preempt;
			}

			$blocking = true;
			if ( is_array( $parsed_args ) && array_key_exists( 'blocking', $parsed_args ) ) {
				$blocking = (bool) $parsed_args['blocking'];
			}

			if ( count( $this->stack ) >= self::MAX_STACK_DEPTH ) {
				array_shift( $this->stack );
			}

			$this->stack[] = [
				'url'        => $url,
				'host'       => $host,
				'source'     => $this->detect_source(),
				'blocking'   => $blocking,
				'started_at' => $now ?? microtime( true ),
			];
		} catch ( Throwable $e ) {
			unset( $e );
		}

		return $preempt;
	}

	/**
	 * Completes timing for a tracked outbound HTTP call on `http_api_debug`.
	 *
	 * @param mixed      $response    Response array or `WP_Error`.
	 * @param string     $context     Context under which the hook fired.
	 * @param string     $class       HTTP transport class name.
	 * @param mixed      $parsed_args Parsed HTTP request arguments.
	 * @param string     $url         Target URL.
	 * @param float|null $now         Optional microtime override for unit tests.
	 *
	 * @return void
	 */
	public function on_http_api_debug( mixed $response, string $context = '', string $class = '', mixed $parsed_args = [], string $url = '', ?float $now = null ): void {
		unset( $context, $class, $parsed_args );

		try {
			if ( '' === $url || $this->is_excluded_url( $url ) || [] === $this->stack ) {
				return;
			}

			$match_index = null;
			for ( $i = count( $this->stack ) - 1; $i >= 0; --$i ) {
				if ( $this->stack[ $i ]['url'] === $url ) {
					$match_index = $i;
					break;
				}
			}

			if ( null === $match_index ) {
				return;
			}

			$entry = $this->stack[ $match_index ];
			array_splice( $this->stack, $match_index, 1 );

			$elapsed_ms = max( 0.0, round( ( ( $now ?? microtime( true ) ) - $entry['started_at'] ) * 1000, 2 ) );
			$is_error   = function_exists( 'is_wp_error' ) && is_wp_error( $response );
			$status     = null;

			if ( ! $is_error && function_exists( 'wp_remote_retrieve_response_code' ) ) {
				$raw_code = wp_remote_retrieve_response_code( $response );
				if ( is_int( $raw_code ) && $raw_code >= 100 && $raw_code <= 599 ) {
					$status = $raw_code;
				} elseif ( is_string( $raw_code ) && ctype_digit( $raw_code ) ) {
					$parsed = (int) $raw_code;
					if ( $parsed >= 100 && $parsed <= 599 ) {
						$status = $parsed;
					}
				}
			}

			if ( null !== $status && $status >= 400 ) {
				$is_error = true;
			}

			++$this->total_count;
			if ( $entry['blocking'] ) {
				++$this->blocking_count;
			}
			if ( $is_error ) {
				++$this->error_count;
			}
			$this->total_ms += $elapsed_ms;

			if ( null === $this->slowest || $elapsed_ms > $this->slowest['ms'] ) {
				$this->slowest = [
					'host'        => $entry['host'],
					'source'      => $entry['source'],
					'ms'          => $elapsed_ms,
					'blocking'    => $entry['blocking'],
					'status_code' => $status,
				];
			}

			$key = $entry['host'] . '|' . $entry['source'];
			if ( ! isset( $this->buckets[ $key ] ) ) {
				$this->buckets[ $key ] = [
					'host'        => $entry['host'],
					'source'      => $entry['source'],
					'count'       => 0,
					'total_ms'    => 0.0,
					'error_count' => 0,
				];
			}
			++$this->buckets[ $key ]['count'];
			$this->buckets[ $key ]['total_ms'] = round( $this->buckets[ $key ]['total_ms'] + $elapsed_ms, 2 );
			if ( $is_error ) {
				++$this->buckets[ $key ]['error_count'];
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Builds the privacy-safe outbound HTTP summary, or null when no calls were observed.
	 *
	 * @return array{
	 *     total_count: int,
	 *     blocking_count: int,
	 *     preempted_count: int,
	 *     error_count: int,
	 *     total_ms: float,
	 *     slowest: array{host: string, source: string, ms: float, blocking: bool, status_code: int|null}|null,
	 *     by_host: array<int, array{host: string, source: string, count: int, total_ms: float, error_count: int}>
	 * }|null
	 */
	public function summary(): ?array {
		if ( 0 === $this->total_count && 0 === $this->preempted_count ) {
			return null;
		}

		$by_host = array_values( $this->buckets );
		usort(
			$by_host,
			static function ( array $a, array $b ): int {
				$cmp = $b['total_ms'] <=> $a['total_ms'];
				if ( 0 !== $cmp ) {
					return $cmp;
				}

				return $b['count'] <=> $a['count'];
			}
		);

		return [
			'total_count'     => $this->total_count,
			'blocking_count'  => $this->blocking_count,
			'preempted_count' => $this->preempted_count,
			'error_count'     => $this->error_count,
			'total_ms'        => round( $this->total_ms, 2 ),
			'slowest'         => $this->slowest,
			'by_host'         => array_slice( $by_host, 0, self::MAX_BUCKETS ),
		];
	}

	/**
	 * Attributes an outbound HTTP call to the first plugin, mu-plugin, or theme frame on the stack.
	 *
	 * @return string
	 */
	private function detect_source(): string {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Bounded, arg-free stack inspection for source attribution.
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 12 );

		foreach ( $frames as $frame ) {
			if ( ! isset( $frame['file'] ) ) {
				continue;
			}
			$file = str_replace( '\\', '/', $frame['file'] );

			if ( str_contains( $file, '/wp-includes/' ) || str_contains( $file, '/ActionLogger/' ) || str_contains( $file, '/netivo-action-logger-mu/' ) ) {
				continue;
			}

			if ( preg_match( '#/wp-content/plugins/([^/]+)/#', $file, $m ) ) {
				return substr( 'plugin:' . $m[1], 0, 100 );
			}
			if ( preg_match( '#/wp-content/mu-plugins/([^/]+)#', $file, $m ) ) {
				return substr( 'mu-plugin:' . $m[1], 0, 100 );
			}
			if ( preg_match( '#/wp-content/themes/([^/]+)/#', $file, $m ) ) {
				return substr( 'theme:' . $m[1], 0, 100 );
			}
		}

		return 'core';
	}

	/**
	 * Checks whether a URL targets the excluded Action Logger API origin.
	 *
	 * @param string $url Target URL.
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
	 * Extracts the lowercased hostname from a URL without path, query, or credentials.
	 *
	 * @param string $url Raw URL.
	 *
	 * @return string
	 */
	public static function extract_host( string $url ): string {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return '';
		}

		return substr( strtolower( $host ), 0, 255 );
	}

	/**
	 * Extracts the lowercased `scheme://host[:port]` origin from a URL.
	 *
	 * @param string $url Raw URL.
	 *
	 * @return string|null
	 */
	private static function extract_origin( string $url ): ?string {
		if ( '' === $url ) {
			return null;
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return null;
		}

		$origin = strtolower( (string) $parts['scheme'] ) . '://' . strtolower( (string) $parts['host'] );
		if ( isset( $parts['port'] ) ) {
			$origin .= ':' . (int) $parts['port'];
		}

		return $origin;
	}
}
