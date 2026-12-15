<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Vitals;

use Brain\Monkey\Functions;
use Mockery;
use Netivo\Module\ActionLogger\Tests\TestCase;
use Netivo\Module\ActionLogger\Transport\Client;
use Netivo\Module\ActionLogger\Vitals\RemoteConfig;

final class RemoteConfigTest extends TestCase {
	private const PUBLIC_KEY = 'nt_pub_0123456789abcdef0123456789abcdef';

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
	 * @param array{status: int, body: array<mixed>|null, error: string} $response Client answer.
	 */
	private function remote( array $response ): RemoteConfig {
		$client = Mockery::mock( Client::class );
		$client->shouldReceive( 'fetch_vitals_config' )->andReturn( $response );

		return new RemoteConfig( $client );
	}

	public function test_is_inactive_before_the_first_refresh(): void {
		self::assertNull( $this->remote( [ 'status' => 0, 'body' => null, 'error' => '' ] )->active() );
	}

	public function test_stores_valid_settings(): void {
		$remote = $this->remote(
			[
				'status' => 200,
				'body'   => [ 'enabled' => true, 'public_key' => self::PUBLIC_KEY, 'sample_rate' => 0.5 ],
				'error'  => '',
			]
		);

		self::assertTrue( $remote->refresh() );
		self::assertSame(
			[
				'public_key'        => self::PUBLIC_KEY,
				'sample_rate'       => 0.5,
				'capture_js_errors' => false,
			],
			$remote->active()
		);
		self::assertGreaterThan( 0, $remote->stored()['fetched_at'] );
	}

	public function test_dashboard_can_disable_the_collector(): void {
		$remote = $this->remote(
			[
				'status' => 200,
				'body'   => [ 'enabled' => false, 'public_key' => self::PUBLIC_KEY, 'sample_rate' => 1 ],
				'error'  => '',
			]
		);

		self::assertTrue( $remote->refresh() );
		self::assertNull( $remote->active() );
	}

	public function test_rejects_malformed_answers(): void {
		$remote = $this->remote(
			[
				'status' => 200,
				'body'   => [ 'enabled' => true, 'public_key' => 'nt_live_0123', 'sample_rate' => 1 ],
				'error'  => '',
			]
		);

		self::assertFalse( $remote->refresh() );
		self::assertNull( $remote->active() );
	}

	public function test_network_errors_keep_previous_settings(): void {
		$this->options[ RemoteConfig::OPTION ] = [
			'enabled'     => true,
			'public_key'  => self::PUBLIC_KEY,
			'sample_rate' => 1.0,
			'fetched_at'  => 1,
		];
		$remote = $this->remote( [ 'status' => 0, 'body' => null, 'error' => 'cURL error 28' ] );

		self::assertFalse( $remote->refresh() );
		self::assertNotNull( $remote->active() );
		self::assertSame( 'cURL error 28', $remote->stored()['last_error'] );
	}

	public function test_auth_failures_disable_the_collector(): void {
		$this->options[ RemoteConfig::OPTION ] = [
			'enabled'     => true,
			'public_key'  => self::PUBLIC_KEY,
			'sample_rate' => 1.0,
		];
		$remote = $this->remote( [ 'status' => 401, 'body' => null, 'error' => '' ] );

		self::assertFalse( $remote->refresh() );
		self::assertNull( $remote->active() );
		self::assertSame( 'Unexpected API response (HTTP 401).', $remote->stored()['last_error'] );
	}

	public function test_schedules_twice_daily_once(): void {
		Functions\expect( 'wp_next_scheduled' )->twice()->with( RemoteConfig::HOOK )->andReturn( false, 123 );
		Functions\expect( 'wp_schedule_event' )->once()->with( Mockery::type( 'int' ), 'twicedaily', RemoteConfig::HOOK );

		$remote = $this->remote( [ 'status' => 0, 'body' => null, 'error' => '' ] );
		$remote->schedule();
		$remote->schedule();
	}
}
