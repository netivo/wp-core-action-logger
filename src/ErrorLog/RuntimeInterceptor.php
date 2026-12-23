<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\ErrorLog;

use DateTimeImmutable;
use DateTimeZone;
use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\Payload\ErrorPayload;
use Netivo\Module\ActionLogger\Transport\ErrorSink;
use Netivo\Module\ActionLogger\Transport\RequestFinisher;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class RuntimeInterceptor
 *
 * Catches unhandled fatal crashes and uncaught exceptions as they happen,
 * independent of the FileTailer's cron cycle. Registered once the module is
 * active (on `plugins_loaded`/`after_setup_theme`, like every listener);
 * earlier bootstrap crashes are handled by `EmergencyFatalReporter`, which
 * also provides rate-limited direct HTTP delivery when `wp-cron.php` cannot run.
 */
final class RuntimeInterceptor {

	/**
	 * PHP error types that terminate the script and are only observable via
	 * `error_get_last()` from a shutdown function.
	 */
	private const FATAL_TYPES = [ E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_PARSE ];

	/**
	 * Non-fatal PHP error bitmask captured via `set_error_handler()` regardless
	 * of `error_reporting()`, `display_errors`, `log_errors` or `WP_DEBUG`.
	 */
	public const NON_FATAL_TYPES = E_WARNING | E_USER_WARNING | E_RECOVERABLE_ERROR | E_NOTICE | E_USER_NOTICE | E_DEPRECATED | E_USER_DEPRECATED;

	/**
	 * Error bitmask retained by PHP 8+ during an `@` error-control suppression.
	 */
	private const SILENCED_MASK = E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR | E_PARSE;

	/**
	 * Maximum unique non-fatal runtime errors captured per request.
	 */
	public const MAX_NON_FATAL_PER_REQUEST = 50;

	/**
	 * Cooldown window in seconds for high-volume low-severity runtime errors (`deprecated`, `notice`) per unique error key.
	 */
	public const LOW_SEVERITY_COOLDOWN_SECONDS = 300;

	/**
	 * Low-severity runtime error levels throttled across requests via transients.
	 */
	private const THROTTLED_LEVELS = [ 'deprecated', 'notice' ];

	/**
	 * Transient prefix used to rate-limit repeated `deprecated` and `notice` errors across requests.
	 */
	private const THROTTLE_TRANSIENT_PREFIX = 'nt_al_rt_cd_';

	/**
	 * Previously registered exception handler, if any, called after ours.
	 *
	 * @var callable|null
	 */
	private $previous_handler = null;

	/**
	 * Whether register() has already run.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * Whether the current fatal was already reported (by the exception handler
	 * before it re-threw, or by the `wp_should_handle_php_error` hook), so
	 * handle_fatal() must not report it a second time.
	 *
	 * @var bool
	 */
	private bool $fatal_reported = false;

	/**
	 * Guards handle_exception() against re-entrant calls (e.g. from a chained handler).
	 *
	 * @var bool
	 */
	private bool $handling_exception = false;

	/**
	 * Most recent fatal/exception payload built in this request, reused for
	 * emergency HTTP delivery if WordPress calls `wp_die()` or shutdown uses queue-only transport.
	 *
	 * @var ErrorPayload|null
	 */
	private ?ErrorPayload $last_fatal_payload = null;

	/**
	 * Previously registered PHP error handler, if any, called after ours.
	 *
	 * @var callable|null
	 */
	private $previous_error_handler = null;

	/**
	 * Guards handle_error() against re-entrant calls.
	 *
	 * @var bool
	 */
	private bool $handling_error = false;

	/**
	 * Deduplicated non-fatal runtime errors buffered during this request.
	 *
	 * @var array<string, array{level: string, message: string, file: string, line: int, stack_trace: string|null, occurrences: int, occurred_at: string, metadata: array<string, mixed>}>
	 */
	private array $non_fatal_buffer = [];

	/**
	 * RuntimeInterceptor constructor.
	 *
	 * @param ErrorSink                   $sink               Receives captured errors.
	 * @param array<callable>             $emergency_flush    Callables that persist buffered events/errors straight to the
	 *                                                        local DB queue (no HTTP) when WordPress is about to `wp_die()`.
	 * @param EmergencyFatalReporter|null $emergency_reporter Optional rate-limited direct HTTP fatal reporter.
	 * @param bool                        $capture_non_fatal  Whether to register `set_error_handler()` for warnings, notices and deprecations.
	 * @param FatalContextCollector|null  $context_collector  Optional rich diagnostic context collector for fatals and exceptions.
	 */
	public function __construct(
		private readonly ErrorSink $sink,
		private readonly array $emergency_flush = [],
		private readonly ?EmergencyFatalReporter $emergency_reporter = null,
		private readonly bool $capture_non_fatal = true,
		private readonly ?FatalContextCollector $context_collector = null
	) {
	}

	/**
	 * Hooks the fatal-error check and exception handler into PHP/WordPress.
	 *
	 * @return void
	 */
	public function register(): void {
		if ( $this->registered ) {
			return;
		}
		$this->registered = true;

		// Early among shutdown callbacks, so a fatal is buffered before
		// ErrorDispatcher::flush() (priority 999) and Dispatcher::flush() (1000) run.
		add_action( 'shutdown', [ $this, 'handle_fatal' ], 1 );

		// WordPress's fatal error handler may wp_die() before `shutdown` fires, which would
		// lose the fatal and everything buffered in this request: persist both first.
		add_filter( 'wp_should_handle_php_error', [ $this, 'on_should_handle_php_error' ], 1, 2 );

		$previous = set_exception_handler( [ $this, 'handle_exception' ] );
		if ( is_callable( $previous ) ) {
			$this->previous_handler = $previous;
		}

		if ( $this->capture_non_fatal ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- captures runtime warnings/notices/deprecations even when error_reporting(0) is active.
			$previous_error = set_error_handler( [ $this, 'handle_error' ], self::NON_FATAL_TYPES );
			if ( is_callable( $previous_error ) ) {
				$this->previous_error_handler = $previous_error;
			}
		}
	}

	/**
	 * Observes WordPress's `wp_should_handle_php_error` filter: reports the fatal
	 * and writes buffered events/errors to the DB queue before wp_die() can cancel
	 * the `shutdown` action. The filter value is returned unchanged.
	 *
	 * @param mixed $should_handle Whether WordPress will handle the error.
	 * @param mixed $error         Last error, as returned by error_get_last().
	 *
	 * @return mixed The unchanged `$should_handle`.
	 */
	public function on_should_handle_php_error( mixed $should_handle, mixed $error = null ): mixed {
		try {
			if ( is_array( $error ) && isset( $error['type'], $error['message'] ) && in_array( $error['type'], self::FATAL_TYPES, true ) ) {
				if ( ! $this->fatal_reported ) {
					$this->fatal_reported     = true;
					$payload                  = $this->create_fatal_payload( $error );
					$this->last_fatal_payload = $payload;

					$delivered = null !== $this->emergency_reporter && $this->emergency_reporter->send_payload( $payload, false );
					if ( ! $delivered ) {
						$this->dispatch_payload( $payload );
					}
				} elseif ( null !== $this->emergency_reporter && null !== $this->last_fatal_payload ) {
					$this->emergency_reporter->send_payload( $this->last_fatal_payload, false );
				}

				$this->flush_non_fatal_errors();

				foreach ( $this->emergency_flush as $flush ) {
					$flush();
				}
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}

		return $should_handle;
	}

	/**
	 * PHP non-fatal runtime error handler: captures warnings, notices,
	 * deprecations and recoverable errors even when `error_reporting(0)` or
	 * `WP_DEBUG = false` is set, while skipping PHP 8 `@`-silenced calls.
	 *
	 * @param int    $errno   PHP error level constant.
	 * @param string $errstr  Error message.
	 * @param string $errfile File path where the error occurred.
	 * @param int    $errline Line number where the error occurred.
	 *
	 * @return bool Result of the previous error handler, or false so PHP's native handler still runs.
	 */
	public function handle_error( int $errno, string $errstr, string $errfile = '', int $errline = 0 ): bool {
		if ( $this->handling_error ) {
			return false;
		}

		$this->handling_error = true;
		try {
			try {
				$this->buffer_non_fatal_error( $errno, $errstr, $errfile, $errline );
			} catch ( Throwable $e ) {
				unset( $e );
			}

			if ( is_callable( $this->previous_error_handler ) ) {
				return (bool) ( $this->previous_error_handler )( $errno, $errstr, $errfile, $errline );
			}

			return false;
		} finally {
			$this->handling_error = false;
		}
	}

	/**
	 * Shutdown callback: flushes buffered non-fatal errors and reports the last error if it was a fatal crash.
	 *
	 * @return void
	 */
	public function handle_fatal(): void {
		$this->flush_non_fatal_errors();

		$error = error_get_last();
		if ( null === $error || ! in_array( $error['type'], self::FATAL_TYPES, true ) ) {
			return;
		}

		$this->report_fatal( $error );

		if ( null !== $this->emergency_reporter && null !== $this->last_fatal_payload && $this->needs_shutdown_emergency_delivery() ) {
			$this->emergency_reporter->send_payload( $this->last_fatal_payload, false );
		}
	}

	/**
	 * Reports a fatal error once per request.
	 *
	 * @param array<mixed> $error Result of error_get_last().
	 *
	 * @return void
	 */
	private function report_fatal( array $error ): void {
		if ( $this->fatal_reported ) {
			return;
		}
		$this->fatal_reported     = true;
		$payload                  = $this->create_fatal_payload( $error );
		$this->last_fatal_payload = $payload;

		$this->dispatch_payload( $payload );
	}

	/**
	 * Builds a normalized ErrorPayload from a PHP fatal error array.
	 *
	 * @param array<mixed> $error Result of error_get_last().
	 *
	 * @return ErrorPayload
	 */
	private function create_fatal_payload( array $error ): ErrorPayload {
		return ErrorPayload::create(
			'runtime_fatal',
			in_array( $error['type'], [ E_PARSE, E_COMPILE_ERROR ], true ) ? 'parse' : 'fatal',
			(string) $error['message'],
			(string) ( $error['file'] ?? '' ),
			(int) ( $error['line'] ?? 0 ),
			null,
			$this->fatal_metadata()
		);
	}

	/**
	 * Collects rich fatal diagnostic metadata from the injected or fresh collector.
	 *
	 * @return array<string, mixed>
	 */
	private function fatal_metadata(): array {
		return ( $this->context_collector ?? new FatalContextCollector() )->collect();
	}

	/**
	 * Whether normal `ErrorDispatcher::flush()` on `shutdown` would skip inline HTTP
	 * (queue delivery mode or non-finishing SAPI), requiring emergency HTTP delivery.
	 *
	 * @return bool
	 */
	private function needs_shutdown_emergency_delivery(): bool {
		if ( null === $this->emergency_reporter ) {
			return false;
		}
		if ( Config::DELIVERY_QUEUE === $this->emergency_reporter->config()->delivery() ) {
			return true;
		}

		return ! RequestFinisher::is_background() && ! function_exists( 'fastcgi_finish_request' ) && ! function_exists( 'litespeed_finish_request' );
	}

	/**
	 * Uncaught-exception handler: reports it, then chains to any previously
	 * registered handler so other plugins' handlers still run.
	 *
	 * @param Throwable $exception Uncaught throwable.
	 *
	 * @return void
	 */
	public function handle_exception( Throwable $exception ): void {
		if ( $this->handling_exception ) {
			throw $exception; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- re-thrown, never rendered by us.
		}

		$this->handling_exception = true;
		try {
			try {
				$payload = ErrorPayload::create(
					'runtime_exception',
					'fatal',
					sprintf( 'Uncaught %s: %s', get_class( $exception ), $exception->getMessage() ),
					$exception->getFile(),
					$exception->getLine(),
					self::safe_trace( $exception ),
					$this->fatal_metadata()
				);
				$this->last_fatal_payload = $payload;
				$this->dispatch_payload( $payload );
			} catch ( Throwable $e ) {
				unset( $e );
			}

			if ( is_callable( $this->previous_handler ) ) {
				( $this->previous_handler )( $exception );

				return;
			}

			// No other handler: do not swallow the exception. Let PHP's native uncaught
			// path run (error log, HTTP 500, WordPress recovery mode). The resulting
			// "Uncaught ..." fatal was already reported above, so handle_fatal() skips it.
			// Do not call restore_exception_handler() here: PHP already deactivates the
			// running handler, and since PHP 8.3.5 calling restore_exception_handler()
			// inside the handler re-registers it on the stack and causes infinite recursion.
			$this->fatal_reported = true;
			throw $exception; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- re-thrown, never rendered by us.
		} finally {
			$this->handling_exception = false;
		}
	}

	/**
	 * Builds a stack trace without call arguments (they can hold passwords or tokens).
	 *
	 * @param Throwable $exception Throwable to describe.
	 *
	 * @return string One `#n file(line): Class->function()` line per frame.
	 */
	private static function safe_trace( Throwable $exception ): string {
		$lines = [];
		foreach ( $exception->getTrace() as $i => $frame ) {
			$location = isset( $frame['file'] )
				? sprintf( '%s(%d)', (string) $frame['file'], (int) ( $frame['line'] ?? 0 ) )
				: '[internal function]';
			$lines[]  = sprintf(
				'#%d %s: %s%s%s()',
				$i,
				$location,
				(string) ( $frame['class'] ?? '' ),
				(string) ( $frame['type'] ?? '' ),
				$frame['function']
			);
		}
		$lines[] = '#' . count( $lines ) . ' {main}';

		return implode( "\n", $lines );
	}

	/**
	 * Deduplicates and records one non-fatal PHP runtime error into the request buffer.
	 *
	 * @param int    $errno   PHP error constant.
	 * @param string $errstr  Error message.
	 * @param string $errfile File path.
	 * @param int    $errline Line number.
	 *
	 * @return void
	 */
	private function buffer_non_fatal_error( int $errno, string $errstr, string $errfile, int $errline ): void {
		$mapped = self::map_error_level( $errno );
		if ( null === $mapped ) {
			return;
		}

		if ( E_RECOVERABLE_ERROR !== $errno ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- read-only inspection to detect PHP 8 @-suppression without mutating settings.
			$reporting = error_reporting();
			if ( $reporting > 0 && 0 === ( $reporting & ~self::SILENCED_MASK ) ) {
				return;
			}
		}

		[ $level, $errno_name ] = $mapped;
		$key                    = md5( $level . '|' . $errfile . '|' . $errline . '|' . $errstr );

		if ( isset( $this->non_fatal_buffer[ $key ] ) ) {
			++$this->non_fatal_buffer[ $key ]['occurrences'];

			return;
		}

		if ( count( $this->non_fatal_buffer ) >= self::MAX_NON_FATAL_PER_REQUEST ) {
			return;
		}

		$metadata              = self::request_metadata();
		$metadata['php_errno'] = $errno_name;

		$this->non_fatal_buffer[ $key ] = [
			'level'       => $level,
			'message'     => $errstr,
			'file'        => $errfile,
			'line'        => $errline,
			'stack_trace' => self::safe_backtrace(),
			'occurrences' => 1,
			'occurred_at' => ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d\TH:i:s.v\Z' ),
			'metadata'    => $metadata,
		];
	}

	/**
	 * Flushes buffered non-fatal runtime errors into the error sink. Never throws.
	 *
	 * @return void
	 */
	public function flush_non_fatal_errors(): void {
		if ( [] === $this->non_fatal_buffer ) {
			return;
		}

		$entries                = $this->non_fatal_buffer;
		$this->non_fatal_buffer = [];

		foreach ( $entries as $key => $entry ) {
			if ( in_array( $entry['level'], self::THROTTLED_LEVELS, true ) && $this->is_throttled( (string) $key ) ) {
				continue;
			}

			try {
				$this->dispatch_payload(
					ErrorPayload::create(
						'runtime_error',
						$entry['level'],
						$entry['message'],
						$entry['file'],
						$entry['line'],
						$entry['stack_trace'],
						$entry['metadata'],
						$entry['occurred_at'],
						$entry['occurrences']
					)
				);
			} catch ( Throwable $e ) {
				unset( $e );
			}
		}
	}

	/**
	 * Checks and sets the cross-request cooldown transient for low-severity runtime errors.
	 *
	 * @param string $key Per-error MD5 deduplication key.
	 *
	 * @return bool True when the error was already reported within the cooldown window.
	 */
	private function is_throttled( string $key ): bool {
		if ( ! function_exists( 'get_transient' ) || ! function_exists( 'set_transient' ) ) {
			return false;
		}

		try {
			$transient_key = self::THROTTLE_TRANSIENT_PREFIX . $key;
			if ( false !== get_transient( $transient_key ) ) {
				return true;
			}
			set_transient( $transient_key, 1, self::LOW_SEVERITY_COOLDOWN_SECONDS );
		} catch ( Throwable $e ) {
			unset( $e );
		}

		return false;
	}

	/**
	 * Maps a non-fatal PHP error constant to `[api_level, constant_name]`, or null.
	 *
	 * @param int $errno PHP error constant.
	 *
	 * @return array{0: string, 1: string}|null
	 */
	private static function map_error_level( int $errno ): ?array {
		return match ( $errno ) {
			E_RECOVERABLE_ERROR => [ 'error', 'E_RECOVERABLE_ERROR' ],
			E_WARNING           => [ 'warning', 'E_WARNING' ],
			E_USER_WARNING      => [ 'warning', 'E_USER_WARNING' ],
			E_NOTICE            => [ 'notice', 'E_NOTICE' ],
			E_USER_NOTICE       => [ 'notice', 'E_USER_NOTICE' ],
			E_DEPRECATED        => [ 'deprecated', 'E_DEPRECATED' ],
			E_USER_DEPRECATED   => [ 'deprecated', 'E_USER_DEPRECATED' ],
			default             => null,
		};
	}

	/**
	 * Captures a compact, argument-free stack trace for a runtime PHP error.
	 *
	 * @return string|null
	 */
	private static function safe_backtrace(): ?string {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- captures argument-free call stack for error observability.
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 15 );
		$lines  = [];
		$index  = 0;

		foreach ( $frames as $frame ) {
			if ( ( $frame['class'] ?? '' ) === self::class ) {
				continue;
			}
			$location = isset( $frame['file'] )
				? sprintf( '%s(%d)', (string) $frame['file'], (int) ( $frame['line'] ?? 0 ) )
				: '[internal function]';
			$lines[]  = sprintf(
				'#%d %s: %s%s%s()',
				$index,
				$location,
				(string) ( $frame['class'] ?? '' ),
				(string) ( $frame['type'] ?? '' ),
				$frame['function']
			);
			++$index;
		}

		return [] === $lines ? null : implode( "\n", $lines );
	}

	/**
	 * Collects safe request context metadata for runtime errors and crashes.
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

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Normalized with strtoupper/preg_replace.
		$raw_method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : 'GET';
		$method     = (string) preg_replace( '/[^A-Z]/', '', $raw_method );
		if ( '' === $method ) {
			$method = 'GET';
		}

		return [
			'php_version'     => PHP_VERSION,
			'memory_peak_mb'  => round( memory_get_peak_usage( true ) / 1048576, 2 ),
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

	/**
	 * Dispatches a prepared error payload to the sink. Never throws.
	 *
	 * @param ErrorPayload $payload Error payload to dispatch.
	 *
	 * @return void
	 */
	private function dispatch_payload( ErrorPayload $payload ): void {
		try {
			$this->sink->dispatch( $payload );
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}
}
