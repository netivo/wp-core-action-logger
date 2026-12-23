<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Listeners;

use Netivo\Module\ActionLogger\Payload\Redactor;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class HttpFailureListener
 *
 * Captures failing outbound WordPress HTTP API calls (`WP_Error`, HTTP >= 500,
 * or 429 rate-limits). Immediately skips calls targeting the configured Action
 * Logger API origin to prevent recursive failure loops, strips query strings,
 * and caps events to at most 10 per 5 minutes.
 */
class HttpFailureListener extends AbstractListener {

	/**
	 * Transient tracking recent outbound HTTP failure events for client-side throttling.
	 */
	public const RATE_CAP_TRANSIENT = 'nt_action_logger_http_fail_cap';

	/**
	 * Maximum HTTP failure events recorded per 5-minute window.
	 */
	public const RATE_CAP_LIMIT = 10;

	/**
	 * Rate-limit window in seconds (5 minutes).
	 */
	private const RATE_CAP_WINDOW_SECONDS = 300;

	/**
	 * Failure count inside the sliding window that escalates 5xx/WP_Error events to `critical`.
	 */
	private const ESCALATION_THRESHOLD = 5;

	/**
	 * Maximum entity title length.
	 */
	private const MAX_TITLE_LENGTH = 250;

	/**
	 * Request start timestamps keyed by raw URL (`microtime(true)`).
	 *
	 * @var array<string, float>
	 */
	private array $started = [];

	/**
	 * Deduplication set for `(host|path|code)` inside the current PHP request.
	 *
	 * @var array<string, true>
	 */
	private array $seen_in_request = [];

	/**
	 * Registers outbound HTTP timing and debug hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->observe( 'http_request_args', 'record_start', 10, 2 );
		$this->on( 'http_api_debug', 'http_completed', 10, 5 );
	}

	/**
	 * Records request start timestamp when `http_request_args` runs (filter value unchanged).
	 *
	 * @param mixed  $args Request arguments.
	 * @param string $url  Target URL.
	 *
	 * @return void
	 */
	public function record_start( mixed $args, string $url = '' ): void {
		unset( $args );
		if ( '' === $url || $this->is_self_url( $url ) ) {
			return;
		}
		if ( count( $this->started ) >= 50 ) {
			array_shift( $this->started );
		}
		$this->started[ $url ] = microtime( true );
	}

	/**
	 * Captures failed or 5xx/429 external HTTP requests from `http_api_debug`.
	 *
	 * @param mixed                $response    Response array or `WP_Error`.
	 * @param string               $context     WordPress HTTP debug context (`response`, etc.).
	 * @param string               $transport   Transport class name.
	 * @param array<string, mixed> $parsed_args Parsed request arguments.
	 * @param string               $url         Target request URL.
	 *
	 * @return void
	 */
	public function http_completed( mixed $response, string $context = '', string $transport = '', array $parsed_args = [], string $url = '' ): void {
		unset( $context, $transport );

		$started_at = $this->started[ $url ] ?? null;
		unset( $this->started[ $url ] );

		if ( '' === $url || $this->is_self_url( $url ) ) {
			return;
		}

		$is_error    = $response instanceof WP_Error;
		$status_code = $is_error ? 0 : (int) wp_remote_retrieve_response_code( $response );

		if ( ! $is_error && $status_code < 500 && 429 !== $status_code ) {
			return;
		}

		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( '' === $host ) {
			return;
		}

		$ignored = apply_filters( 'netivo_action_logger_ignored_http_hosts', [] );
		if ( is_array( $ignored ) && in_array( $host, array_map( 'strtolower', array_filter( $ignored, 'is_string' ) ), true ) ) {
			return;
		}

		$code_key = $is_error ? (string) $response->get_error_code() : (string) $status_code;
		$dedup    = $host . '|' . $path . '|' . $code_key;
		if ( isset( $this->seen_in_request[ $dedup ] ) ) {
			return;
		}

		$recent = (int) get_transient( self::RATE_CAP_TRANSIENT );
		if ( $recent >= self::RATE_CAP_LIMIT ) {
			return;
		}

		$next_count = $recent + 1;
		$this->seen_in_request[ $dedup ] = true;
		set_transient( self::RATE_CAP_TRANSIENT, $next_count, self::RATE_CAP_WINDOW_SECONDS );

		$method = isset( $parsed_args['method'] ) && is_string( $parsed_args['method'] )
			? strtoupper( $parsed_args['method'] )
			: 'GET';

		$error_message = $is_error
			? $this->truncate( Redactor::mask_credentials( sanitize_text_field( $response->get_error_message() ) ), 500 )
			: '';

		$title = $this->truncate( $host . ( '' !== $path ? $path : '/' ), self::MAX_TITLE_LENGTH );

		$metadata = [
			'method'      => $method,
			'host'        => $host,
			'path'        => '' !== $path ? $path : '/',
			'status_code' => $is_error ? null : $status_code,
			'context'     => $this->context(),
		];

		if ( $is_error ) {
			$metadata['wp_error_code'] = $code_key;
			$metadata['error_message'] = $error_message;
		}

		if ( null !== $started_at ) {
			$metadata['duration_ms'] = (int) round( ( microtime( true ) - $started_at ) * 1000 );
		}

		$severity = ( $is_error || $status_code >= 500 ) && $next_count >= self::ESCALATION_THRESHOLD ? 'critical' : 'warning';

		$this->log(
			'system',
			'http_request_failed',
			[
				'type'  => 'http',
				'title' => $title,
			],
			null,
			$metadata,
			$severity
		);
	}

	/**
	 * Checks whether `$url` points to Action Logger's own ingestion API to avoid feedback loops.
	 *
	 * @param string $url Outbound request URL.
	 *
	 * @return bool
	 */
	private function is_self_url( string $url ): bool {
		$api_base = rtrim( $this->config->endpoint(), '/' );
		$api_root = preg_replace( '#/ingest$#', '', $api_base );
		$targets  = array_filter( [ $api_root, $this->config->endpoint(), $this->config->errors_endpoint(), $this->config->health_endpoint() ] );

		foreach ( $targets as $target ) {
			if ( str_starts_with( $url, $target ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Truncates a string to `$max` UTF-8 characters.
	 *
	 * @param string $value Input string.
	 * @param int    $max   Maximum character length.
	 *
	 * @return string
	 */
	private function truncate( string $value, int $max ): string {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $value, 0, $max, 'UTF-8' );
		}

		return strlen( $value ) > $max ? substr( $value, 0, $max ) : $value;
	}
}
