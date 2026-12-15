<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\ErrorLog;

use Netivo\Module\ActionLogger\Payload\ErrorPayload;
use Netivo\Module\ActionLogger\Transport\ErrorSink;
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
 * active (on `plugins_loaded`/`after_setup_theme`, like every listener), so it
 * cannot see a crash earlier in the bootstrap — the FileTailer covers that gap
 * within its normal cron cycle.
 */
final class RuntimeInterceptor {

	/**
	 * PHP error types that terminate the script and are only observable via
	 * `error_get_last()` from a shutdown function.
	 */
	private const FATAL_TYPES = [ E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_PARSE ];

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
	 * RuntimeInterceptor constructor.
	 *
	 * @param ErrorSink       $sink            Receives captured errors.
	 * @param array<callable> $emergency_flush Callables that persist buffered events/errors straight to the
	 *                                         local DB queue (no HTTP) when WordPress is about to `wp_die()`.
	 */
	public function __construct(
		private readonly ErrorSink $sink,
		private readonly array $emergency_flush = []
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
				$this->report_fatal( $error );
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
	 * Shutdown callback: reports the last error if it was a fatal crash.
	 *
	 * @return void
	 */
	public function handle_fatal(): void {
		$error = error_get_last();
		if ( null === $error || ! in_array( $error['type'], self::FATAL_TYPES, true ) ) {
			return;
		}

		$this->report_fatal( $error );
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
		$this->fatal_reported = true;

		$this->report(
			'runtime_fatal',
			E_PARSE === $error['type'] ? 'parse' : 'fatal',
			(string) $error['message'],
			(string) ( $error['file'] ?? '' ),
			(int) ( $error['line'] ?? 0 )
		);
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
				$this->report(
					'runtime_exception',
					'fatal',
					sprintf( 'Uncaught %s: %s', get_class( $exception ), $exception->getMessage() ),
					$exception->getFile(),
					$exception->getLine(),
					self::safe_trace( $exception )
				);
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
	 * Builds and dispatches an error payload. Never throws.
	 *
	 * @param string      $source  `runtime_fatal` or `runtime_exception`.
	 * @param string      $level   One of ErrorPayload::LEVELS.
	 * @param string      $message Error message.
	 * @param string      $file    Absolute file path.
	 * @param int         $line    Line number.
	 * @param string|null $trace   Stack trace, if any.
	 *
	 * @return void
	 */
	private function report( string $source, string $level, string $message, string $file, int $line, ?string $trace = null ): void {
		try {
			$this->sink->dispatch( ErrorPayload::create( $source, $level, $message, $file, $line, $trace ) );
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}
}
