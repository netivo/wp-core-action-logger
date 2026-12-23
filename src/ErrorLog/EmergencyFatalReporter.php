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
use Netivo\Module\ActionLogger\Module;
use Netivo\Module\ActionLogger\Payload\ErrorPayload;
use Netivo\Module\ActionLogger\Transport\RequestFinisher;
use Throwable;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class EmergencyFatalReporter
 *
 * Provides two safety nets for permanent/critical PHP fatal errors:
 * 1. Early `register_shutdown_function()` + `wp_should_handle_php_error` hook
 *    registered when the module constructs (from `wp-config.php` constants),
 *    so crashes occurring before `after_setup_theme` are still captured.
 * 2. Rate-limited direct HTTP delivery (at most once per configured cooldown,
 *    60s by default) using an atomic file lock (`flock`) with a transient
 *    fallback, so alerts reach the central API even when WP-Cron cannot run.
 */
final class EmergencyFatalReporter {

	/**
	 * PHP error types that terminate execution and indicate a fatal/parse crash.
	 */
	private const FATAL_TYPES = [ E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_PARSE ];

	/**
	 * Non-fatal PHP error bitmask captured via `set_error_handler()`.
	 */
	public const NON_FATAL_TYPES = E_WARNING | E_USER_WARNING | E_RECOVERABLE_ERROR | E_NOTICE | E_USER_NOTICE | E_DEPRECATED | E_USER_DEPRECATED;

	/**
	 * Error bitmask retained by PHP 8+ during an `@` error-control suppression.
	 */
	private const SILENCED_MASK = E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR | E_PARSE;

	/**
	 * Maximum unique non-fatal errors buffered pre-boot per request.
	 */
	public const MAX_EARLY_NON_FATAL = 50;

	/**
	 * Maximum HTTP timeout in seconds for an emergency fatal delivery.
	 */
	public const MAX_HTTP_TIMEOUT = 3;

	/**
	 * Prefix of the atomic file lock used to enforce the cooldown across requests.
	 */
	public const LOCK_FILE_PREFIX = 'netivo-al-fatal-';

	/**
	 * Fallback transient key used when the filesystem temp directory is not writable.
	 */
	public const TRANSIENT_KEY = 'nt_action_logger_emergency_fatal_lock';

	/**
	 * Active module configuration.
	 *
	 * @var Config
	 */
	private Config $config;

	/**
	 * Optional HTTP transport override for tests.
	 *
	 * @var (callable(string, array<string, mixed>, array<string, string>, int): bool)|null
	 */
	private $sender;

	/**
	 * Optional directory override for the rate-limit lock file.
	 *
	 * @var string|null
	 */
	private ?string $lock_dir;

	/**
	 * Optional clock override returning Unix timestamps, for deterministic tests.
	 *
	 * @var (callable(): int)|null
	 */
	private $clock;

	/**
	 * Whether register_early() has already registered its shutdown/filter callbacks.
	 *
	 * @var bool
	 */
	private bool $early_registered = false;

	/**
	 * Whether full RuntimeInterceptor has booted (at which point it takes over).
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Whether emergency reporting remains enabled for this request.
	 *
	 * @var bool
	 */
	private bool $active = true;

	/**
	 * Whether an early pre-boot fatal has already been handled in this request.
	 *
	 * @var bool
	 */
	private bool $early_handled = false;

	/**
	 * Whether an emergency HTTP delivery attempt has already happened in this request.
	 *
	 * @var bool
	 */
	private bool $sent_in_request = false;

	/**
	 * Previously registered PHP error handler, if any, chained after ours.
	 *
	 * @var callable|null
	 */
	private $previous_error_handler = null;

	/**
	 * Guards handle_early_error() against re-entrant error handler calls.
	 *
	 * @var bool
	 */
	private bool $handling_early_error = false;

	/**
	 * Deduplicated non-fatal runtime errors buffered before `boot()`.
	 *
	 * @var array<string, array{level: string, message: string, file: string, line: int, stack_trace: string|null, occurrences: int, occurred_at: string, metadata: array<string, mixed>}>
	 */
	private array $early_errors = [];

	/**
	 * Optional rich diagnostic context collector for fatal crashes.
	 *
	 * @var FatalContextCollector|null
	 */
	private ?FatalContextCollector $context_collector;

	/**
	 * EmergencyFatalReporter constructor.
	 *
	 * @param Config                                                                      $config            Module configuration.
	 * @param (callable(string, array<string, mixed>, array<string, string>, int): bool)|null $sender            Optional HTTP sender override for unit tests.
	 * @param string|null                                                                 $lock_dir          Optional lock directory override for unit tests.
	 * @param (callable(): int)|null                                                      $clock             Optional Unix-timestamp provider for unit tests.
	 * @param FatalContextCollector|null                                                  $context_collector Optional diagnostic context collector for fatal crashes.
	 */
	public function __construct(
		Config $config,
		?callable $sender = null,
		?string $lock_dir = null,
		?callable $clock = null,
		?FatalContextCollector $context_collector = null
	) {
		$this->config            = $config;
		$this->sender            = $sender;
		$this->lock_dir          = $lock_dir;
		$this->clock             = $clock;
		$this->context_collector = $context_collector;
	}

	/**
	 * Registers the pre-boot PHP shutdown function and `wp_should_handle_php_error` filter.
	 *
	 * @return void
	 */
	public function register_early(): void {
		if ( $this->early_registered ) {
			return;
		}
		$this->early_registered = true;

		if ( $this->config->emergency_fatal_cooldown() > 0 ) {
			register_shutdown_function( [ $this, 'handle_early_shutdown' ] );

			if ( function_exists( 'add_filter' ) ) {
				add_filter( 'wp_should_handle_php_error', [ $this, 'on_early_should_handle_php_error' ], 1, 2 );
			}
		}

		if ( $this->config->capture_runtime_errors() ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- captures pre-boot PHP warnings/notices/deprecations even when error_reporting(0) is active.
			$previous = set_error_handler( [ $this, 'handle_early_error' ], self::NON_FATAL_TYPES );
			if ( is_callable( $previous ) ) {
				$this->previous_error_handler = $previous;
			}
		}
	}

	/**
	 * Replaces the early constants-only configuration with the full resolved config.
	 *
	 * @param Config $config Fully resolved module configuration.
	 *
	 * @return void
	 */
	public function update_config( Config $config ): void {
		$this->config = $config;
	}

	/**
	 * Marks full RuntimeInterceptor as active so pre-boot handlers defer to it.
	 *
	 * @return void
	 */
	public function mark_booted(): void {
		$this->booted = true;
	}

	/**
	 * Disables emergency reporting when the resolved config turns the module off.
	 *
	 * @return void
	 */
	public function deactivate(): void {
		$this->active = false;
	}

	/**
	 * Returns the current configuration held by the reporter.
	 *
	 * @return Config
	 */
	public function config(): Config {
		return $this->config;
	}

	/**
	 * Pre-boot PHP error handler: buffers warnings, notices, deprecations and
	 * recoverable errors even when `error_reporting(0)` is configured globally,
	 * skipping PHP 8 `@`-silenced operations. Chains to any previous handler.
	 *
	 * @param int    $errno   PHP error level constant.
	 * @param string $errstr  Error message.
	 * @param string $errfile File path where the error occurred.
	 * @param int    $errline Line number where the error occurred.
	 *
	 * @return bool Result of the chained handler, or false so PHP's native handler still runs.
	 */
	public function handle_early_error( int $errno, string $errstr, string $errfile = '', int $errline = 0 ): bool {
		if ( $this->handling_early_error ) {
			return false;
		}

		$this->handling_early_error = true;
		try {
			if ( $this->active && ! $this->booted && $this->config->capture_runtime_errors() ) {
				try {
					$this->buffer_early_error( $errno, $errstr, $errfile, $errline );
				} catch ( Throwable $e ) {
					unset( $e );
				}
			}

			if ( is_callable( $this->previous_error_handler ) ) {
				return (bool) ( $this->previous_error_handler )( $errno, $errstr, $errfile, $errline );
			}

			return false;
		} finally {
			$this->handling_early_error = false;
		}
	}

	/**
	 * Drains non-fatal runtime errors buffered before `boot()` as ErrorPayload objects.
	 *
	 * @return ErrorPayload[]
	 */
	public function drain_early_errors(): array {
		if ( [] === $this->early_errors ) {
			return [];
		}

		$entries            = $this->early_errors;
		$this->early_errors = [];
		$payloads           = [];

		foreach ( $entries as $entry ) {
			try {
				$payloads[] = ErrorPayload::create(
					'runtime_error',
					$entry['level'],
					$entry['message'],
					$entry['file'],
					$entry['line'],
					$entry['stack_trace'],
					$entry['metadata'],
					$entry['occurred_at'],
					$entry['occurrences']
				);
			} catch ( Throwable $e ) {
				unset( $e );
			}
		}

		return $payloads;
	}

	/**
	 * Deduplicates and records one pre-boot non-fatal PHP error.
	 *
	 * @param int    $errno   PHP error level constant.
	 * @param string $errstr  Error message.
	 * @param string $errfile File path.
	 * @param int    $errline Line number.
	 *
	 * @return void
	 */
	private function buffer_early_error( int $errno, string $errstr, string $errfile, int $errline ): void {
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

		if ( isset( $this->early_errors[ $key ] ) ) {
			++$this->early_errors[ $key ]['occurrences'];

			return;
		}

		if ( count( $this->early_errors ) >= self::MAX_EARLY_NON_FATAL ) {
			return;
		}

		$metadata              = $this->request_metadata( 'pre_boot', false );
		$metadata['php_errno'] = $errno_name;

		$this->early_errors[ $key ] = [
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
	 * Pre-boot `wp_should_handle_php_error` observer: sends a rate-limited emergency
	 * HTTP fatal report before WordPress's fatal error handler calls `wp_die()`.
	 *
	 * @param mixed $should_handle Whether WordPress will handle the error.
	 * @param mixed $error         Last error, as returned by `error_get_last()`.
	 *
	 * @return mixed The unchanged `$should_handle` value.
	 */
	public function on_early_should_handle_php_error( mixed $should_handle, mixed $error = null ): mixed {
		try {
			if ( ! $this->active || $this->booted || $this->early_handled ) {
				return $should_handle;
			}

			if ( is_array( $error ) && isset( $error['type'], $error['message'] ) && in_array( $error['type'], self::FATAL_TYPES, true ) ) {
				$this->early_handled = true;
				$this->send_payload( $this->build_fatal_payload( $error, 'pre_boot' ), false );
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}

		return $should_handle;
	}

	/**
	 * Pre-boot PHP shutdown callback: reports fatal crashes occurring before `boot()`.
	 *
	 * @return void
	 */
	public function handle_early_shutdown(): void {
		try {
			if ( ! $this->active || $this->booted || $this->early_handled ) {
				return;
			}

			$error = error_get_last();
			if ( null === $error || ! in_array( $error['type'], self::FATAL_TYPES, true ) ) {
				return;
			}

			$this->early_handled = true;
			$this->send_payload( $this->build_fatal_payload( $error, 'pre_boot' ), true );
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Attempts one rate-limited emergency HTTP delivery of an error payload.
	 * Never throws; returns true only when the API accepted the payload (HTTP 2xx).
	 *
	 * @param ErrorPayload $payload         Error payload to deliver.
	 * @param bool         $finish_response Whether to finish the SAPI response first (only safe in shutdown).
	 *
	 * @return bool
	 */
	public function send_payload( ErrorPayload $payload, bool $finish_response = false ): bool {
		try {
			if ( ! $this->active || $this->sent_in_request || ! $this->config->is_active() ) {
				return false;
			}

			$cooldown = $this->config->emergency_fatal_cooldown();
			if ( $cooldown <= 0 ) {
				return false;
			}

			if ( ! $this->acquire_rate_limit_slot( $cooldown ) ) {
				return false;
			}

			$this->sent_in_request = true;

			if ( $finish_response ) {
				RequestFinisher::finish();
			}

			$event             = $payload->to_array();
			$meta              = isset( $event['metadata'] ) && is_array( $event['metadata'] ) ? $event['metadata'] : [];
			$extra             = $this->request_metadata( $this->booted ? 'runtime' : 'pre_boot' );
			$merged            = array_merge( $extra, $meta );
			$event['metadata'] = $merged;

			$body = [
				'system_type' => 'wordpress',
				'errors'      => [ $event ],
			];

			$headers = [
				'Authorization' => 'Bearer ' . $this->config->api_key(),
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
				'User-Agent'    => 'netivo-action-logger/' . Module::VERSION . '; WordPress/' . $this->wp_version(),
			];

			$timeout  = max( 1, min( self::MAX_HTTP_TIMEOUT, $this->config->timeout() ) );
			$endpoint = $this->config->errors_endpoint();

			if ( null !== $this->sender ) {
				return (bool) ( $this->sender )( $endpoint, $body, $headers, $timeout );
			}

			if ( function_exists( 'curl_init' ) ) {
				return $this->send_via_curl( $endpoint, $body, $headers, $timeout );
			}

			return $this->send_via_wp_remote_post( $endpoint, $body, $headers, $timeout );
		} catch ( Throwable $e ) {
			unset( $e );

			return false;
		}
	}

	/**
	 * Builds a sanitized ErrorPayload from a `error_get_last()` structure.
	 *
	 * @param array<mixed> $error Result of `error_get_last()`.
	 * @param string       $stage Bootstrap stage (`pre_boot` or `runtime`).
	 *
	 * @return ErrorPayload
	 */
	private function build_fatal_payload( array $error, string $stage ): ErrorPayload {
		$metadata                       = ( $this->context_collector ?? new FatalContextCollector() )->collect();
		$metadata['bootstrap_stage']    = $stage;
		$metadata['emergency_delivery'] = true;

		return ErrorPayload::create(
			'runtime_fatal',
			in_array( $error['type'], [ E_PARSE, E_COMPILE_ERROR ], true ) ? 'parse' : 'fatal',
			(string) $error['message'],
			(string) ( $error['file'] ?? '' ),
			(int) ( $error['line'] ?? 0 ),
			null,
			$metadata
		);
	}

	/**
	 * Collects safe request metadata without query strings or DB queries.
	 *
	 * @param string $stage     Bootstrap stage (`pre_boot` or `runtime`).
	 * @param bool   $emergency Whether this metadata accompanies an emergency HTTP delivery.
	 *
	 * @return array<string, mixed>
	 */
	private function request_metadata( string $stage, bool $emergency = true ): array {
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

		$metadata = [
			'bootstrap_stage' => $stage,
			'php_version'     => PHP_VERSION,
			'memory_peak_mb'  => round( memory_get_peak_usage( true ) / 1048576, 2 ),
			'request_uri'     => substr( $path, 0, 500 ),
			'request_method'  => substr( $method, 0, 16 ),
			'request_context' => self::request_context(),
		];

		if ( $emergency ) {
			$metadata['emergency_delivery'] = true;
		}

		return $metadata;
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
	 * Enforces the global per-site cooldown via an atomic file lock (`flock`),
	 * falling back to a WordPress transient when the temp directory is unwritable.
	 * Fails closed if neither mechanism is available so a crash loop can never flood.
	 *
	 * @param int $cooldown Cooldown window in seconds.
	 *
	 * @return bool True when this request won the rate-limit slot.
	 */
	private function acquire_rate_limit_slot( int $cooldown ): bool {
		$now = null !== $this->clock ? (int) ( $this->clock )() : time();
		$dir = $this->resolve_lock_dir();

		if ( null !== $dir ) {
			$root      = defined( 'ABSPATH' ) ? (string) ABSPATH : '';
			$lock_path = rtrim( $dir, '/\\' ) . DIRECTORY_SEPARATOR . self::LOCK_FILE_PREFIX . substr( hash( 'sha256', $root . '|' . $this->config->endpoint() ), 0, 16 ) . '.lock';

			// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_flock, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_flock, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_ftruncate, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fwrite, Generic.PHP.NoSilencedErrors.Forbidden -- atomic non-blocking rate-limit lock file independent of WordPress DB availability.
			$handle = @fopen( $lock_path, 'c+b' );
			if ( false !== $handle ) {
				try {
					if ( ! @flock( $handle, LOCK_EX | LOCK_NB ) ) {
						return false;
					}

					rewind( $handle );
					$raw  = fread( $handle, 32 );
					$last = is_string( $raw ) && is_numeric( trim( $raw ) ) ? (int) trim( $raw ) : 0;

					if ( $last > 0 && ( $now - $last ) < $cooldown ) {
						return false;
					}

					rewind( $handle );
					ftruncate( $handle, 0 );
					fwrite( $handle, (string) $now );
					fflush( $handle );

					return true;
				} finally {
					@flock( $handle, LOCK_UN );
					fclose( $handle );
				}
			}
			// phpcs:enable
		}

		if ( isset( $GLOBALS['wpdb'] ) && function_exists( 'get_transient' ) && function_exists( 'set_transient' ) ) {
			if ( false !== get_transient( self::TRANSIENT_KEY ) ) {
				return false;
			}
			set_transient( self::TRANSIENT_KEY, $now, $cooldown );

			return true;
		}

		return false;
	}

	/**
	 * Resolves a writable directory for the rate-limit lock file, or null.
	 *
	 * @return string|null
	 */
	private function resolve_lock_dir(): ?string {
		$candidates = [];
		if ( null !== $this->lock_dir && '' !== $this->lock_dir ) {
			$candidates[] = $this->lock_dir;
		} else {
			$sys = sys_get_temp_dir();
			if ( '' !== $sys ) {
				$candidates[] = $sys;
			}
			if ( function_exists( 'get_temp_dir' ) ) {
				$wp_tmp = get_temp_dir();
				if ( '' !== $wp_tmp ) {
					$candidates[] = $wp_tmp;
				}
			}
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_is_writable, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_is_writable, Generic.PHP.NoSilencedErrors.Forbidden -- checking temp dir writability without WP_Filesystem during fatal shutdown.
		foreach ( $candidates as $candidate ) {
			if ( @is_dir( $candidate ) && @is_writable( $candidate ) ) {
				return $candidate;
			}
		}
		// phpcs:enable

		return null;
	}

	/**
	 * Sends the emergency payload via cURL without relying on WordPress's HTTP API.
	 *
	 * @param string                $endpoint Full `/ingest/errors` URL.
	 * @param array<string, mixed>  $body     Request payload.
	 * @param array<string, string> $headers  HTTP headers map.
	 * @param int                   $timeout  Total timeout in seconds.
	 *
	 * @return bool
	 */
	private function send_via_curl( string $endpoint, array $body, array $headers, int $timeout ): bool {
		$json = $this->encode_json( $body );
		if ( false === $json ) {
			return false;
		}

		$header_lines = [];
		foreach ( $headers as $name => $value ) {
			$header_lines[] = $name . ': ' . $value;
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_init, WordPress.WP.AlternativeFunctions.curl_curl_setopt_array, WordPress.WP.AlternativeFunctions.curl_curl_exec, WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- emergency fatal delivery must work even if WordPress HTTP API is not yet loaded or crashed.
		$ch = curl_init( $endpoint );
		if ( false === $ch ) {
			return false;
		}

		curl_setopt_array(
			$ch,
			[
				CURLOPT_POST           => true,
				CURLOPT_POSTFIELDS     => $json,
				CURLOPT_HTTPHEADER     => $header_lines,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_MAXREDIRS      => 0,
				CURLOPT_CONNECTTIMEOUT => min( 2, $timeout ),
				CURLOPT_TIMEOUT        => $timeout,
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_SSL_VERIFYHOST => 2,
			]
		);

		$result = curl_exec( $ch );
		$code   = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
		// phpcs:enable

		return false !== $result && $code >= 200 && $code < 300;
	}

	/**
	 * Fallback transport using WordPress's `wp_remote_post()` when ext-curl is absent.
	 *
	 * @param string                $endpoint Full `/ingest/errors` URL.
	 * @param array<string, mixed>  $body     Request payload.
	 * @param array<string, string> $headers  HTTP headers map.
	 * @param int                   $timeout  Total timeout in seconds.
	 *
	 * @return bool
	 */
	private function send_via_wp_remote_post( string $endpoint, array $body, array $headers, int $timeout ): bool {
		if ( ! function_exists( 'wp_remote_post' ) ) {
			return false;
		}

		$json = $this->encode_json( $body );
		if ( false === $json ) {
			return false;
		}

		$user_agent = $headers['User-Agent'] ?? ( 'netivo-action-logger/' . Module::VERSION );
		unset( $headers['User-Agent'] );

		$response = wp_remote_post(
			$endpoint,
			[
				'blocking'    => true,
				'timeout'     => $timeout,
				'redirection' => 0,
				'user-agent'  => $user_agent,
				'headers'     => $headers,
				'body'        => $json,
				'data_format' => 'body',
			]
		);

		if ( $response instanceof WP_Error ) {
			return false;
		}

		$code = function_exists( 'wp_remote_retrieve_response_code' ) ? (int) wp_remote_retrieve_response_code( $response ) : 0;

		return $code >= 200 && $code < 300;
	}

	/**
	 * Encodes the payload as JSON with or without `wp_json_encode()` loaded.
	 *
	 * @param array<string, mixed> $body Payload to encode.
	 *
	 * @return string|false
	 */
	private function encode_json( array $body ): string|false {
		if ( function_exists( 'wp_json_encode' ) ) {
			return wp_json_encode( $body );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- fallback when wp-includes formatting helpers are not loaded yet.
		return json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * Resolves the WordPress version string safely in both early and late bootstrap.
	 *
	 * @return string
	 */
	private function wp_version(): string {
		if ( function_exists( 'get_bloginfo' ) ) {
			return (string) get_bloginfo( 'version' );
		}

		return isset( $GLOBALS['wp_version'] ) && is_string( $GLOBALS['wp_version'] ) ? $GLOBALS['wp_version'] : 'unknown';
	}
}
