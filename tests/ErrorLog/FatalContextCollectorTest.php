<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\ErrorLog;

use Brain\Monkey\Functions;
use Netivo\Module\ActionLogger\ErrorLog\FatalContextCollector;
use Netivo\Module\ActionLogger\Tests\TestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use stdClass;

final class FatalContextCollectorTest extends TestCase {
	/**
	 * @var array<string, mixed>
	 */
	private array $saved_server = [];

	/**
	 * @var array<string, mixed>
	 */
	private array $saved_get = [];

	/**
	 * @var array<string, mixed>
	 */
	private array $saved_post = [];

	/**
	 * @var array<string, mixed>
	 */
	private array $saved_globals = [];

	protected function setUp(): void {
		parent::setUp();
		$this->saved_server  = $_SERVER;
		$this->saved_get     = $_GET;
		$this->saved_post    = $_POST;
		$this->saved_globals = [
			'wp_current_filter' => $GLOBALS['wp_current_filter'] ?? null,
			'pagenow'           => $GLOBALS['pagenow'] ?? null,
			'wp'                => $GLOBALS['wp'] ?? null,
			'wpdb'              => $GLOBALS['wpdb'] ?? null,
		];
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
	}

	protected function tearDown(): void {
		$_SERVER = $this->saved_server;
		$_GET    = $this->saved_get;
		$_POST   = $this->saved_post;

		foreach ( $this->saved_globals as $key => $value ) {
			if ( null === $value ) {
				unset( $GLOBALS[ $key ] );
			} else {
				$GLOBALS[ $key ] = $value;
			}
		}

		parent::tearDown();
	}

	public function test_collects_timing_and_memory_limits_and_omits_unlimited_memory(): void {
		$_SERVER['REQUEST_TIME_FLOAT'] = 1000.0;
		$_SERVER['REQUEST_URI']        = '/checkout/?secret=abc';
		$_SERVER['REQUEST_METHOD']     = 'post';

		$collector = new FatalContextCollector();
		$limited   = $collector->collect( 1030.25, 30, '256M', false );

		self::assertSame( 30, $limited['max_execution_time'] );
		self::assertSame( 30250, $limited['elapsed_ms'] );
		self::assertSame( 256.0, $limited['memory_limit_mb'] );
		self::assertSame( '/checkout/', $limited['request_uri'] );
		self::assertSame( 'POST', $limited['request_method'] );
		self::assertSame( 'front', $limited['request_context'] );
		self::assertArrayHasKey( 'php_version', $limited );
		self::assertArrayHasKey( 'memory_peak_mb', $limited );

		$unlimited = $collector->collect( 1005.0, 0, '-1', false );
		self::assertSame( 0, $unlimited['max_execution_time'] );
		self::assertArrayNotHasKey( 'memory_limit_mb', $unlimited );
	}

	public function test_extracts_active_hooks_strips_shutdown_noise_caps_at_ten_and_sets_cron_hook(): void {
		Functions\when( 'wp_doing_cron' )->justReturn( true );

		$GLOBALS['wp_current_filter'] = [
			'muplugins_loaded',
			'plugins_loaded',
			'init',
			'woocommerce_sync_orders',
			'hook_1',
			'hook_2',
			'hook_3',
			'hook_4',
			'hook_5',
			'hook_6',
			'hook_7',
			'hook_8',
			'hook_9',
			'shutdown',
			'wp_should_handle_php_error',
			'wp_php_error_message',
			'wp_php_error_args',
		];

		$meta = ( new FatalContextCollector() )->collect( null, 30, '128M', false );

		self::assertSame( 'cron', $meta['request_context'] );
		self::assertSame( 'woocommerce_sync_orders', $meta['cron_hook'] );
		self::assertStringNotContainsString( 'shutdown', $meta['active_hooks'] );
		self::assertStringNotContainsString( 'wp_should_handle_php_error', $meta['active_hooks'] );

		$parts = explode( ' → ', $meta['active_hooks'] );
		self::assertCount( FatalContextCollector::MAX_ACTIVE_HOOKS, $parts );
		self::assertSame( 'woocommerce_sync_orders', $parts[0] );
		self::assertSame( 'hook_9', $parts[9] );
	}

	public function test_captures_safe_ajax_action_without_leaking_other_params(): void {
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( true );

		$_SERVER['REQUEST_URI'] = '/wp-admin/admin-ajax.php?action=ignored&token=supersecret';
		$_POST['action']        = 'wc_import_products!@#';
		$_GET['token']          = 'should-never-appear';

		$meta = ( new FatalContextCollector() )->collect( null, 30, '128M', false );

		self::assertSame( 'ajax', $meta['request_context'] );
		self::assertSame( 'wc_import_products', $meta['ajax_action'] );
		self::assertStringNotContainsString( 'supersecret', (string) json_encode( $meta ) );
		self::assertStringNotContainsString( 'should-never-appear', (string) json_encode( $meta ) );
	}

	public function test_captures_safe_admin_page_with_page_and_post_type(): void {
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'is_admin' )->justReturn( true );

		$GLOBALS['pagenow'] = 'edit.php';
		$_GET['page']       = 'wc-settings';
		$_GET['post_type']  = 'shop_order';
		$_GET['secret']     = 'do-not-leak';

		$meta = ( new FatalContextCollector() )->collect( null, 30, '128M', false );

		self::assertSame( 'admin', $meta['request_context'] );
		self::assertSame( 'edit.php?page=wc-settings&post_type=shop_order', $meta['admin_page'] );
		self::assertStringNotContainsString( 'do-not-leak', (string) json_encode( $meta ) );
	}

	#[RunInSeparateProcess]
	public function test_captures_rest_route_from_wp_query_vars_or_uri_fallback(): void {
		if ( ! defined( 'REST_REQUEST' ) ) {
			define( 'REST_REQUEST', true );
		}
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );

		$wp                     = new stdClass();
		$wp->query_vars         = [ 'rest_route' => '/wc/v3/orders?consumer_key=ck_secret' ];
		$GLOBALS['wp']          = $wp;
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/v3/orders?consumer_key=ck_secret';

		$meta = ( new FatalContextCollector() )->collect( null, 30, '128M', false );
		self::assertSame( 'rest', $meta['request_context'] );
		self::assertSame( '/wc/v3/orders', $meta['route'] );

		unset( $GLOBALS['wp'] );
		$_GET = [];
		$fallback = ( new FatalContextCollector() )->collect( null, 30, '128M', false );
		self::assertSame( '/wc/v3/orders', $fallback['route'] );
	}

	public function test_snapshots_database_state_and_top_slow_queries_only_when_savequeries_enabled(): void {
		$wpdb              = new stdClass();
		$wpdb->num_queries = 412;
		$wpdb->last_query  = "SELECT * FROM wp_users WHERE user_email = 'alice@example.com' AND ID = 42 AND token = 'Bearer abcdefghijklmnopqrstuvwx'";
		$wpdb->queries     = [
			[ "SELECT * FROM wp_posts WHERE ID = 10", 0.05 ],
			[ "SELECT * FROM wp_postmeta WHERE meta_key = 'price' AND post_id = 99", 1.25 ],
			[ "SELECT * FROM wp_options WHERE option_name = 'cron'", 0.80 ],
			[ "SELECT * FROM wp_terms WHERE term_id = 7", 0.40 ],
		];
		$GLOBALS['wpdb'] = $wpdb;

		$without_savequeries = ( new FatalContextCollector() )->collect( null, 30, '128M', false );
		self::assertSame( 412, $without_savequeries['db_queries'] );
		self::assertSame( 'SELECT * FROM wp_users WHERE user_email = ? AND ID = ? AND token = ?', $without_savequeries['last_query'] );
		self::assertStringNotContainsString( 'alice@example.com', $without_savequeries['last_query'] );
		self::assertArrayNotHasKey( 'top_slow_queries', $without_savequeries );

		$with_savequeries = ( new FatalContextCollector() )->collect( null, 30, '128M', true );
		self::assertCount( 3, $with_savequeries['top_slow_queries'] );
		self::assertSame( '1250.0ms: SELECT * FROM wp_postmeta WHERE meta_key = ? AND post_id = ?', $with_savequeries['top_slow_queries'][0] );
		self::assertSame( '800.0ms: SELECT * FROM wp_options WHERE option_name = ?', $with_savequeries['top_slow_queries'][1] );
		self::assertSame( '400.0ms: SELECT * FROM wp_terms WHERE term_id = ?', $with_savequeries['top_slow_queries'][2] );
	}

	public function test_tracks_outbound_http_calls_in_flight_slowest_and_skips_self_origin(): void {
		$collector = new FatalContextCollector( 'https://logger.example.com/api/v1/ingest' );

		$registered_hooks = [];
		Functions\when( 'add_filter' )->alias(
			static function ( string $hook ) use ( &$registered_hooks ): bool {
				$registered_hooks[] = $hook;
				return true;
			}
		);
		Functions\when( 'add_action' )->alias(
			static function ( string $hook ) use ( &$registered_hooks ): bool {
				$registered_hooks[] = $hook;
				return true;
			}
		);

		$collector->register();
		$collector->register(); // Idempotent.
		self::assertSame( [ 'http_request_args', 'http_api_debug' ], $registered_hooks );

		// Self-origin calls are ignored.
		$self_args = [ 'method' => 'POST', 'timeout' => 5 ];
		self::assertSame( $self_args, $collector->on_http_request_args( $self_args, 'https://logger.example.com/api/v1/ingest/errors' ) );

		// Track one completed call and one in-flight call with credentials and query params.
		$completed_args = [ 'method' => 'POST' ];
		self::assertSame(
			$completed_args,
			$collector->on_http_request_args( $completed_args, 'https://user:pass@api.stripe.com/v1/charges?api_key=sk_live_123' )
		);
		$collector->on_http_api_debug( [], 'response', 'curl', $completed_args, 'https://user:pass@api.stripe.com/v1/charges?api_key=sk_live_123' );

		$in_flight_args = [ 'method' => 'GET' ];
		self::assertSame(
			$in_flight_args,
			$collector->on_http_request_args( $in_flight_args, 'https://slow.vendor.example/sync?token=secret_tok#frag' )
		);

		// Pass a future timestamp so both completed & in-flight math are deterministic.
		$future_now = microtime( true ) + 2.5;
		$meta       = $collector->collect( $future_now, 30, '128M', false );

		self::assertSame( 2, $meta['http_calls_count'] );
		self::assertGreaterThanOrEqual( 2000, $meta['http_total_ms'] );
		self::assertStringStartsWith( 'GET slow.vendor.example/sync (', $meta['http_in_flight'] );
		self::assertStringNotContainsString( 'secret_tok', $meta['http_in_flight'] );
		self::assertStringNotContainsString( 'frag', $meta['http_in_flight'] );
		self::assertStringNotContainsString( 'sk_live_123', (string) json_encode( $meta ) );
		self::assertStringNotContainsString( 'user:pass', (string) json_encode( $meta ) );
		self::assertArrayNotHasKey( 'http_slowest', $meta ); // Completed call was < 500ms.
	}

	public function test_reports_http_slowest_when_completed_call_exceeds_threshold(): void {
		$collector = new FatalContextCollector();
		$collector->on_http_request_args( [ 'method' => 'GET' ], 'https://erp.example.com/export' );

		// Mutate started_at via reflection so we don't sleep 500ms in unit tests.
		$ref  = new \ReflectionProperty( $collector, 'in_flight' );
		$data = $ref->getValue( $collector );
		$data['https://erp.example.com/export']['started_at'] = microtime( true ) - 0.75;
		$ref->setValue( $collector, $data );

		$collector->on_http_api_debug( [], 'response', 'curl', [], 'https://erp.example.com/export' );

		$meta = $collector->collect( null, 30, '128M', false );
		self::assertSame( 1, $meta['http_calls_count'] );
		self::assertStringStartsWith( 'GET erp.example.com/export (', $meta['http_slowest'] );
		self::assertArrayNotHasKey( 'http_in_flight', $meta );
	}
}
