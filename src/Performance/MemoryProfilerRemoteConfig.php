<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Performance;

use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\Transport\Client;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class MemoryProfilerRemoteConfig
 *
 * Caches the site's remote memory profiler mode (`off`, `on_pressure`, `debug_window`)
 * fetched from the dashboard (`GET /api/v1/ingest/memory-profiler-config`). Refreshed
 * twice daily by WP-Cron and asynchronously when any API response advertises a changed
 * `X-Netivo-Memory-Config-Version` header.
 */
class MemoryProfilerRemoteConfig {

	/**
	 * WP-Cron hook refreshing the cached memory profiler policy.
	 */
	public const HOOK = 'nt_action_logger_refresh_memory_config';

	/**
	 * Action fired by Transport\Client when the API sends a memory config version header.
	 */
	public const VERSION_SIGNAL_HOOK = 'netivo_action_logger_memory_config_version';

	/**
	 * Autoloaded option storing the cached memory profiler settings.
	 */
	public const OPTION = 'nt_action_logger_memory_config';

	/**
	 * Short transient rate-limiting background sync triggers per version change (seconds).
	 */
	public const SYNC_DEBOUNCE_TRANSIENT = 'nt_action_logger_mem_sync_lock';

	/**
	 * Request contexts accepted by the profiler filter.
	 *
	 * @var string[]
	 */
	private const ALLOWED_CONTEXTS = [ 'front', 'admin', 'rest', 'ajax', 'cron', 'cli' ];

	/**
	 * MemoryProfilerRemoteConfig constructor.
	 *
	 * @param Client $client Ingestion API client.
	 */
	public function __construct( private readonly Client $client ) {
	}

	/**
	 * Attaches cron and out-of-band refresh hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::HOOK, [ $this, 'run' ] );
		add_action( self::VERSION_SIGNAL_HOOK, [ $this, 'maybe_schedule_refresh_for_version' ] );
	}

	/**
	 * Schedules the twice-daily refresh when not already scheduled.
	 *
	 * @return void
	 */
	public function schedule(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + ( 2 * MINUTE_IN_SECONDS ), 'twicedaily', self::HOOK );
		}
	}

	/**
	 * Removes the scheduled refresh.
	 *
	 * @return void
	 */
	public function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Triggers a single async refresh when the API advertises a different policy version.
	 *
	 * @param string $version Remote policy version hash.
	 *
	 * @return void
	 */
	public function maybe_schedule_refresh_for_version( string $version ): void {
		try {
			$version = trim( $version );
			if ( '' === $version || $version === $this->stored()['version'] ) {
				return;
			}
			if ( false !== get_transient( self::SYNC_DEBOUNCE_TRANSIENT ) ) {
				return;
			}
			set_transient( self::SYNC_DEBOUNCE_TRANSIENT, $version, MINUTE_IN_SECONDS );
			wp_schedule_single_event( time(), self::HOOK );
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Cron callback; never throws.
	 *
	 * @return void
	 */
	public function run(): void {
		try {
			$this->refresh();
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Fetches memory profiler settings from the API and persists them.
	 *
	 * Network/server errors preserve the last known settings; 401/403/404 revert
	 * to safe defaults (`off`).
	 *
	 * @return bool Whether fresh settings were stored.
	 */
	public function refresh(): bool {
		$stored   = $this->stored();
		$response = $this->client->fetch_memory_profiler_config();
		$now      = time();
		$status   = $response['status'];
		$body     = $response['body'];

		if ( 200 === $status && is_array( $body ) && $this->is_valid( $body ) ) {
			$expires_at = 0;
			if ( isset( $body['expires_at'] ) && is_string( $body['expires_at'] ) && '' !== trim( $body['expires_at'] ) ) {
				$parsed_ts  = strtotime( $body['expires_at'] );
				$expires_at = false === $parsed_ts ? 0 : $parsed_ts;
			}

			$context_filter = self::normalize_contexts( $body['context_filter'] ?? [] );
			$url_pattern    = self::normalize_url_pattern( $body['url_pattern'] ?? '' );

			$this->save(
				[
					'version'           => (string) $body['version'],
					'mode'              => (string) $body['mode'],
					'threshold_percent' => max( 40, min( 99, (int) $body['threshold_percent'] ) ),
					'context_filter'    => $context_filter,
					'url_pattern'       => $url_pattern,
					'expires_at'        => $expires_at,
					'fetched_at'        => $now,
					'last_attempt_at'   => $now,
					'last_error'        => '',
				]
			);

			return true;
		}

		$error = '' !== $response['error'] ? $response['error'] : sprintf( 'Unexpected API response (HTTP %d).', $status );
		if ( in_array( $status, [ 401, 403, 404 ], true ) ) {
			$stored['version']           = '';
			$stored['mode']              = 'off';
			$stored['threshold_percent'] = Config::DEFAULT_MEMORY_PROFILER_THRESHOLD_PERCENT;
			$stored['context_filter']    = [];
			$stored['url_pattern']       = '';
			$stored['expires_at']        = 0;
		}
		$stored['last_attempt_at'] = $now;
		$stored['last_error']      = $error;
		$this->save( $stored );

		return false;
	}

	/**
	 * Returns cached memory profiler settings normalized with safe defaults.
	 *
	 * @return array{version: string, mode: string, threshold_percent: int, context_filter: string[], url_pattern: string, expires_at: int, fetched_at: int, last_attempt_at: int, last_error: string}
	 */
	public function stored(): array {
		return self::read_option();
	}

	/**
	 * Reads the autoloaded option without requiring a Client instance (safe during early bootstrap).
	 *
	 * @return array{version: string, mode: string, threshold_percent: int, context_filter: string[], url_pattern: string, expires_at: int, fetched_at: int, last_attempt_at: int, last_error: string}
	 */
	public static function read_option(): array {
		if ( ! function_exists( 'get_option' ) ) {
			return self::default_values();
		}

		$value = get_option( self::OPTION, [] );
		$value = is_array( $value ) ? $value : [];

		$mode = isset( $value['mode'] ) && is_string( $value['mode'] ) && in_array( $value['mode'], Config::MEMORY_PROFILER_MODES, true )
			? $value['mode']
			: 'off';

		$threshold = isset( $value['threshold_percent'] ) && is_numeric( $value['threshold_percent'] )
			? max( 40, min( 99, (int) $value['threshold_percent'] ) )
			: Config::DEFAULT_MEMORY_PROFILER_THRESHOLD_PERCENT;

		return [
			'version'           => isset( $value['version'] ) && is_string( $value['version'] ) ? $value['version'] : '',
			'mode'              => $mode,
			'threshold_percent' => $threshold,
			'context_filter'    => self::normalize_contexts( $value['context_filter'] ?? [] ),
			'url_pattern'       => self::normalize_url_pattern( $value['url_pattern'] ?? '' ),
			'expires_at'        => isset( $value['expires_at'] ) && is_numeric( $value['expires_at'] ) ? max( 0, (int) $value['expires_at'] ) : 0,
			'fetched_at'        => isset( $value['fetched_at'] ) && is_numeric( $value['fetched_at'] ) ? (int) $value['fetched_at'] : 0,
			'last_attempt_at'   => isset( $value['last_attempt_at'] ) && is_numeric( $value['last_attempt_at'] ) ? (int) $value['last_attempt_at'] : 0,
			'last_error'        => isset( $value['last_error'] ) && is_string( $value['last_error'] ) ? $value['last_error'] : '',
		];
	}

	/**
	 * Removes the cached policy.
	 *
	 * @return void
	 */
	public function clear(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Default normalized settings array.
	 *
	 * @return array{version: string, mode: string, threshold_percent: int, context_filter: string[], url_pattern: string, expires_at: int, fetched_at: int, last_attempt_at: int, last_error: string}
	 */
	private static function default_values(): array {
		return [
			'version'           => '',
			'mode'              => 'off',
			'threshold_percent' => Config::DEFAULT_MEMORY_PROFILER_THRESHOLD_PERCENT,
			'context_filter'    => [],
			'url_pattern'       => '',
			'expires_at'        => 0,
			'fetched_at'        => 0,
			'last_attempt_at'   => 0,
			'last_error'        => '',
		];
	}

	/**
	 * Normalizes a list of request contexts into canonical allowed values.
	 *
	 * @param mixed $raw Raw context filter value.
	 *
	 * @return string[]
	 */
	private static function normalize_contexts( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return [];
		}

		$selected = [];
		foreach ( $raw as $item ) {
			if ( is_string( $item ) && in_array( $item, self::ALLOWED_CONTEXTS, true ) ) {
				$selected[ $item ] = true;
			}
		}

		$ordered = [];
		foreach ( self::ALLOWED_CONTEXTS as $ctx ) {
			if ( isset( $selected[ $ctx ] ) ) {
				$ordered[] = $ctx;
			}
		}

		return $ordered;
	}

	/**
	 * Normalizes an optional URL targeting pattern.
	 *
	 * @param mixed $raw Raw URL pattern value.
	 *
	 * @return string
	 */
	private static function normalize_url_pattern( mixed $raw ): string {
		if ( ! is_string( $raw ) ) {
			return '';
		}

		return substr( trim( $raw ), 0, 200 );
	}

	/**
	 * Validates the API response shape.
	 *
	 * @param array<mixed> $body Decoded response body.
	 *
	 * @return bool
	 */
	private function is_valid( array $body ): bool {
		return isset(
			$body['version'],
			$body['mode'],
			$body['threshold_percent']
		)
			&& is_string( $body['version'] )
			&& '' !== $body['version']
			&& is_string( $body['mode'] )
			&& in_array( $body['mode'], Config::MEMORY_PROFILER_MODES, true )
			&& is_numeric( $body['threshold_percent'] );
	}

	/**
	 * Persists the settings as an autoloaded option.
	 *
	 * @param array<string, mixed> $value Settings to store.
	 *
	 * @return void
	 */
	private function save( array $value ): void {
		update_option( self::OPTION, $value, true );
	}
}
