<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Performance;

use Brain\Monkey\Functions;
use Mockery;
use Netivo\Module\ActionLogger\Performance\MemoryProfilerRemoteConfig;
use Netivo\Module\ActionLogger\Tests\TestCase;
use Netivo\Module\ActionLogger\Transport\Client;

final class MemoryProfilerRemoteConfigTest extends TestCase {
	/** @var array<string, mixed> */
	private array $options = [];

	protected function setUp(): void {
		parent::setUp();
		if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
			define( 'MINUTE_IN_SECONDS', 60 );
		}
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
	private function remote( array $response ): MemoryProfilerRemoteConfig {
		$client = Mockery::mock( Client::class );
		$client->shouldReceive( 'fetch_memory_profiler_config' )->andReturn( $response );

		return new MemoryProfilerRemoteConfig( $client );
	}

	public function test_returns_off_defaults_before_first_refresh(): void {
		$stored = $this->remote( [ 'status' => 0, 'body' => null, 'error' => '' ] )->stored();

		self::assertSame( '', $stored['version'] );
		self::assertSame( 'off', $stored['mode'] );
		self::assertSame( 70, $stored['threshold_percent'] );
		self::assertSame( [], $stored['context_filter'] );
		self::assertSame( '', $stored['url_pattern'] );
		self::assertSame( 0, $stored['expires_at'] );
	}

	public function test_stores_valid_memory_profiler_policy(): void {
		$remote = $this->remote(
			[
				'status' => 200,
				'body'   => [
					'version'           => 'memver0123456789',
					'mode'              => 'debug_window',
					'threshold_percent' => 65,
					'context_filter'    => [ 'ajax', 'invalid', 'front' ],
					'url_pattern'       => ' /checkout* ',
					'expires_at'        => '2030-01-01T12:00:00Z',
				],
				'error'  => '',
			]
		);

		self::assertTrue( $remote->refresh() );
		$stored = $remote->stored();
		self::assertSame( 'memver0123456789', $stored['version'] );
		self::assertSame( 'debug_window', $stored['mode'] );
		self::assertSame( 65, $stored['threshold_percent'] );
		self::assertSame( [ 'front', 'ajax' ], $stored['context_filter'] );
		self::assertSame( '/checkout*', $stored['url_pattern'] );
		self::assertGreaterThan( 0, $stored['expires_at'] );
		self::assertGreaterThan( 0, $stored['fetched_at'] );
	}

	public function test_network_error_preserves_cached_policy_and_auth_error_resets(): void {
		$this->options[ MemoryProfilerRemoteConfig::OPTION ] = [
			'version'           => 'v1',
			'mode'              => 'on_pressure',
			'threshold_percent' => 75,
			'context_filter'    => [ 'admin' ],
			'url_pattern'       => '/wp-admin/*',
			'expires_at'        => 0,
		];

		$network_err = $this->remote( [ 'status' => 0, 'body' => null, 'error' => 'Timed out' ] );
		self::assertFalse( $network_err->refresh() );
		self::assertSame( 'on_pressure', $network_err->stored()['mode'] );
		self::assertSame( 'Timed out', $network_err->stored()['last_error'] );

		$auth_err = $this->remote( [ 'status' => 401, 'body' => null, 'error' => '' ] );
		self::assertFalse( $auth_err->refresh() );
		self::assertSame( 'off', $auth_err->stored()['mode'] );
		self::assertSame( 70, $auth_err->stored()['threshold_percent'] );
		self::assertSame( [], $auth_err->stored()['context_filter'] );
		self::assertSame( '', $auth_err->stored()['url_pattern'] );
	}

	public function test_schedules_immediate_refresh_once_when_version_changes(): void {
		$this->options[ MemoryProfilerRemoteConfig::OPTION ] = [ 'version' => 'old-version' ];
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\expect( 'set_transient' )->once()->with( MemoryProfilerRemoteConfig::SYNC_DEBOUNCE_TRANSIENT, 'new-version', MINUTE_IN_SECONDS );
		Functions\expect( 'wp_schedule_single_event' )->once()->with( Mockery::type( 'int' ), MemoryProfilerRemoteConfig::HOOK );

		$remote = $this->remote( [ 'status' => 0, 'body' => null, 'error' => '' ] );
		$remote->maybe_schedule_refresh_for_version( 'old-version' );
		$remote->maybe_schedule_refresh_for_version( 'new-version' );
	}
}
