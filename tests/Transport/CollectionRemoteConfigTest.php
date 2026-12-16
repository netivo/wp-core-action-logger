<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Transport;

use Brain\Monkey\Functions;
use Mockery;
use Netivo\Module\ActionLogger\Tests\TestCase;
use Netivo\Module\ActionLogger\Transport\Client;
use Netivo\Module\ActionLogger\Transport\CollectionRemoteConfig;

final class CollectionRemoteConfigTest extends TestCase {
	/** @var array<string, mixed> */
	private array $options = [];

	protected function setUp(): void {
		parent::setUp();
		$this->options = [];
		Functions\when( 'get_option' )->alias( fn ( string $name, mixed $default = false ): mixed => $this->options[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( string $name, mixed $value ): bool {
				$this->options[ $name ] = $value;

				return true;
			}
		);
	}

	/**
	 * @param array{status: int, body: array<mixed>|null, error: string} $response Client response.
	 */
	private function remote( array $response ): CollectionRemoteConfig {
		$client = Mockery::mock( Client::class );
		$client->shouldReceive( 'fetch_collection_config' )->andReturn( $response );

		return new CollectionRemoteConfig( $client );
	}

	public function test_returns_safe_full_defaults_before_first_refresh(): void {
		$stored = $this->remote( [ 'status' => 0, 'body' => null, 'error' => '' ] )->stored();

		self::assertSame( '', $stored['version'] );
		self::assertSame( 'all', $stored['wc_stock_changes'] );
		self::assertSame( 'all', $stored['wc_order_status_changes'] );
		self::assertSame( [], $stored['excluded_roles'] );
		self::assertSame( [], $stored['excluded_contexts'] );
		self::assertSame( [], $stored['disabled_categories'] );
		self::assertSame( [], $stored['disabled_actions'] );
	}

	public function test_stores_valid_collection_policy(): void {
		$remote = $this->remote(
			[
				'status' => 200,
				'body'   => [
					'version'                 => 'abcdef0123456789',
					'wc_stock_changes'        => 'manual_only',
					'wc_order_status_changes' => 'off',
					'excluded_roles'          => [ 'Customer', 'subscriber' ],
					'excluded_contexts'       => [ 'cron', 'invalid_ctx' ],
					'disabled_categories'     => [ 'content', 'unknown' ],
					'disabled_actions'        => [ 'post_updated' ],
				],
				'error'  => '',
			]
		);

		self::assertTrue( $remote->refresh() );
		$stored = $remote->stored();
		self::assertSame( 'abcdef0123456789', $stored['version'] );
		self::assertSame( 'manual_only', $stored['wc_stock_changes'] );
		self::assertSame( 'off', $stored['wc_order_status_changes'] );
		self::assertSame( [ 'customer', 'subscriber' ], $stored['excluded_roles'] );
		self::assertSame( [ 'cron' ], $stored['excluded_contexts'] );
		self::assertSame( [ 'content' ], $stored['disabled_categories'] );
		self::assertSame( [ 'post_updated' ], $stored['disabled_actions'] );
		self::assertGreaterThan( 0, $stored['fetched_at'] );
	}

	public function test_network_error_preserves_cached_policy_and_auth_error_resets(): void {
		$this->options[ CollectionRemoteConfig::OPTION ] = [
			'version'                 => 'v1',
			'wc_stock_changes'        => 'manual_only',
			'wc_order_status_changes' => 'manual_only',
			'excluded_roles'          => [ 'customer' ],
			'excluded_contexts'       => [],
			'disabled_categories'     => [],
			'disabled_actions'        => [],
		];

		$network_err = $this->remote( [ 'status' => 0, 'body' => null, 'error' => 'Timed out' ] );
		self::assertFalse( $network_err->refresh() );
		self::assertSame( 'manual_only', $network_err->stored()['wc_stock_changes'] );
		self::assertSame( 'Timed out', $network_err->stored()['last_error'] );

		$auth_err = $this->remote( [ 'status' => 401, 'body' => null, 'error' => '' ] );
		self::assertFalse( $auth_err->refresh() );
		self::assertSame( 'all', $auth_err->stored()['wc_stock_changes'] );
		self::assertSame( [], $auth_err->stored()['excluded_roles'] );
	}

	public function test_schedules_immediate_refresh_once_when_version_changes(): void {
		$this->options[ CollectionRemoteConfig::OPTION ] = [ 'version' => 'old-version' ];
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\expect( 'set_transient' )->once()->with( CollectionRemoteConfig::SYNC_DEBOUNCE_TRANSIENT, 'new-version', MINUTE_IN_SECONDS );
		Functions\expect( 'wp_schedule_single_event' )->once()->with( Mockery::type( 'int' ), CollectionRemoteConfig::HOOK );

		$remote = $this->remote( [ 'status' => 0, 'body' => null, 'error' => '' ] );
		$remote->maybe_schedule_refresh_for_version( 'old-version' );
		$remote->maybe_schedule_refresh_for_version( 'new-version' );
	}
}
