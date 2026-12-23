<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Listeners;

use Brain\Monkey\Functions;
use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\Listeners\HttpFailureListener;
use Netivo\Module\ActionLogger\Transport\AtomicCounter;
use WP_Error;

final class HttpFailureListenerTest extends ListenerTestCase {
	/** @var array<string, mixed> */
	private array $transients = [];

	protected function setUp(): void {
		parent::setUp();
		$this->transients = [];

		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static fn ( mixed $response ): int => is_array( $response ) ? (int) ( $response['response']['code'] ?? 0 ) : 0
		);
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

		$config   = Config::from_array( [ 'api_url' => 'https://logger.netivo.pl', 'http_failures_enabled' => true ] );
		$listener = new HttpFailureListener( $this->sink, $config );
		$listener->register();
	}

	public function test_logs_5xx_and_wp_error_and_strips_query_strings(): void {
		$url = 'https://api.stripe.com/v1/charges?secret=sk_live_12345&token=abc';
		$this->fire( 'http_request_args', [ 'method' => 'POST' ], $url );
		$this->fire( 'http_api_debug', [ 'response' => [ 'code' => 502 ] ], 'response', 'WP_Http_Curl', [ 'method' => 'POST' ], $url );

		$err_url = 'https://shipping.example/rates?api_key=xyz';
		$this->fire( 'http_api_debug', new WP_Error( 'http_request_failed', 'cURL timeout' ), 'response', 'WP_Http_Curl', [ 'method' => 'GET' ], $err_url );

		self::assertCount( 2, $this->sink->events );

		$first = $this->sink->events[0]->to_array();
		self::assertSame( 'http_request_failed', $first['action'] );
		self::assertSame( 'warning', $first['severity'] );
		self::assertSame( 'api.stripe.com/v1/charges', $first['entity']['title'] );
		self::assertSame( 'POST', $first['metadata']['method'] );
		self::assertSame( 502, $first['metadata']['status_code'] );
		self::assertArrayHasKey( 'duration_ms', $first['metadata'] );
		self::assertStringNotContainsString( 'sk_live_12345', (string) json_encode( $first ) );

		$second = $this->sink->events[1]->to_array();
		self::assertSame( 'shipping.example/rates', $second['entity']['title'] );
		self::assertSame( 'http_request_failed', $second['metadata']['wp_error_code'] );
		self::assertStringNotContainsString( 'xyz', (string) json_encode( $second ) );
	}

	public function test_skips_self_api_url_and_2xx_and_4xx_and_enforces_request_dedup_and_rate_cap(): void {
		// Self-loop to Action Logger API must be ignored even on 500 or WP_Error.
		$this->fire( 'http_api_debug', new WP_Error( 'timeout', 'fail' ), 'response', 'WP_Http_Curl', [], 'https://logger.netivo.pl/api/v1/ingest' );
		$this->fire( 'http_api_debug', [ 'response' => [ 'code' => 503 ] ], 'response', 'WP_Http_Curl', [], 'https://logger.netivo.pl/api/v1/ingest/errors' );

		// 2xx and non-429 4xx responses are ignored.
		$this->fire( 'http_api_debug', [ 'response' => [ 'code' => 200 ] ], 'response', 'WP_Http_Curl', [], 'https://ok.example/v1' );
		$this->fire( 'http_api_debug', [ 'response' => [ 'code' => 404 ] ], 'response', 'WP_Http_Curl', [], 'https://ok.example/missing' );

		self::assertSame( [], $this->sink->events );

		// Identical host/path/code in the same request is deduplicated.
		$this->fire( 'http_api_debug', [ 'response' => [ 'code' => 500 ] ], 'response', 'WP_Http_Curl', [], 'https://vendor.example/hook' );
		$this->fire( 'http_api_debug', [ 'response' => [ 'code' => 500 ] ], 'response', 'WP_Http_Curl', [], 'https://vendor.example/hook' );
		self::assertCount( 1, $this->sink->events );

		// Sliding cap (10 per 5 min) drops further events once reached.
		$this->transients[ AtomicCounter::bucket_key( HttpFailureListener::RATE_CAP_TRANSIENT, 300 ) ] = HttpFailureListener::RATE_CAP_LIMIT;
		$this->fire( 'http_api_debug', [ 'response' => [ 'code' => 504 ] ], 'response', 'WP_Http_Curl', [], 'https://vendor.example/other' );
		self::assertCount( 1, $this->sink->events );
	}

	public function test_escalates_5xx_burst_to_critical_while_keeping_429_as_warning(): void {
		$this->transients[ AtomicCounter::bucket_key( HttpFailureListener::RATE_CAP_TRANSIENT, 300 ) ] = 4;

		$this->fire( 'http_api_debug', [ 'response' => [ 'code' => 429 ] ], 'response', 'WP_Http_Curl', [], 'https://vendor.example/rl' );
		$this->fire( 'http_api_debug', [ 'response' => [ 'code' => 502 ] ], 'response', 'WP_Http_Curl', [], 'https://vendor.example/down' );

		self::assertCount( 2, $this->sink->events );
		self::assertSame( 'warning', $this->sink->events[0]->to_array()['severity'] );
		self::assertSame( 'critical', $this->sink->events[1]->to_array()['severity'] );
	}

	public function test_truncates_multibyte_http_error_message_and_title_without_breaking_utf8(): void {
		$path = '/' . str_repeat( 'ąęć', 100 );
		$err  = new WP_Error( 'http_request_failed', str_repeat( 'żółć', 150 ) );

		$this->fire( 'http_api_debug', $err, 'response', 'WP_Http_Curl', [ 'method' => 'GET' ], 'https://vendor.example' . $path );

		$event = $this->last();
		self::assertSame( 250, mb_strlen( $event['entity']['title'], 'UTF-8' ) );
		self::assertSame( 500, mb_strlen( $event['metadata']['error_message'], 'UTF-8' ) );
		self::assertNotFalse( json_encode( $event ) );
	}
}
