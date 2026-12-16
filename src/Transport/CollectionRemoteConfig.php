<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Transport;

use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\Payload\EventPayload;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class CollectionRemoteConfig
 *
 * Caches the site's event collection granularity policy fetched from the dashboard
 * (`GET /api/v1/ingest/collection-config`). Refreshed twice daily by WP-Cron and
 * asynchronously when `/ingest` reports a changed `X-Netivo-Collection-Config-Version`.
 */
class CollectionRemoteConfig {

	/**
	 * WP-Cron hook refreshing the cached collection policy.
	 */
	public const HOOK = 'nt_action_logger_refresh_collection_config';

	/**
	 * Action fired by Transport\Client when the API sends a collection config version header.
	 */
	public const VERSION_SIGNAL_HOOK = 'netivo_action_logger_collection_config_version';

	/**
	 * Autoloaded option storing the cached collection settings.
	 */
	public const OPTION = 'nt_action_logger_collection_config';

	/**
	 * Short transient rate-limiting background sync triggers per version change (seconds).
	 */
	public const SYNC_DEBOUNCE_TRANSIENT = 'nt_action_logger_col_sync_lock';

	/**
	 * CollectionRemoteConfig constructor.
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
	 * Fetches collection settings from the API and persists them.
	 *
	 * Network/server errors preserve the last known settings; 401/403/404 revert
	 * to safe defaults (`Full audit`).
	 *
	 * @return bool Whether fresh settings were stored.
	 */
	public function refresh(): bool {
		$stored   = $this->stored();
		$response = $this->client->fetch_collection_config();
		$now      = time();
		$status   = $response['status'];
		$body     = $response['body'];

		if ( 200 === $status && is_array( $body ) && $this->is_valid( $body ) ) {
			$this->save(
				[
					'version'                 => (string) $body['version'],
					'wc_stock_changes'        => (string) $body['wc_stock_changes'],
					'wc_order_status_changes' => (string) $body['wc_order_status_changes'],
					'excluded_roles'          => $this->normalize_strings( $body['excluded_roles'], true ),
					'excluded_contexts'       => $this->normalize_strings( $body['excluded_contexts'], true, Config::EXCLUDABLE_CONTEXTS ),
					'disabled_categories'     => $this->normalize_strings( $body['disabled_categories'], true, EventPayload::CATEGORIES ),
					'disabled_actions'        => $this->normalize_strings( $body['disabled_actions'], false ),
					'fetched_at'              => $now,
					'last_attempt_at'         => $now,
					'last_error'              => '',
				]
			);

			return true;
		}

		$error = '' !== $response['error'] ? $response['error'] : sprintf( 'Unexpected API response (HTTP %d).', $status );
		if ( in_array( $status, [ 401, 403, 404 ], true ) ) {
			$stored['version']                 = '';
			$stored['wc_stock_changes']        = 'all';
			$stored['wc_order_status_changes'] = 'all';
			$stored['excluded_roles']          = [];
			$stored['excluded_contexts']       = [];
			$stored['disabled_categories']     = [];
			$stored['disabled_actions']        = [];
		}
		$stored['last_attempt_at'] = $now;
		$stored['last_error']      = $error;
		$this->save( $stored );

		return false;
	}

	/**
	 * Returns cached collection settings normalized with safe defaults.
	 *
	 * @return array{version: string, wc_stock_changes: string, wc_order_status_changes: string, excluded_roles: string[], excluded_contexts: string[], disabled_categories: string[], disabled_actions: string[], fetched_at: int, last_attempt_at: int, last_error: string}
	 */
	public function stored(): array {
		$value = get_option( self::OPTION, [] );
		$value = is_array( $value ) ? $value : [];

		$stock_mode = isset( $value['wc_stock_changes'] ) && is_string( $value['wc_stock_changes'] ) && in_array( $value['wc_stock_changes'], Config::WC_COLLECTION_MODES, true )
			? $value['wc_stock_changes']
			: 'all';
		$order_mode = isset( $value['wc_order_status_changes'] ) && is_string( $value['wc_order_status_changes'] ) && in_array( $value['wc_order_status_changes'], Config::WC_COLLECTION_MODES, true )
			? $value['wc_order_status_changes']
			: 'all';

		return [
			'version'                 => isset( $value['version'] ) && is_string( $value['version'] ) ? $value['version'] : '',
			'wc_stock_changes'        => $stock_mode,
			'wc_order_status_changes' => $order_mode,
			'excluded_roles'          => $this->normalize_strings( $value['excluded_roles'] ?? [], true ),
			'excluded_contexts'       => $this->normalize_strings( $value['excluded_contexts'] ?? [], true, Config::EXCLUDABLE_CONTEXTS ),
			'disabled_categories'     => $this->normalize_strings( $value['disabled_categories'] ?? [], true, EventPayload::CATEGORIES ),
			'disabled_actions'        => $this->normalize_strings( $value['disabled_actions'] ?? [], false ),
			'fetched_at'              => isset( $value['fetched_at'] ) ? (int) $value['fetched_at'] : 0,
			'last_attempt_at'         => isset( $value['last_attempt_at'] ) ? (int) $value['last_attempt_at'] : 0,
			'last_error'              => isset( $value['last_error'] ) && is_string( $value['last_error'] ) ? $value['last_error'] : '',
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
	 * Validates the API response shape.
	 *
	 * @param array<mixed> $body Decoded response body.
	 *
	 * @return bool
	 */
	private function is_valid( array $body ): bool {
		return isset(
			$body['version'],
			$body['wc_stock_changes'],
			$body['wc_order_status_changes'],
			$body['excluded_roles'],
			$body['excluded_contexts'],
			$body['disabled_categories'],
			$body['disabled_actions']
		)
			&& is_string( $body['version'] )
			&& '' !== $body['version']
			&& is_string( $body['wc_stock_changes'] )
			&& in_array( $body['wc_stock_changes'], Config::WC_COLLECTION_MODES, true )
			&& is_string( $body['wc_order_status_changes'] )
			&& in_array( $body['wc_order_status_changes'], Config::WC_COLLECTION_MODES, true )
			&& is_array( $body['excluded_roles'] )
			&& is_array( $body['excluded_contexts'] )
			&& is_array( $body['disabled_categories'] )
			&& is_array( $body['disabled_actions'] );
	}

	/**
	 * Filters and deduplicates a list of strings.
	 *
	 * @param mixed         $raw       Raw array value.
	 * @param bool          $lowercase Whether to lowercase entries.
	 * @param string[]|null $allowed   Optional allowlist.
	 *
	 * @return string[]
	 */
	private function normalize_strings( mixed $raw, bool $lowercase, ?array $allowed = null ): array {
		if ( ! is_array( $raw ) ) {
			return [];
		}

		$result = [];
		foreach ( $raw as $item ) {
			if ( ! is_string( $item ) ) {
				continue;
			}
			$clean = $lowercase ? strtolower( trim( $item ) ) : trim( $item );
			if ( '' === $clean || ( null !== $allowed && ! in_array( $clean, $allowed, true ) ) ) {
				continue;
			}
			$result[ $clean ] = $clean;
		}

		return array_values( $result );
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
