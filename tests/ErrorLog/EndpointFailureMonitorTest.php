<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\ErrorLog;

use Brain\Monkey\Functions;
use Mockery;
use Netivo\Module\ActionLogger\ErrorLog\EndpointFailureMonitor;
use Netivo\Module\ActionLogger\Payload\ErrorPayload;
use Netivo\Module\ActionLogger\Tests\TestCase;
use Netivo\Module\ActionLogger\Transport\ErrorSink;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class EndpointFailureMonitorTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
	}

	public function test_captures_rest_5xx_and_tracked_4xx_while_skipping_404_and_200(): void {
		$captured = [];
		$sink     = Mockery::mock( ErrorSink::class );
		$sink->shouldReceive( 'dispatch' )->twice()->with(
			Mockery::on(
				static function ( ErrorPayload $payload ) use ( &$captured ): bool {
					$captured[] = $payload->to_array();

					return true;
				}
			)
		);

		$monitor = new EndpointFailureMonitor( $sink );

		$ok       = new WP_REST_Response( [ 'ok' => true ], 200 );
		$notFound = new WP_REST_Response( [ 'code' => 'rest_no_route', 'message' => 'No route' ], 404 );
		$server   = new WP_REST_Response( [ 'code' => 'gateway_fail', 'message' => 'Payment timeout Bearer secret-bearer-token-12345' ], 502 );
		$unauth   = new WP_Error( 'rest_forbidden', 'Invalid API token', [ 'status' => 403 ] );

		self::assertSame( $ok, $monitor->observe_rest_response( $ok, null, new WP_REST_Request( [], 'GET', '/wp/v2/posts' ) ) );
		self::assertSame( $notFound, $monitor->observe_rest_response( $notFound, null, new WP_REST_Request( [], 'GET', '/wp/v2/missing' ) ) );
		self::assertSame( $server, $monitor->observe_rest_response( $server, null, new WP_REST_Request( [], 'POST', '/wc/store/v1/checkout' ) ) );
		self::assertSame( $unauth, $monitor->observe_rest_response( $unauth, null, new WP_REST_Request( [], 'POST', '/wp/v2/settings' ) ) );

		self::assertCount( 2, $captured );
		self::assertSame( 'rest_api_error', $captured[0]['source'] );
		self::assertSame( 'error', $captured[0]['level'] );
		self::assertSame( '/wc/store/v1/checkout', $captured[0]['metadata']['route'] );
		self::assertSame( 502, $captured[0]['metadata']['status_code'] );
		self::assertStringNotContainsString( 'secret-bearer-token-12345', $captured[0]['message'] );

		self::assertSame( 'warning', $captured[1]['level'] );
		self::assertSame( 403, $captured[1]['metadata']['status_code'] );
	}

	public function test_wraps_ajax_die_handler_and_delegates_execution(): void {
		$captured = [];
		$sink     = Mockery::mock( ErrorSink::class );
		$sink->shouldReceive( 'dispatch' )->once()->with(
			Mockery::on(
				static function ( ErrorPayload $payload ) use ( &$captured ): bool {
					$captured[] = $payload->to_array();

					return true;
				}
			)
		);

		$request_backup     = $_REQUEST;
		$_REQUEST['action'] = 'save_checkout_settings';
		$delegated          = null;

		try {
			$monitor = new EndpointFailureMonitor( $sink );
			$wrapped = $monitor->wrap_ajax_die_handler(
				static function ( mixed $message, mixed $title, mixed $args ) use ( &$delegated ): void {
					$delegated = [ $message, $title, $args ];
				}
			);

			self::assertIsCallable( $wrapped );
			$wrapped( '<b>Database locked</b>', 'AJAX Error', [ 'response' => 500 ] );

			self::assertSame( [ '<b>Database locked</b>', 'AJAX Error', [ 'response' => 500 ] ], $delegated );
			self::assertCount( 1, $captured );
			self::assertSame( 'ajax_error', $captured[0]['source'] );
			self::assertSame( 'error', $captured[0]['level'] );
			self::assertSame( 'save_checkout_settings', $captured[0]['metadata']['ajax_action'] );
			self::assertSame( 500, $captured[0]['metadata']['status_code'] );
		} finally {
			$_REQUEST = $request_backup;
		}
	}

	public function test_inspect_ajax_shutdown_captures_500_when_die_wrapper_not_invoked(): void {
		$captured = [];
		$sink     = Mockery::mock( ErrorSink::class );
		$sink->shouldReceive( 'dispatch' )->once()->with(
			Mockery::on(
				static function ( ErrorPayload $payload ) use ( &$captured ): bool {
					$captured[] = $payload->to_array();

					return true;
				}
			)
		);

		Functions\when( 'wp_doing_ajax' )->justReturn( true );
		Functions\when( 'http_response_code' )->justReturn( 503 );

		$request_backup     = $_REQUEST;
		$_REQUEST['action'] = 'heartbeat_sync';

		try {
			( new EndpointFailureMonitor( $sink ) )->inspect_ajax_shutdown();

			self::assertCount( 1, $captured );
			self::assertSame( 'ajax_error', $captured[0]['source'] );
			self::assertSame( 503, $captured[0]['metadata']['status_code'] );
			self::assertSame( 'heartbeat_sync', $captured[0]['metadata']['ajax_action'] );
		} finally {
			$_REQUEST = $request_backup;
		}
	}
}
