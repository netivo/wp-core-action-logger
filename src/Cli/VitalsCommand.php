<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Cli;

use Netivo\Module\ActionLogger\Vitals\RemoteConfig;
use WP_CLI;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class VitalsCommand
 *
 * `wp action-logger vitals-config [--refresh]`: shows the cached Web Vitals
 * settings, optionally fetching them from the API first.
 */
final class VitalsCommand {

	/**
	 * VitalsCommand constructor.
	 *
	 * @param RemoteConfig $remote Cached dashboard settings.
	 */
	public function __construct( private readonly RemoteConfig $remote ) {
	}

	/**
	 * Registers the command with WP-CLI.
	 *
	 * @return void
	 */
	public function register(): void {
		if ( ! class_exists( WP_CLI::class ) ) {
			return;
		}

		WP_CLI::add_command( 'action-logger vitals-config', [ $this, 'vitals_config' ] );
	}

	/**
	 * Prints the cached Web Vitals settings.
	 *
	 * ## OPTIONS
	 *
	 * [--refresh]
	 * : Fetch the settings from the API before printing them.
	 *
	 * @param array<int, string>        $args       Positional arguments (unused).
	 * @param array<string, string|bool> $assoc_args Flags.
	 *
	 * @return void
	 */
	public function vitals_config( array $args = [], array $assoc_args = [] ): void {
		unset( $args );
		if ( ! empty( $assoc_args['refresh'] ) ) {
			if ( $this->remote->refresh() ) {
				WP_CLI::log( 'Web Vitals settings refreshed.' );
			} else {
				WP_CLI::warning( 'Refresh failed: ' . $this->remote->stored()['last_error'] );
			}
		}

		$stored = $this->remote->stored();
		WP_CLI::log( sprintf( 'Enabled:     %s', $stored['enabled'] ? 'yes' : 'no' ) );
		WP_CLI::log( sprintf( 'Public key:  %s', '' === $stored['public_key'] ? '—' : substr( $stored['public_key'], 0, 14 ) . '…' ) );
		WP_CLI::log( sprintf( 'Sample rate: %s%%', (string) round( $stored['sample_rate'] * 100, 2 ) ) );
		WP_CLI::log( sprintf( 'Fetched at:  %s', $stored['fetched_at'] > 0 ? gmdate( 'Y-m-d H:i:s', $stored['fetched_at'] ) . ' UTC' : 'never' ) );
		if ( '' !== $stored['last_error'] ) {
			WP_CLI::log( sprintf( 'Last error:  %s', $stored['last_error'] ) );
		}
	}
}
