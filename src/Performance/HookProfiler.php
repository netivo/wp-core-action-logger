<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Performance;

use Closure;
use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\Payload\SqlNormalizer;
use Netivo\Module\ActionLogger\Transport\Client;
use Netivo\Module\ActionLogger\Transport\DeliveryResult;
use Netivo\Module\ActionLogger\Transport\PendingReportBuffer;
use ReflectionFunction;
use ReflectionMethod;
use Throwable;
use WP_Error;
use WP_Hook;
use wpdb;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class HookProfiler
 *
 * On-demand, remotely triggered loopback hook profiler. Zero overhead on normal
 * requests: only activates when a single-use SHA-256-verified token header is
 * present on a local loopback request triggered by WP-Cron after claiming a job
 * from `GET /api/v1/ingest/hook-profile`.
 */
class HookProfiler {

	/**
	 * WP-Cron hook polling and executing a claimed hook profile request.
	 */
	public const HOOK = 'nt_action_logger_hook_profile';

	/**
	 * Action fired by Transport\Client when the API advertises a pending profile request.
	 */
	public const REQUESTED_SIGNAL_HOOK = 'netivo_action_logger_hook_profile_requested';

	/**
	 * Transient holding the single-use hashed loopback authorization token.
	 */
	public const TOKEN_TRANSIENT = 'nt_action_logger_hp_token';

	/**
	 * Transient prefix storing the loopback request's captured result for the cron runner.
	 */
	public const RESULT_TRANSIENT_PREFIX = 'nt_action_logger_hp_result_';

	/**
	 * HTTP header authorizing a single loopback profiling request.
	 */
	public const HEADER_NAME = 'X-Netivo-Hook-Profile';

	/**
	 * Maximum top hooks reported by cumulative elapsed time.
	 */
	public const MAX_TOP_HOOKS = 25;

	/**
	 * Maximum plugin/theme source buckets reported.
	 */
	public const MAX_BY_PLUGIN = 20;

	/**
	 * Maximum slow SQL queries captured during the loopback request.
	 */
	public const MAX_SLOW_QUERIES = 10;

	/**
	 * Maximum callbacks inspected per top hook.
	 */
	public const MAX_CALLBACKS_PER_HOOK = 10;

	/**
	 * Client package identifier reported to the API.
	 */
	private const CLIENT_PACKAGE = 'wp-module';

	/**
	 * Whether loopback profiling is active for this request.
	 *
	 * @var bool
	 */
	private bool $active = false;

	/**
	 * Active profile request UUID when running inside a loopback request.
	 *
	 * @var string
	 */
	private string $request_id = '';

	/**
	 * Whether safe SELECT EXPLAIN plans should be attached during finalization.
	 *
	 * @var bool
	 */
	private bool $include_explain = false;

	/**
	 * Monotonic start time (ms) of the loopback request.
	 *
	 * @var float
	 */
	private float $started_at_ms = 0.0;

	/**
	 * Previous hook tag currently being timed.
	 *
	 * @var string|null
	 */
	private ?string $prev_hook = null;

	/**
	 * Monotonic timestamp (ms) when the previous hook started.
	 *
	 * @var float
	 */
	private float $prev_at_ms = 0.0;

	/**
	 * Total non-`all` hooks observed during the loopback request.
	 *
	 * @var int
	 */
	private int $total_hooks_fired = 0;

	/**
	 * Per-hook timing aggregates.
	 *
	 * @var array<string, array{calls: int, total_ms: float, max_ms: float}>
	 */
	private array $timings = [];

	/**
	 * Outbound HTTP call observer active only during loopback profiling.
	 *
	 * @var ExternalCallCollector|null
	 */
	private ?ExternalCallCollector $external_calls = null;

	/**
	 * Whether cron/signal hooks have been registered.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * HookProfiler constructor.
	 *
	 * @param Config|null $config Module configuration.
	 * @param Client|null $client Ingestion API client.
	 */
	public function __construct(
		private ?Config $config = null,
		private ?Client $client = null
	) {
	}

	/**
	 * Attaches config/client, arms loopback mode when a valid single-use header is present,
	 * and registers cron/header-signal handlers.
	 *
	 * @param Config $config Module configuration.
	 * @param Client $client Ingestion API client.
	 *
	 * @return void
	 */
	public function attach( Config $config, Client $client ): void {
		$this->config = $config;
		$this->client = $client;

		$this->maybe_arm_loopback();

		if ( ! $this->registered ) {
			$this->registered = true;
			add_action( self::HOOK, [ $this, 'run_poll_action' ] );
			add_action( self::REQUESTED_SIGNAL_HOOK, [ $this, 'schedule_immediate' ] );
		}
	}

	/**
	 * WP-Cron action callback wrapper (void return for WordPress hooks).
	 *
	 * @return void
	 */
	public function run_poll_action(): void {
		$this->run_poll();
	}

	/**
	 * Shutdown action callback wrapper (void return for WordPress hooks).
	 *
	 * @return void
	 */
	public function finalize_loopback_action(): void {
		$this->finalize_loopback();
	}

	/**
	 * Removes any scheduled hook-profile poll event.
	 *
	 * @return void
	 */
	public function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Schedules an immediate one-shot cron poll when the API flags a pending profile request.
	 *
	 * @return void
	 */
	public function schedule_immediate(): void {
		try {
			$next = wp_next_scheduled( self::HOOK );
			if ( false === $next || $next > time() + 15 ) {
				wp_schedule_single_event( time(), self::HOOK );
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Arms loopback profiling only when the single-use `X-Netivo-Hook-Profile` token matches.
	 *
	 * @param string|null $header_override Optional header value for unit tests.
	 * @param float|null  $now_ms          Optional monotonic clock override (ms) for tests.
	 *
	 * @return bool True when loopback profiling was armed for this request.
	 */
	public function maybe_arm_loopback( ?string $header_override = null, ?float $now_ms = null ): bool {
		if ( $this->active ) {
			return true;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated with hash_equals() against stored SHA-256 digest.
		$token = $header_override ?? ( isset( $_SERVER['HTTP_X_NETIVO_HOOK_PROFILE'] ) && is_string( $_SERVER['HTTP_X_NETIVO_HOOK_PROFILE'] ) ? trim( $_SERVER['HTTP_X_NETIVO_HOOK_PROFILE'] ) : '' );
		if ( '' === $token ) {
			return false;
		}

		$stored = get_transient( self::TOKEN_TRANSIENT );
		delete_transient( self::TOKEN_TRANSIENT );

		if ( ! is_array( $stored ) || ! isset( $stored['token_hash'], $stored['request_id'] ) ) {
			return false;
		}
		if ( ! is_string( $stored['token_hash'] ) || ! is_string( $stored['request_id'] ) || '' === $stored['request_id'] ) {
			return false;
		}
		if ( ! hash_equals( $stored['token_hash'], hash( 'sha256', $token ) ) ) {
			return false;
		}

		$now                   = $now_ms ?? self::monotonic_ms();
		$this->active          = true;
		$this->request_id      = $stored['request_id'];
		$this->include_explain = ! empty( $stored['include_explain'] );
		$this->started_at_ms   = $now;
		$this->prev_at_ms      = $now;

		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true );
		}

		$this->external_calls = new ExternalCallCollector( $this->config ? $this->config->endpoint() : '' );
		$this->external_calls->register();

		add_action( 'all', [ $this, 'on_all_hook' ], 1 );
		add_action( 'shutdown', [ $this, 'finalize_loopback_action' ], 998 );

		return true;
	}

	/**
	 * Lightweight `all` hook transition timer.
	 *
	 * @param string     $tag    WordPress hook tag being fired.
	 * @param float|null $now_ms Optional monotonic clock override (ms) for tests.
	 *
	 * @return void
	 */
	public function on_all_hook( string $tag, ?float $now_ms = null ): void {
		if ( ! $this->active || 'all' === $tag || '' === $tag ) {
			return;
		}

		$now = $now_ms ?? self::monotonic_ms();
		$this->flush_interval( $now );

		++$this->total_hooks_fired;
		$this->prev_hook  = $tag;
		$this->prev_at_ms = $now;
	}

	/**
	 * Finalizes loopback measurements on `shutdown` and stores them in a short-lived transient.
	 *
	 * @param float|null $now_ms Optional monotonic clock override (ms) for tests.
	 *
	 * @return array<string, mixed>|null Captured report payload, or null when inactive.
	 */
	public function finalize_loopback( ?float $now_ms = null ): ?array {
		if ( ! $this->active ) {
			return null;
		}

		$this->active = false;
		$now          = $now_ms ?? self::monotonic_ms();
		$this->flush_interval( $now );

		$elapsed_ms = max( 0, (int) round( $now - $this->started_at_ms ) );
		$top_hooks  = $this->build_top_hooks();
		$by_plugin  = $this->build_by_plugin( $top_hooks );

		$status_raw  = http_response_code();
		$status_code = is_int( $status_raw ) && $status_raw >= 100 && $status_raw <= 599 ? $status_raw : null;

		$payload = [
			'request_id'        => $this->request_id,
			'success'           => true,
			'client_package'    => self::CLIENT_PACKAGE,
			'elapsed_ms'        => $elapsed_ms,
			'memory_peak_mb'    => round( memory_get_peak_usage( true ) / 1048576, 2 ),
			'db_queries'        => function_exists( 'get_num_queries' ) ? (int) get_num_queries() : null,
			'http_status_code'  => $status_code,
			'total_hooks_fired' => $this->total_hooks_fired,
			'top_hooks'         => $top_hooks,
			'by_plugin'         => $by_plugin,
			'slow_queries'      => $this->collect_slow_queries(),
		];

		$page_cache = PageCacheStatusNormalizer::from_headers();
		if ( null !== $page_cache ) {
			$payload['page_cache_status']  = $page_cache['status'];
			$payload['page_cache_backend'] = $page_cache['backend'];
		}

		$external_http = $this->external_calls?->summary();
		if ( null !== $external_http ) {
			$payload['external_http'] = $external_http;
		}

		set_transient( self::RESULT_TRANSIENT_PREFIX . $this->request_id, $payload, 120 );

		return $payload;
	}

	/**
	 * Claims a pending hook profile request from the API, executes a local loopback GET,
	 * and reports the result back. Never throws.
	 *
	 * @return bool True when a job was claimed and reported.
	 */
	public function run_poll(): bool {
		if ( null === $this->client ) {
			return false;
		}

		try {
			$claim = $this->client->claim_hook_profile();
			if ( 200 !== $claim['status'] || ! is_array( $claim['body'] ) ) {
				return false;
			}
			if ( empty( $claim['body']['profile_requested'] ) ) {
				return false;
			}

			$request_id      = isset( $claim['body']['request_id'] ) && is_string( $claim['body']['request_id'] ) ? $claim['body']['request_id'] : '';
			$raw_path        = isset( $claim['body']['target_path'] ) && is_string( $claim['body']['target_path'] ) ? $claim['body']['target_path'] : '/';
			$include_explain = ! empty( $claim['body']['include_explain'] );

			if ( '' === $request_id ) {
				return false;
			}

			$target_path = self::sanitize_target_path( $raw_path );
			$token       = bin2hex( random_bytes( 16 ) );

			set_transient(
				self::TOKEN_TRANSIENT,
				[
					'token_hash'      => hash( 'sha256', $token ),
					'request_id'      => $request_id,
					'include_explain' => $include_explain,
				],
				60
			);

			$url = home_url( $target_path );
			/** @var mixed $ssl_verify_raw */
			$ssl_verify_raw = function_exists( 'apply_filters' ) ? apply_filters( 'https_local_ssl_verify', false ) : false;
			$ssl_verify     = (bool) $ssl_verify_raw;

			// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_remote_get_wp_remote_get -- On-demand local loopback profiling triggered by an authenticated dashboard request.
			$response = wp_remote_get(
				$url,
				[
					// phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout.timeout_timeout -- On-demand local loopback profiling run inside WP-Cron.
					'timeout'     => 15,
					'redirection' => 2,
					'sslverify'   => $ssl_verify,
					'headers'     => [
						self::HEADER_NAME => $token,
						'Cache-Control'   => 'no-cache',
					],
				]
			);

			delete_transient( self::TOKEN_TRANSIENT );

			$result_key = self::RESULT_TRANSIENT_PREFIX . $request_id;
			$result     = get_transient( $result_key );
			delete_transient( $result_key );

			if ( $response instanceof WP_Error ) {
				$this->send_or_buffer_report(
					[
						'request_id'     => $request_id,
						'success'        => false,
						'client_package' => self::CLIENT_PACKAGE,
						'error'          => substr( 'Loopback request failed: ' . $response->get_error_message(), 0, 1000 ),
					]
				);

				return true;
			}

			$http_code = (int) wp_remote_retrieve_response_code( $response );
			if ( ! is_array( $result ) ) {
				$this->send_or_buffer_report(
					[
						'request_id'       => $request_id,
						'success'          => false,
						'client_package'   => self::CLIENT_PACKAGE,
						'http_status_code' => $http_code >= 100 && $http_code <= 599 ? $http_code : null,
						'error'            => 'Loopback response did not produce a hook profile (page may have been served from full-page cache).',
					]
				);

				return true;
			}

			if ( ! isset( $result['http_status_code'] ) && $http_code >= 100 && $http_code <= 599 ) {
				$result['http_status_code'] = $http_code;
			}

			$this->send_or_buffer_report( $result );

			return true;
		} catch ( Throwable $e ) {
			unset( $e );

			return false;
		}
	}

	/**
	 * Sends a hook profile report or buffers it when delivery transiently fails.
	 *
	 * @param array<string, mixed> $payload Report payload.
	 *
	 * @return void
	 */
	private function send_or_buffer_report( array $payload ): void {
		$delivery = $this->client->report_hook_profile( $payload );
		if ( ! self::is_terminal_delivery( $delivery ) ) {
			( new PendingReportBuffer( 'nt_action_logger_pending_hook_profiles', 50 ) )->push( $payload );
		}
	}

	/**
	 * Flushes buffered hook-profile reports from cron. Never throws.
	 *
	 * @param Client $client API client.
	 *
	 * @return int Number of reports cleared.
	 */
	public static function flush_pending( Client $client ): int {
		return ( new PendingReportBuffer( 'nt_action_logger_pending_hook_profiles', 50 ) )->flush(
			static function ( array $payload ) use ( $client ): bool {
				$delivery = $client->report_hook_profile( $payload );

				return self::is_terminal_delivery( $delivery );
			}
		);
	}

	/**
	 * True when a hook-profile report response requires no further retries (2xx or permanent 4xx).
	 *
	 * @param DeliveryResult $delivery Delivery outcome.
	 *
	 * @return bool
	 */
	private static function is_terminal_delivery( DeliveryResult $delivery ): bool {
		$code = $delivery->code();
		if ( null !== $code && $code >= 400 && $code < 500 && ! in_array( $code, [ 401, 403, 408, 429 ], true ) ) {
			return true;
		}

		return $delivery->is_delivered() || DeliveryResult::REJECTED === $delivery->status();
	}

	/**
	 * Sanitizes a dashboard-supplied loopback path so it can never redirect off-site.
	 *
	 * @param string $path Raw target path.
	 *
	 * @return string Safe site-relative path starting with `/`.
	 */
	public static function sanitize_target_path( string $path ): string {
		$trimmed = trim( $path );
		if ( '' === $trimmed || ! str_starts_with( $trimmed, '/' ) || str_starts_with( $trimmed, '//' ) ) {
			return '/';
		}
		if ( str_contains( $trimmed, '://' ) || str_contains( $trimmed, '\\' ) ) {
			return '/';
		}
		// Strip ASCII control characters.
		$clean = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $trimmed );
		if ( '' === $clean || ! str_starts_with( $clean, '/' ) ) {
			return '/';
		}

		return substr( $clean, 0, 500 );
	}

	/**
	 * Credits elapsed time since the previous transition to the previous hook.
	 *
	 * @param float $now_ms Current monotonic timestamp (ms).
	 *
	 * @return void
	 */
	private function flush_interval( float $now_ms ): void {
		if ( null === $this->prev_hook ) {
			return;
		}

		$delta = max( 0.0, $now_ms - $this->prev_at_ms );
		$hook  = $this->prev_hook;

		if ( ! isset( $this->timings[ $hook ] ) ) {
			$this->timings[ $hook ] = [
				'calls'    => 0,
				'total_ms' => 0.0,
				'max_ms'   => 0.0,
			];
		}

		++$this->timings[ $hook ]['calls'];
		$this->timings[ $hook ]['total_ms'] += $delta;
		if ( $delta > $this->timings[ $hook ]['max_ms'] ) {
			$this->timings[ $hook ]['max_ms'] = $delta;
		}
	}

	/**
	 * Builds the sorted top-hooks list with reflected callback source attribution.
	 *
	 * @return array<int, array{hook: string, calls: int, total_ms: float, max_ms: float, callbacks: array<int, array{callback: string, source: string, priority: int}>}>
	 */
	private function build_top_hooks(): array {
		$rows = [];
		foreach ( $this->timings as $hook => $stats ) {
			$rows[] = [
				'hook'      => substr( $hook, 0, 200 ),
				'calls'     => $stats['calls'],
				'total_ms'  => round( $stats['total_ms'], 2 ),
				'max_ms'    => round( $stats['max_ms'], 2 ),
				'callbacks' => [],
			];
		}

		usort( $rows, static fn ( array $a, array $b ): int => $b['total_ms'] <=> $a['total_ms'] );
		$top = array_slice( $rows, 0, self::MAX_TOP_HOOKS );

		foreach ( $top as $idx => $entry ) {
			$top[ $idx ]['callbacks'] = $this->inspect_hook_callbacks( $entry['hook'] );
		}

		return $top;
	}

	/**
	 * Aggregates approximate hook time across distinct plugin/theme/core sources.
	 *
	 * @param array<int, array{hook: string, calls: int, total_ms: float, max_ms: float, callbacks: array<int, array{callback: string, source: string, priority: int}>}> $top_hooks Top hooks list.
	 *
	 * @return array<int, array{source: string, hooks_count: int, calls: int, total_ms: float}>
	 */
	private function build_by_plugin( array $top_hooks ): array {
		$buckets = [];
		foreach ( $top_hooks as $entry ) {
			$sources = [];
			foreach ( $entry['callbacks'] as $cb ) {
				$sources[ $cb['source'] ] = true;
			}
			$unique_sources = [] === $sources ? [ 'core' ] : array_keys( $sources );
			$share_ms       = $entry['total_ms'] / count( $unique_sources );

			foreach ( $unique_sources as $source ) {
				if ( ! isset( $buckets[ $source ] ) ) {
					$buckets[ $source ] = [
						'source'      => substr( $source, 0, 100 ),
						'hooks_count' => 0,
						'calls'       => 0,
						'total_ms'    => 0.0,
					];
				}
				++$buckets[ $source ]['hooks_count'];
				$buckets[ $source ]['calls']   += $entry['calls'];
				$buckets[ $source ]['total_ms'] = round( $buckets[ $source ]['total_ms'] + $share_ms, 2 );
			}
		}

		$list = array_values( $buckets );
		usort( $list, static fn ( array $a, array $b ): int => $b['total_ms'] <=> $a['total_ms'] );

		return array_slice( $list, 0, self::MAX_BY_PLUGIN );
	}

	/**
	 * Inspects callbacks attached to a hook using read-only reflection.
	 *
	 * @param string $hook Hook tag name.
	 *
	 * @return array<int, array{callback: string, source: string, priority: int}>
	 */
	private function inspect_hook_callbacks( string $hook ): array {
		if ( ! isset( $GLOBALS['wp_filter'][ $hook ] ) ) {
			return [];
		}

		$hook_obj  = $GLOBALS['wp_filter'][ $hook ];
		$callbacks = $hook_obj instanceof WP_Hook ? $hook_obj->callbacks : ( is_array( $hook_obj ) ? $hook_obj : [] );
		$out       = [];

		foreach ( $callbacks as $priority => $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}
			foreach ( $group as $item ) {
				if ( count( $out ) >= self::MAX_CALLBACKS_PER_HOOK ) {
					return $out;
				}
				if ( ! is_array( $item ) || ! isset( $item['function'] ) ) {
					continue;
				}
				$described = self::describe_callback( $item['function'] );
				$out[]     = [
					'callback' => substr( $described['name'], 0, 200 ),
					'source'   => substr( $described['source'], 0, 100 ),
					'priority' => (int) $priority,
				];
			}
		}

		return $out;
	}

	/**
	 * Extracts a readable name and plugin/theme/core source for a WordPress callback.
	 *
	 * @param mixed $callback Hook callback value.
	 *
	 * @return array{name: string, source: string}
	 */
	private static function describe_callback( mixed $callback ): array {
		$file = '';
		$name = 'callable';

		try {
			if ( is_string( $callback ) ) {
				$name = $callback;
				if ( str_contains( $callback, '::' ) ) {
					[ $class, $method ] = explode( '::', $callback, 2 );
					$ref                = new ReflectionMethod( $class, $method );
					$file               = (string) $ref->getFileName();
				} elseif ( function_exists( $callback ) ) {
					$ref  = new ReflectionFunction( $callback );
					$file = (string) $ref->getFileName();
				}
			} elseif ( $callback instanceof Closure ) {
				$ref  = new ReflectionFunction( $callback );
				$file = (string) $ref->getFileName();
				$name = 'Closure@' . basename( $file ) . ':' . $ref->getStartLine();
			} elseif ( is_array( $callback ) && 2 === count( $callback ) && is_string( $callback[1] ) ) {
				$class = is_object( $callback[0] ) ? $callback[0]::class : ( is_string( $callback[0] ) ? $callback[0] : 'object' );
				$name  = $class . '::' . $callback[1];
				if ( method_exists( $callback[0], $callback[1] ) ) {
					$ref  = new ReflectionMethod( $callback[0], $callback[1] );
					$file = (string) $ref->getFileName();
				}
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}

		return [
			'name'   => $name,
			'source' => self::source_from_path( $file ),
		];
	}

	/**
	 * Maps an absolute PHP file path to `plugin:<slug>`, `mu-plugin:<slug>`, `theme:<slug>`, or `core`.
	 *
	 * @param string $path File path.
	 *
	 * @return string
	 */
	private static function source_from_path( string $path ): string {
		if ( '' === $path ) {
			return 'core';
		}

		$normalized = str_replace( '\\', '/', $path );
		if ( preg_match( '#/wp-content/plugins/([^/]+)/#', $normalized, $m ) ) {
			return 'plugin:' . $m[1];
		}
		if ( preg_match( '#/wp-content/mu-plugins/([^/]+)#', $normalized, $m ) ) {
			return 'mu-plugin:' . $m[1];
		}
		if ( preg_match( '#/wp-content/themes/([^/]+)/#', $normalized, $m ) ) {
			return 'theme:' . $m[1];
		}

		return 'core';
	}

	/**
	 * Extracts the top slow SQL queries captured during the loopback request.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function collect_slow_queries(): array {
		if ( ! defined( 'SAVEQUERIES' ) || ! SAVEQUERIES || ! isset( $GLOBALS['wpdb'] ) || ! $GLOBALS['wpdb'] instanceof wpdb ) {
			return [];
		}

		/** @var wpdb $wpdb */
		$wpdb = $GLOBALS['wpdb'];
		if ( [] === $wpdb->queries ) {
			return [];
		}

		$raw = [];
		foreach ( $wpdb->queries as $entry ) {
			$raw[] = [
				'sql'        => (string) $entry[0],
				'elapsed_ms' => round( (float) $entry[1] * 1000, 2 ),
			];
		}

		usort( $raw, static fn ( array $a, array $b ): int => $b['elapsed_ms'] <=> $a['elapsed_ms'] );
		$top = array_slice( $raw, 0, self::MAX_SLOW_QUERIES );

		if ( $this->include_explain ) {
			return ( new SqlExplainRunner() )->attach_explains( $top, SqlExplainRunner::MAX_EXPLAINS, SqlExplainRunner::MIN_QUERY_MS, $wpdb );
		}

		$out = [];
		foreach ( $top as $item ) {
			$out[] = [
				'sql'        => SqlNormalizer::normalize( $item['sql'], 500, false, true ),
				'elapsed_ms' => $item['elapsed_ms'],
			];
		}

		return $out;
	}

	/**
	 * Returns high-resolution monotonic time in milliseconds.
	 *
	 * @return float
	 */
	private static function monotonic_ms(): float {
		return hrtime( true ) / 1_000_000.0;
	}
}
