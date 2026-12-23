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
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class EndpointFailureMonitor
 *
 * Captures REST API (`>= 500` plus configurable auth/rate-limit `4xx` without
 * `404`) and AJAX (`wp_die_ajax_handler` / HTTP `>= 500`) failures.
 */
final class EndpointFailureMonitor {

	/**
	 * Transient tracking recent endpoint error events for client-side throttling.
	 */
	public const RATE_CAP_TRANSIENT = 'nt_action_logger_ep_err_cap';

	/**
	 * Maximum endpoint failure events dispatched per 5-minute window.
	 */
	public const RATE_CAP_LIMIT = 20;

	/**
	 * Rate-limit window in seconds (5 minutes).
	 */
	private const RATE_CAP_WINDOW_SECONDS = 300;

	/**
	 * Default 4xx REST status codes captured alongside 5xx (`404` excluded to avoid scanner noise).
	 */
	public const TRACKED_4XX_STATUSES = [ 401, 403, 429 ];

	/**
	 * Whether register() has already run.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * Deduplication map of `method|route|status` keys seen in this request.
	 *
	 * @var array<string, true>
	 */
	private array $seen_rest = [];

	/**
	 * Prevents duplicate AJAX error reporting on shutdown when the die handler already recorded it.
	 *
	 * @var bool
	 */
	private bool $ajax_reported = false;

	/**
	 * EndpointFailureMonitor constructor.
	 *
	 * @param ErrorSink $sink Receives captured endpoint error events.
	 */
	public function __construct( private readonly ErrorSink $sink ) {
	}

	/**
	 * Hooks REST API and AJAX failure observers into WordPress.
	 *
	 * @return void
	 */
	public function register(): void {
		if ( $this->registered ) {
			return;
		}
		$this->registered = true;

		add_filter( 'rest_post_dispatch', [ $this, 'observe_rest_response' ], 999, 3 );
		add_filter( 'wp_die_ajax_handler', [ $this, 'wrap_ajax_die_handler' ], 999 );
		add_action( 'shutdown', [ $this, 'inspect_ajax_shutdown' ], 2 );
	}

	/**
	 * Observes REST API responses without altering the returned payload.
	 *
	 * @param mixed $result  REST response object or WP_Error.
	 * @param mixed $server  WP_REST_Server instance (unused).
	 * @param mixed $request WP_REST_Request instance.
	 *
	 * @return mixed Unchanged `$result`.
	 */
	public function observe_rest_response( mixed $result, mixed $server = null, mixed $request = null ): mixed {
		unset( $server );

		try {
			$status = $this->extract_status_code( $result );
			if ( null === $status || ! $this->should_track_rest_status( $status ) ) {
				return $result;
			}

			$route = $this->extract_rest_route( $request );
			if ( $this->is_ignored_route( $route ) ) {
				return $result;
			}

			$method = $this->extract_rest_method( $request );
			$dedup  = $method . '|' . $route . '|' . $status;
			if ( isset( $this->seen_rest[ $dedup ] ) ) {
				return $result;
			}

			if ( ! $this->consume_rate_cap() ) {
				return $result;
			}
			$this->seen_rest[ $dedup ] = true;

			[ $error_code, $detail ] = $this->extract_error_details( $result );

			$message = sprintf(
				'REST %s %s returned %d%s',
				$method,
				$route,
				$status,
				'' !== $detail ? ': ' . $detail : ''
			);

			$metadata = [
				'route'           => substr( $route, 0, 500 ),
				'request_method'  => $method,
				'status_code'     => $status,
				'request_context' => 'rest',
			];
			if ( '' !== $error_code ) {
				$metadata['error_code'] = substr( $error_code, 0, 100 );
			}

			$this->sink->dispatch(
				ErrorPayload::create(
					'rest_api_error',
					$status >= 500 ? 'error' : ( 429 === $status ? 'warning' : 'notice' ),
					$message,
					null,
					null,
					null,
					$metadata
				)
			);
		} catch ( Throwable $e ) {
			unset( $e );
		}

		return $result;
	}

	/**
	 * Wraps WordPress's AJAX `wp_die()` handler to capture failing responses before delegation.
	 *
	 * @param mixed $handler Existing AJAX die handler callback.
	 *
	 * @return mixed Wrapped callback or the original value when not callable.
	 */
	public function wrap_ajax_die_handler( mixed $handler ): mixed {
		if ( ! is_callable( $handler ) ) {
			return $handler;
		}

		return function ( mixed $message = '', mixed $title = '', mixed $args = [] ) use ( $handler ): void {
			try {
				$this->capture_ajax_die( $message, $title, $args );
			} catch ( Throwable $e ) {
				unset( $e );
			}

			$handler( $message, $title, $args );
		};
	}

	/**
	 * Shutdown fallback for AJAX requests that terminated with HTTP >= 500 without calling our die wrapper.
	 *
	 * @return void
	 */
	public function inspect_ajax_shutdown(): void {
		try {
			if ( $this->ajax_reported || ! self::is_doing_ajax() ) {
				return;
			}

			$status = function_exists( 'http_response_code' ) ? http_response_code() : false;
			if ( ! is_int( $status ) || $status < 500 ) {
				return;
			}

			if ( ! $this->consume_rate_cap() ) {
				return;
			}

			$this->ajax_reported = true;
			$action              = $this->resolve_ajax_action();

			$this->sink->dispatch(
				ErrorPayload::create(
					'ajax_error',
					'error',
					sprintf( 'AJAX action %s failed with HTTP %d', '' !== $action ? $action : '(unknown)', $status ),
					null,
					null,
					null,
					$this->ajax_metadata( $action, $status )
				)
			);
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Evaluates a `wp_die()` invocation inside an AJAX request and logs actionable failures.
	 *
	 * @param mixed $message Die message or WP_Error.
	 * @param mixed $title   Error title.
	 * @param mixed $args    `wp_die()` arguments (`response`, etc.).
	 *
	 * @return void
	 */
	private function capture_ajax_die( mixed $message, mixed $title, mixed $args ): void {
		unset( $title );

		$is_wp_error = $message instanceof WP_Error;
		$status      = 200;
		if ( is_array( $args ) && isset( $args['response'] ) && is_numeric( $args['response'] ) ) {
			$status = (int) $args['response'];
		} elseif ( $is_wp_error ) {
			$data   = $message->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) && is_numeric( $data['status'] )
				? (int) $data['status']
				: 500;
		}

		if ( $status < 500 && ! in_array( $status, self::TRACKED_4XX_STATUSES, true ) ) {
			return;
		}

		if ( ! $this->consume_rate_cap() ) {
			return;
		}

		$this->ajax_reported = true;
		$action              = $this->resolve_ajax_action();
		$detail              = '';
		$metadata            = $this->ajax_metadata( $action, $status );

		if ( $is_wp_error ) {
			$code   = (string) $message->get_error_code();
			$detail = (string) $message->get_error_message();
			if ( '' !== $code ) {
				$metadata['error_code'] = substr( $code, 0, 100 );
			}
		} elseif ( is_string( $message ) ) {
			$detail = $message;
		}

		$detail = trim( wp_strip_all_tags( $detail ) );
		$detail = '' !== $detail ? substr( Redactor::mask_credentials( $detail ), 0, 500 ) : '';

		$summary = sprintf(
			'AJAX action %s failed (HTTP %d)%s',
			'' !== $action ? $action : '(unknown)',
			$status,
			'' !== $detail ? ': ' . $detail : ''
		);

		$this->sink->dispatch(
			ErrorPayload::create(
				'ajax_error',
				$status >= 500 ? 'error' : ( 429 === $status ? 'warning' : 'notice' ),
				$summary,
				null,
				null,
				null,
				$metadata
			)
		);
	}

	/**
	 * Extracts an integer HTTP status code from a REST response or WP_Error.
	 *
	 * @param mixed $result REST dispatch result.
	 *
	 * @return int|null
	 */
	private function extract_status_code( mixed $result ): ?int {
		if ( is_object( $result ) && method_exists( $result, 'get_status' ) ) {
			return (int) $result->get_status();
		}

		if ( $result instanceof WP_Error ) {
			$data = $result->get_error_data();
			if ( is_array( $data ) && isset( $data['status'] ) && is_numeric( $data['status'] ) ) {
				return (int) $data['status'];
			}

			return 500;
		}

		return null;
	}

	/**
	 * Checks whether a REST status code should be captured (`>= 500` or tracked `4xx`, excluding `404` by default).
	 *
	 * @param int $status HTTP status code.
	 *
	 * @return bool
	 */
	private function should_track_rest_status( int $status ): bool {
		if ( $status >= 500 ) {
			return true;
		}

		$tracked_4xx = self::TRACKED_4XX_STATUSES;
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'netivo_action_logger_tracked_rest_4xx_statuses', self::TRACKED_4XX_STATUSES );
			if ( is_array( $filtered ) ) {
				$tracked_4xx = array_map( 'intval', $filtered );
			}
		}

		return in_array( $status, $tracked_4xx, true );
	}

	/**
	 * Checks whether `$route` matches any configured ignore prefix.
	 *
	 * @param string $route Normalized REST route.
	 *
	 * @return bool
	 */
	private function is_ignored_route( string $route ): bool {
		if ( ! function_exists( 'apply_filters' ) ) {
			return false;
		}

		$ignored = apply_filters( 'netivo_action_logger_ignored_rest_routes', [] );
		if ( ! is_array( $ignored ) ) {
			return false;
		}

		foreach ( $ignored as $prefix ) {
			if ( is_string( $prefix ) && '' !== $prefix && str_starts_with( $route, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Extracts `[error_code, redacted_message]` from a REST response object or WP_Error.
	 *
	 * @param mixed $result REST dispatch result.
	 *
	 * @return array{0: string, 1: string}
	 */
	private function extract_error_details( mixed $result ): array {
		if ( $result instanceof WP_Error ) {
			$code = (string) $result->get_error_code();
			$msg  = substr( Redactor::mask_credentials( trim( (string) $result->get_error_message() ) ), 0, 500 );

			return [ $code, $msg ];
		}

		if ( is_object( $result ) && method_exists( $result, 'get_data' ) ) {
			$data = $result->get_data();
			if ( is_array( $data ) ) {
				$code = isset( $data['code'] ) && is_string( $data['code'] ) ? $data['code'] : '';
				$raw  = isset( $data['message'] ) && is_string( $data['message'] ) ? $data['message'] : '';
				$msg  = '' !== $raw ? substr( Redactor::mask_credentials( trim( $raw ) ), 0, 500 ) : '';

				return [ $code, $msg ];
			}
		}

		return [ '', '' ];
	}

	/**
	 * Resolves the REST route without exposing raw query string parameters.
	 *
	 * @param mixed $request WP_REST_Request instance, if supplied.
	 *
	 * @return string
	 */
	private function extract_rest_route( mixed $request ): string {
		if ( is_object( $request ) && method_exists( $request, 'get_route' ) ) {
			$route = (string) $request->get_route();
			if ( '' !== $route ) {
				return $route;
			}
		}

		return self::sanitized_request_uri();
	}

	/**
	 * Resolves the uppercase HTTP method for a REST request.
	 *
	 * @param mixed $request WP_REST_Request instance, if supplied.
	 *
	 * @return string
	 */
	private function extract_rest_method( mixed $request ): string {
		if ( is_object( $request ) && method_exists( $request, 'get_method' ) ) {
			$method = strtoupper( (string) $request->get_method() );
			if ( '' !== $method ) {
				return substr( $method, 0, 16 );
			}
		}

		return self::sanitized_request_method();
	}

	/**
	 * Builds metadata for AJAX failure payloads.
	 *
	 * @param string $action Sanitized AJAX action slug.
	 * @param int    $status HTTP status code.
	 *
	 * @return array<string, mixed>
	 */
	private function ajax_metadata( string $action, int $status ): array {
		$metadata = [
			'status_code'     => $status,
			'request_uri'     => self::sanitized_request_uri(),
			'request_method'  => self::sanitized_request_method(),
			'request_context' => 'ajax',
		];

		if ( '' !== $action ) {
			$metadata['ajax_action'] = substr( $action, 0, 150 );
		}

		return $metadata;
	}

	/**
	 * Reads only the `action` slug for the active `admin-ajax.php` request.
	 *
	 * @return string
	 */
	private function resolve_ajax_action(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only observation of AJAX action slug; sanitized immediately below.
		$raw = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? $_REQUEST['action'] : '';
		if ( '' === $raw ) {
			return '';
		}
		if ( function_exists( 'wp_unslash' ) ) {
			$raw = wp_unslash( $raw );
		}

		return function_exists( 'sanitize_key' ) ? sanitize_key( $raw ) : (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( $raw ) );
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
	 * Evaluates `wp_doing_ajax()` safely across minimal runtime or test contexts.
	 *
	 * @return bool
	 */
	private static function is_doing_ajax(): bool {
		if ( ! function_exists( 'wp_doing_ajax' ) ) {
			return false;
		}

		try {
			return (bool) wp_doing_ajax();
		} catch ( Throwable $e ) {
			unset( $e );

			return false;
		}
	}

	/**
	 * Returns REQUEST_URI stripped of scheme/host/query/fragment.
	 *
	 * @return string
	 */
	private static function sanitized_request_uri(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized immediately below.
		$raw_uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '/';
		if ( function_exists( 'wp_unslash' ) ) {
			$raw_uri = wp_unslash( $raw_uri );
		}
		$path = explode( '?', $raw_uri, 2 )[0];
		$path = explode( '#', $path, 2 )[0];
		$path = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://[^/]*#i', '', $path );

		return substr( '' === $path ? '/' : $path, 0, 500 );
	}

	/**
	 * Returns sanitized HTTP method string.
	 *
	 * @return string
	 */
	private static function sanitized_request_method(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Normalized below.
		$raw_method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : 'GET';
		$method     = (string) preg_replace( '/[^A-Z]/', '', $raw_method );

		return substr( '' === $method ? 'GET' : $method, 0, 16 );
	}
}
