<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Vitals;

use Netivo\Module\ActionLogger\Transport\Client;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class RemoteConfig
 *
 * Caches the site's Web Vitals settings (public beacon key, sample rate,
 * enabled flag) managed in the dashboard. The API is only called from a
 * twice-daily WP-Cron event or WP-CLI, never while rendering a page: until
 * the first successful refresh the collector simply does not load.
 */
class RemoteConfig {

	/**
	 * WP-Cron hook refreshing the cached settings.
	 */
	public const HOOK = 'nt_action_logger_refresh_vitals_config';

	/**
	 * Option storing the cached settings (autoloaded: read on every front-end page).
	 */
	public const OPTION = 'nt_action_logger_vitals_config';

	/**
	 * Public key format issued by the dashboard.
	 */
	private const PUBLIC_KEY_PATTERN = '/^nt_pub_[0-9a-f]{32}$/';

	/**
	 * RemoteConfig constructor.
	 *
	 * @param Client $client Ingestion API client.
	 */
	public function __construct( private readonly Client $client ) {
	}

	/**
	 * Attaches the cron callback.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::HOOK, [ $this, 'run' ] );
	}

	/**
	 * Schedules the twice-daily refresh; the first run happens a minute after activation.
	 *
	 * @return void
	 */
	public function schedule(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'twicedaily', self::HOOK );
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
	 * Fetches the settings from the API and stores them.
	 *
	 * A network or server error keeps the previous settings (stale data is
	 * better than switching measurement off during an API outage); an auth or
	 * not-found answer disables the collector until the next successful refresh.
	 *
	 * @return bool Whether fresh settings were stored.
	 */
	public function refresh(): bool {
		$stored   = $this->stored();
		$response = $this->client->fetch_vitals_config();
		$now      = time();
		$status   = $response['status'];
		$body     = $response['body'];

		if ( 200 === $status && is_array( $body ) && $this->is_valid( $body ) ) {
			$this->save(
				[
					'enabled'           => (bool) $body['enabled'],
					'capture_js_errors' => ! empty( $body['capture_js_errors'] ),
					'public_key'        => (string) $body['public_key'],
					'sample_rate'       => max( 0.0, min( 1.0, (float) $body['sample_rate'] ) ),
					'fetched_at'        => $now,
					'last_attempt_at'   => $now,
					'last_error'        => '',
				]
			);

			return true;
		}

		$error = '' !== $response['error'] ? $response['error'] : sprintf( 'Unexpected API response (HTTP %d).', $status );
		if ( in_array( $status, [ 401, 403, 404 ], true ) ) {
			$stored['enabled'] = false;
		}
		$stored['last_attempt_at'] = $now;
		$stored['last_error']      = $error;
		$this->save( $stored );

		return false;
	}

	/**
	 * Settings the collector needs, or null when it must not load.
	 *
	 * @return array{public_key: string, sample_rate: float, capture_js_errors: bool}|null
	 */
	public function active(): ?array {
		$stored = $this->stored();
		if ( true !== $stored['enabled'] || 1 !== preg_match( self::PUBLIC_KEY_PATTERN, $stored['public_key'] ) ) {
			return null;
		}

		return [
			'public_key'        => $stored['public_key'],
			'sample_rate'       => $stored['sample_rate'],
			'capture_js_errors' => $stored['capture_js_errors'],
		];
	}

	/**
	 * Cached settings with defaults, for the status page and CLI.
	 *
	 * @return array{enabled: bool, capture_js_errors: bool, public_key: string, sample_rate: float, fetched_at: int, last_attempt_at: int, last_error: string}
	 */
	public function stored(): array {
		$value = get_option( self::OPTION, [] );
		$value = is_array( $value ) ? $value : [];

		return [
			'enabled'           => isset( $value['enabled'] ) && true === $value['enabled'],
			'capture_js_errors' => isset( $value['capture_js_errors'] ) && true === $value['capture_js_errors'],
			'public_key'        => isset( $value['public_key'] ) && is_string( $value['public_key'] ) ? $value['public_key'] : '',
			'sample_rate'       => isset( $value['sample_rate'] ) && is_numeric( $value['sample_rate'] ) ? (float) $value['sample_rate'] : 1.0,
			'fetched_at'        => isset( $value['fetched_at'] ) ? (int) $value['fetched_at'] : 0,
			'last_attempt_at'   => isset( $value['last_attempt_at'] ) ? (int) $value['last_attempt_at'] : 0,
			'last_error'        => isset( $value['last_error'] ) && is_string( $value['last_error'] ) ? $value['last_error'] : '',
		];
	}

	/**
	 * Removes the cached settings (used when the module is disabled).
	 *
	 * @return void
	 */
	public function clear(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Validates the API answer shape.
	 *
	 * @param array<mixed> $body Decoded response body.
	 *
	 * @return bool
	 */
	private function is_valid( array $body ): bool {
		return isset( $body['enabled'], $body['public_key'], $body['sample_rate'] )
			&& is_bool( $body['enabled'] )
			&& is_string( $body['public_key'] )
			&& 1 === preg_match( self::PUBLIC_KEY_PATTERN, $body['public_key'] )
			&& is_numeric( $body['sample_rate'] );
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
