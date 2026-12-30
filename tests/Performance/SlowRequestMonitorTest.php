<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Performance;

use Brain\Monkey\Functions;
use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\Performance\ExternalCallCollector;
use Netivo\Module\ActionLogger\Performance\SlowRequestMonitor;
use Netivo\Module\ActionLogger\Tests\TestCase;
use Netivo\Module\ActionLogger\Transport\AtomicCounter;
use Netivo\Module\ActionLogger\Transport\Client;
use Netivo\Module\ActionLogger\Transport\DeliveryResult;
use Netivo\Module\ActionLogger\Vitals\BotClassifier;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class SlowRequestMonitorTest extends TestCase {
	/** @var array<string, mixed> */
	private array $transients = [];
	/** @var array<string, mixed> */
	private array $server;

	protected function setUp(): void {
		parent::setUp();
		if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
			define( 'MINUTE_IN_SECONDS', 60 );
		}
		$this->server     = $_SERVER;
		$this->transients = [];

		Functions\when( 'wp_doing_cron' )->justReturn( true );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'get_num_queries' )->justReturn( 47 );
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
	}

	protected function tearDown(): void {
		$_SERVER = $this->server;
		BotClassifier::reset_cache();
		parent::tearDown();
	}

	public function test_skips_fast_requests_and_records_slow_request_with_stripped_query_string(): void {
		$_SERVER['REQUEST_TIME_FLOAT'] = 1000.0;
		$_SERVER['REQUEST_URI']        = '/checkout/?wc-ajax=update_order_review&token=secret';
		$_SERVER['REQUEST_METHOD']     = 'POST';

		$config = Config::from_array( [ 'slow_request_ms' => 1500 ] );
		$client = $this->createMock( Client::class );
		$client->expects( self::once() )
			->method( 'send_slow_requests' )
			->with(
				self::callback(
					static function ( array $batch ): bool {
						return 1 === count( $batch )
							&& '/checkout/' === $batch[0]['url_path']
							&& 'POST' === $batch[0]['http_method']
							&& 2100 === $batch[0]['elapsed_ms']
							&& 47 === $batch[0]['db_queries'];
					}
				)
			)
			->willReturn( new DeliveryResult( DeliveryResult::DELIVERED ) );

		$monitor = new SlowRequestMonitor( $config, $client );

		// 500 ms -> below 1500 ms threshold, ignored.
		self::assertNull( $monitor->record( 1000.5 ) );

		// 2100 ms -> above threshold, sent.
		$sample = $monitor->record( 1002.1 );
		self::assertNotNull( $sample );
		self::assertMatchesRegularExpression( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $sample['sample_id'] );
		self::assertSame( '/checkout/', $sample['url_path'] );

		// Rate cap reached -> ignored.
		$this->transients[ AtomicCounter::bucket_key( SlowRequestMonitor::RATE_CAP_TRANSIENT, MINUTE_IN_SECONDS ) ] = SlowRequestMonitor::RATE_CAP_PER_MINUTE;
		self::assertNull( $monitor->record( 1003.0 ) );
	}

	public function test_skips_slow_frontend_requests_from_known_bots(): void {
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		$_SERVER['REQUEST_TIME_FLOAT'] = 1000.0;
		$_SERVER['REQUEST_URI']        = '/shop/';
		$_SERVER['REQUEST_METHOD']     = 'GET';
		$_SERVER['HTTP_USER_AGENT']    = 'Mozilla/5.0 (compatible; AhrefsBot/7.0)';
		BotClassifier::reset_cache();

		$config = Config::from_array( [ 'slow_request_ms' => 500 ] );
		$client = $this->createMock( Client::class );
		$client->expects( self::never() )->method( 'send_slow_requests' );

		$monitor = new SlowRequestMonitor( $config, $client );
		self::assertNull( $monitor->record( 1002.0 ) );
	}

	public function test_attaches_external_http_summary_and_page_cache_headers_when_present(): void {
		Functions\when( 'headers_list' )->justReturn( [ 'CF-Cache-Status: BYPASS' ] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );

		$_SERVER['REQUEST_TIME_FLOAT'] = 1000.0;
		$_SERVER['REQUEST_URI']        = '/cart/';
		$_SERVER['REQUEST_METHOD']     = 'GET';

		$external = new ExternalCallCollector();
		$external->on_pre_http_request( false, [ 'blocking' => true ], 'https://payments.example.com/status', 1000.1 );
		$external->on_http_api_debug( [ 'response' => [ 'code' => 200 ] ], 'response', 'Requests', [], 'https://payments.example.com/status', 1000.6 );

		$config = Config::from_array( [ 'slow_request_ms' => 500 ] );
		$client = $this->createMock( Client::class );
		$client->expects( self::once() )->method( 'send_slow_requests' )->willReturn( new DeliveryResult( DeliveryResult::DELIVERED ) );

		$monitor = new SlowRequestMonitor( $config, $client, null, $external );
		$sample  = $monitor->record( 1001.2 );

		self::assertNotNull( $sample );
		self::assertSame( 'BYPASS', $sample['page_cache_status'] );
		self::assertSame( 'cloudflare', $sample['page_cache_backend'] );
		self::assertIsArray( $sample['external_http'] );
		self::assertSame( 1, $sample['external_http']['total_count'] );
		self::assertSame( 500.0, $sample['external_http']['total_ms'] );
	}

	#[RunInSeparateProcess]
	public function test_attaches_explain_only_when_slow_query_explain_enabled(): void {
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true );
		}
		Functions\when( 'headers_list' )->justReturn( [] );

		$wpdb          = \Mockery::mock( \wpdb::class );
		$wpdb->queries = [
			[ "SELECT * FROM wp_postmeta WHERE meta_key = 'foo'", 0.15, 'test' ],
		];
		$wpdb->shouldReceive( 'get_results' )
			->once()
			->with( \Mockery::pattern( '/^EXPLAIN SELECT /' ), ARRAY_A )
			->andReturn(
				[
					[
						'table'         => 'wp_postmeta',
						'type'          => 'ALL',
						'key'           => null,
						'possible_keys' => 'meta_key',
						'rows'          => '1000',
						'Extra'         => 'Using where',
					],
				]
			);

		$prev_wpdb       = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $wpdb;

		try {
			$_SERVER['REQUEST_TIME_FLOAT'] = 1000.0;
			$_SERVER['REQUEST_URI']        = '/shop/';
			$_SERVER['REQUEST_METHOD']     = 'GET';

			$client = $this->createMock( Client::class );

			$off_monitor = new SlowRequestMonitor( Config::from_array( [ 'slow_request_ms' => 500, 'slow_query_explain' => false ] ), $client );
			$off_sample  = $off_monitor->build_sample( 900 );
			self::assertArrayNotHasKey( 'explain', $off_sample['slow_queries'][0] );

			$on_monitor = new SlowRequestMonitor( Config::from_array( [ 'slow_request_ms' => 500, 'slow_query_explain' => true ] ), $client );
			$on_sample  = $on_monitor->build_sample( 900 );
			self::assertArrayHasKey( 'explain', $on_sample['slow_queries'][0] );
			self::assertTrue( $on_sample['slow_queries'][0]['explain']['full_table_scan'] );
		} finally {
			$GLOBALS['wpdb'] = $prev_wpdb;
		}
	}

	public function test_defaults_to_1500ms_and_can_be_disabled_by_zero_or_false(): void {
		self::assertSame( Config::DEFAULT_SLOW_REQUEST_MS, Config::from_array( [] )->slow_request_ms() );
		self::assertSame( 1500, Config::from_array( [ 'slow_request_ms' => null ] )->slow_request_ms() );
		self::assertSame( 800, Config::from_array( [ 'slow_request_ms' => 800 ] )->slow_request_ms() );
		self::assertSame( 0, Config::from_array( [ 'slow_request_ms' => 0 ] )->slow_request_ms() );
		self::assertSame( 0, Config::from_array( [ 'slow_request_ms' => false ] )->slow_request_ms() );
		self::assertSame( 0, Config::from_array( [ 'slow_request_ms' => 'false' ] )->slow_request_ms() );
		self::assertSame( 0, Config::from_array( [ 'slow_request_ms' => 'off' ] )->slow_request_ms() );

		$_SERVER['REQUEST_TIME_FLOAT'] = 1000.0;
		$client                        = $this->createMock( Client::class );
		$client->expects( self::never() )->method( 'send_slow_requests' );

		$disabled = new SlowRequestMonitor( Config::from_array( [ 'slow_request_ms' => false ] ), $client );
		self::assertNull( $disabled->record( 1005.0 ) );
	}
}
