<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Performance;

use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\Payload\ErrorPayload;
use Netivo\Module\ActionLogger\Transport\ErrorSink;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class ResourcePressureMonitor
 *
 * Inspects PHP peak memory consumption (`memory_get_peak_usage(true)`) and
 * `max_input_vars` saturation on `shutdown` so impending OOM crashes or silent
 * form-field truncation are reported before a hard failure occurs.
 */
final class ResourcePressureMonitor {

	/**
	 * Transient tracking recent resource-pressure events for client-side throttling.
	 */
	public const RATE_CAP_TRANSIENT = 'nt_action_logger_res_cap';

	/**
	 * Maximum resource-pressure events dispatched per 5-minute window.
	 */
	public const RATE_CAP_LIMIT = 10;

	/**
	 * Rate-limit window in seconds (5 minutes).
	 */
	private const RATE_CAP_WINDOW_SECONDS = 300;

	/**
	 * Peak memory percentage threshold that escalates severity from warning to error.
	 */
	public const MEMORY_ERROR_PERCENT = 95;

	/**
	 * Percentage of `max_input_vars` at which form-field truncation risk is logged.
	 */
	public const INPUT_VARS_WARN_PERCENT = 95;

	/**
	 * Percentage of `max_input_vars` at which active truncation escalates severity to error.
	 */
	public const INPUT_VARS_ERROR_PERCENT = 100;

	/**
	 * Whether register() has already run.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * ResourcePressureMonitor constructor.
	 *
	 * @param Config    $config Module configuration.
	 * @param ErrorSink $sink   Receives captured resource-pressure error events.
	 */
	public function __construct(
		private readonly Config $config,
		private readonly ErrorSink $sink
	) {
	}

	/**
	 * Registers the shutdown check.
	 *
	 * @return void
	 */
	public function register(): void {
		if ( $this->registered ) {
			return;
		}
		$this->registered = true;

		add_action( 'shutdown', [ $this, 'run' ], 2, 0 );
	}

	/**
	 * Shutdown callback; never throws.
	 *
	 * Uses a zero-argument signature so WordPress's `do_action( 'shutdown' )`
	 * empty-string placeholder argument cannot trigger a PHP TypeError on `inspect()`.
	 *
	 * @return void
	 */
	public function run(): void {
		$this->inspect();
	}

	/**
	 * Inspects memory usage and POST input-variable counts. Optional parameters allow
	 * deterministic unit testing without mutating PHP INI or superglobals. Never throws.
	 *
	 * @param int|null                      $memory_peak_bytes Override for `memory_get_peak_usage(true)`.
	 * @param string|null                   $memory_limit_raw  Override for `ini_get('memory_limit')`.
	 * @param int|null                      $max_input_vars    Override for `ini_get('max_input_vars')`.
	 * @param array<string|int, mixed>|null $post_data         Override for `$_POST`.
	 *
	 * @return void
	 */
	public function inspect(
		?int $memory_peak_bytes = null,
		?string $memory_limit_raw = null,
		?int $max_input_vars = null,
		?array $post_data = null
	): void {
		try {
			$this->inspect_memory( $memory_peak_bytes, $memory_limit_raw );
			$this->inspect_input_vars( $max_input_vars, $post_data );
		} catch ( Throwable $e ) {
			unset( $e );
		}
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
	 * Counts leaf form variables in a nested POST array without reading values.
	 *
	 * @param array<string|int, mixed> $data      Array to count.
	 * @param int                      $max_depth Maximum nesting depth.
	 * @param int                      $cap       Upper bound to avoid pathological payloads.
	 * @param int                      $depth     Current recursion depth.
	 *
	 * @return int
	 */
	public static function count_input_vars( array $data, int $max_depth = 10, int $cap = 50000, int $depth = 0 ): int {
		$count = 0;

		foreach ( $data as $value ) {
			if ( is_array( $value ) && $depth < $max_depth ) {
				$count += self::count_input_vars( $value, $max_depth, $cap - $count, $depth + 1 );
			} else {
				++$count;
			}

			if ( $count >= $cap ) {
				return $cap;
			}
		}

		return $count;
	}

	/**
	 * Reports peak memory pressure when above the configured percentage threshold.
	 *
	 * @param int|null    $memory_peak_bytes Override for peak bytes.
	 * @param string|null $memory_limit_raw  Override for `memory_limit`.
	 *
	 * @return void
	 */
	private function inspect_memory( ?int $memory_peak_bytes, ?string $memory_limit_raw ): void {
		$warn_percent = $this->config->memory_warn_percent();
		if ( $warn_percent <= 0 ) {
			return;
		}

		$limit_raw   = $memory_limit_raw ?? (string) ini_get( 'memory_limit' );
		$limit_bytes = self::parse_bytes( $limit_raw );
		if ( $limit_bytes <= 0 ) {
			return;
		}

		$peak_bytes = $memory_peak_bytes ?? memory_get_peak_usage( true );
		$percent    = round( ( $peak_bytes / $limit_bytes ) * 100, 1 );
		if ( $percent < $warn_percent ) {
			return;
		}

		if ( ! $this->consume_rate_cap() ) {
			return;
		}

		$peak_mb  = round( $peak_bytes / 1048576, 1 );
		$limit_mb = round( $limit_bytes / 1048576, 1 );
		$severity = $percent >= self::MEMORY_ERROR_PERCENT ? 'critical' : 'warning';

		$metadata                      = self::request_metadata();
		$metadata['pressure_type']     = 'memory';
		$metadata['pressure_severity'] = $severity;
		$metadata['memory_peak_mb']    = $peak_mb;
		$metadata['memory_limit_mb']   = $limit_mb;
		$metadata['memory_percent']    = $percent;

		$this->sink->dispatch(
			ErrorPayload::create(
				'resource_pressure',
				'warning',
				sprintf( 'Memory peak reached %.1f%% of limit (%.1f MB / %.1f MB)', $percent, $peak_mb, $limit_mb ),
				null,
				null,
				null,
				$metadata
			)
		);
	}

	/**
	 * Reports near-saturation of PHP `max_input_vars` on POST requests.
	 *
	 * @param int|null                      $max_input_vars Override for `max_input_vars`.
	 * @param array<string|int, mixed>|null $post_data      Override for `$_POST`.
	 *
	 * @return void
	 */
	private function inspect_input_vars( ?int $max_input_vars, ?array $post_data ): void {
		$limit_vars = $max_input_vars ?? (int) ini_get( 'max_input_vars' );
		if ( $limit_vars <= 0 ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only counts POST keys to detect PHP max_input_vars truncation; values are never read.
		$source = $post_data ?? $_POST;
		if ( [] === $source ) {
			return;
		}

		$count = self::count_input_vars( $source );
		$pct   = round( ( $count / $limit_vars ) * 100, 1 );
		if ( $pct < self::INPUT_VARS_WARN_PERCENT ) {
			return;
		}

		if ( ! $this->consume_rate_cap() ) {
			return;
		}

		$metadata                      = self::request_metadata();
		$metadata['pressure_type']     = 'max_input_vars';
		$metadata['pressure_severity'] = $pct >= self::INPUT_VARS_ERROR_PERCENT ? 'critical' : 'warning';
		$metadata['input_vars_count']  = $count;
		$metadata['max_input_vars']    = $limit_vars;

		$this->sink->dispatch(
			ErrorPayload::create(
				'resource_pressure',
				'warning',
				sprintf( 'POST input variables (%d) reached %.0f%% of max_input_vars (%d); form fields may be truncated', $count, $pct, $limit_vars ),
				null,
				null,
				null,
				$metadata
			)
		);
	}

	/**
	 * Checks and increments the 5-minute client-side rate cap transient.
	 *
	 * @return bool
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
	 * Safely evaluates a WordPress boolean helper without throwing in test states.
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
