<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Performance;

use Brain\Monkey\Functions;
use Netivo\Module\ActionLogger\Performance\ExternalCallCollector;
use Netivo\Module\ActionLogger\Tests\TestCase;
use WP_Error;

final class ExternalCallCollectorTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'is_wp_error' )->alias(
			static fn ( mixed $thing ): bool => $thing instanceof WP_Error
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function ( mixed $response ): int|string {
				if ( is_array( $response ) && isset( $response['response']['code'] ) ) {
					return (int) $response['response']['code'];
				}

				return '';
			}
		);
	}

	public function test_returns_null_when_no_calls_observed(): void {
		$collector = new ExternalCallCollector( 'https://logs.example.com/api/v1/ingest' );
		self::assertNull( $collector->summary() );
	}

	public function test_tracks_hosts_excludes_logger_origin_and_caps_buckets_at_five(): void {
		$collector = new ExternalCallCollector( 'https://logs.example.com/api/v1/ingest' );

		// Excluded origin should be ignored.
		$collector->on_pre_http_request( false, [ 'blocking' => true ], 'https://logs.example.com/api/v1/ingest/events?token=secret', 10.0 );
		$collector->on_http_api_debug( [ 'response' => [ 'code' => 200 ] ], 'response', 'Requests', [], 'https://logs.example.com/api/v1/ingest/events?token=secret', 10.5 );
		self::assertNull( $collector->summary() );

		// Preempted request increments preempted_count without creating a bucket.
		$preempt = [ 'response' => [ 'code' => 200 ] ];
		self::assertSame(
			$preempt,
			$collector->on_pre_http_request( $preempt, [], 'https://cached.example.org/data?key=abc', 11.0 )
		);

		// Add 6 distinct hosts with varying durations.
		$hosts = [
			'api-1.example.com' => [ 0.12, 200, true ],
			'api-2.example.com' => [ 0.85, 500, true ],
			'api-3.example.com' => [ 0.05, 200, false ],
			'api-4.example.com' => [ 0.40, 200, true ],
			'api-5.example.com' => [ 0.30, 200, true ],
			'api-6.example.com' => [ 0.60, 200, true ],
		];

		$t = 20.0;
		foreach ( $hosts as $host => [ $dur, $code, $blocking ] ) {
			$url = "https://{$host}/private/path?secret=123";
			$collector->on_pre_http_request( false, [ 'blocking' => $blocking ], $url, $t );
			$collector->on_http_api_debug( [ 'response' => [ 'code' => $code ] ], 'response', 'Requests', [], $url, $t + $dur );
			$t += 1.0;
		}

		// Also add a WP_Error call to api-2.
		$collector->on_pre_http_request( false, [ 'blocking' => true ], 'https://api-2.example.com/retry', $t );
		$collector->on_http_api_debug( new WP_Error( 'http_request_failed', 'Timeout' ), 'response', 'Requests', [], 'https://api-2.example.com/retry', $t + 0.15 );

		$summary = $collector->summary();
		self::assertNotNull( $summary );
		self::assertSame( 7, $summary['total_count'] );
		self::assertSame( 6, $summary['blocking_count'] );
		self::assertSame( 1, $summary['preempted_count'] );
		self::assertSame( 2, $summary['error_count'] );
		self::assertCount( 5, $summary['by_host'] );
		self::assertNotNull( $summary['slowest'] );
		self::assertSame( 'api-2.example.com', $summary['slowest']['host'] );
		self::assertSame( 500, $summary['slowest']['status_code'] );
		self::assertSame( 850.0, $summary['slowest']['ms'] );
		self::assertSame( 'api-2.example.com', $summary['by_host'][0]['host'] );
		self::assertSame( 2, $summary['by_host'][0]['count'] );
		self::assertSame( 2, $summary['by_host'][0]['error_count'] );
	}
}
