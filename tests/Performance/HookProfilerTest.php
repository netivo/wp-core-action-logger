<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Performance;

use Brain\Monkey\Functions;
use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\Performance\HookProfiler;
use Netivo\Module\ActionLogger\Tests\TestCase;
use Netivo\Module\ActionLogger\Transport\Client;
use Netivo\Module\ActionLogger\Transport\DeliveryResult;

final class HookProfilerTest extends TestCase {
	/** @var array<string, mixed> */
	private array $transients = [];

	protected function setUp(): void {
		parent::setUp();
		$this->transients = [];

		Functions\when( 'get_transient' )->alias(
			fn ( string $key ): mixed => $this->transients[ $key ] ?? false
		);
		Functions\when( 'set_transient' )->alias(
			function ( string $key, mixed $value, int $expiration = 0 ): bool {
				unset( $expiration );
				$this->transients[ $key ] = $value;

				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( string $key ): bool {
				unset( $this->transients[ $key ] );

				return true;
			}
		);
		Functions\when( 'headers_list' )->justReturn( [] );
		Functions\when( 'get_num_queries' )->justReturn( 12 );
		Functions\when( 'home_url' )->alias( static fn ( string $path = '/' ): string => 'https://example.test' . $path );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
	}

	public function test_sanitize_target_path_rejects_offsite_or_malformed_paths(): void {
		self::assertSame( '/shop/', HookProfiler::sanitize_target_path( '/shop/' ) );
		self::assertSame( '/', HookProfiler::sanitize_target_path( '//evil.com/path' ) );
		self::assertSame( '/', HookProfiler::sanitize_target_path( 'https://evil.com/' ) );
		self::assertSame( '/', HookProfiler::sanitize_target_path( '/foo\\bar' ) );
		self::assertSame( '/', HookProfiler::sanitize_target_path( 'relative/path' ) );
	}

	public function test_single_use_token_arms_loopback_times_hooks_and_rejects_replay(): void {
		$token = 'abc123token';
		$this->transients[ HookProfiler::TOKEN_TRANSIENT ] = [
			'token_hash'      => hash( 'sha256', $token ),
			'request_id'      => 'req-123',
			'include_explain' => false,
		];

		$profiler = new HookProfiler( Config::from_array( [] ), $this->createMock( Client::class ) );
		self::assertFalse( $profiler->maybe_arm_loopback( 'wrong-token', 100.0 ) );
		// Token was consumed on first check -> replay must fail.
		self::assertArrayNotHasKey( HookProfiler::TOKEN_TRANSIENT, $this->transients );

		// Re-seed and arm with valid token.
		$this->transients[ HookProfiler::TOKEN_TRANSIENT ] = [
			'token_hash'      => hash( 'sha256', $token ),
			'request_id'      => 'req-456',
			'include_explain' => false,
		];
		self::assertTrue( $profiler->maybe_arm_loopback( $token, 100.0 ) );

		$profiler->on_all_hook( 'plugins_loaded', 100.0 );
		$profiler->on_all_hook( 'init', 250.0 );
		$profiler->on_all_hook( 'wp_loaded', 300.0 );
		$result = $profiler->finalize_loopback( 320.0 );

		self::assertNotNull( $result );
		self::assertSame( 'req-456', $result['request_id'] );
		self::assertSame( 220, $result['elapsed_ms'] );
		self::assertSame( 3, $result['total_hooks_fired'] );
		self::assertSame( 'plugins_loaded', $result['top_hooks'][0]['hook'] );
		self::assertSame( 150.0, $result['top_hooks'][0]['total_ms'] );
		self::assertArrayHasKey( HookProfiler::RESULT_TRANSIENT_PREFIX . 'req-456', $this->transients );
	}

	public function test_run_poll_claims_executes_loopback_and_reports_result(): void {
		$client = $this->createMock( Client::class );
		$client->expects( self::once() )
			->method( 'claim_hook_profile' )
			->willReturn(
				[
					'status' => 200,
					'body'   => [
						'profile_requested' => true,
						'request_id'        => 'job-789',
						'target_path'       => '/checkout/',
						'include_explain'   => true,
					],
					'error'  => '',
				]
			);

		Functions\when( 'wp_remote_get' )->alias(
			function ( string $url, array $args ): array {
				self::assertSame( 'https://example.test/checkout/', $url );
				self::assertArrayHasKey( HookProfiler::HEADER_NAME, $args['headers'] );
				// Simulate loopback storing result transient.
				$this->transients[ HookProfiler::RESULT_TRANSIENT_PREFIX . 'job-789' ] = [
					'request_id'        => 'job-789',
					'success'           => true,
					'client_package'    => 'wp-module',
					'elapsed_ms'        => 420,
					'total_hooks_fired' => 100,
					'top_hooks'         => [],
					'by_plugin'         => [],
					'slow_queries'      => [],
				];

				return [ 'response' => [ 'code' => 200 ] ];
			}
		);

		$client->expects( self::once() )
			->method( 'report_hook_profile' )
			->with(
				self::callback(
					static fn ( array $payload ): bool => true === $payload['success']
						&& 'job-789' === $payload['request_id']
						&& 200 === $payload['http_status_code']
				)
			)
			->willReturn( new DeliveryResult( DeliveryResult::DELIVERED ) );

		$profiler = new HookProfiler( Config::from_array( [] ), $client );
		self::assertTrue( $profiler->run_poll() );
	}
}
