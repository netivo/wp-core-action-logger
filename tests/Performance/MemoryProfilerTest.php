<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Performance;

use Brain\Monkey\Functions;
use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\Performance\MemoryProfiler;
use Netivo\Module\ActionLogger\Performance\MemoryProfilerRemoteConfig;
use Netivo\Module\ActionLogger\Tests\TestCase;
use Netivo\Module\ActionLogger\Transport\AtomicCounter;
use Netivo\Module\ActionLogger\Transport\Client;
use Netivo\Module\ActionLogger\Transport\DeliveryResult;

final class MemoryProfilerTest extends TestCase {
	private const KEY = 'nt_live_0123456789abcdef0123456789abcdef';

	/** @var array<string, mixed> */
	private array $options = [];
	/** @var array<string, mixed> */
	private array $transients = [];
	/** @var array<string, mixed> */
	private array $server;
	/** @var mixed */
	private mixed $prev_object_cache = null;
	/** @var mixed */
	private mixed $prev_l10n = null;
	/** @var mixed */
	private mixed $prev_wp_query = null;

	protected function setUp(): void {
		parent::setUp();
		$this->server            = $_SERVER;
		$this->prev_object_cache = $GLOBALS['wp_object_cache'] ?? null;
		$this->prev_l10n         = $GLOBALS['l10n'] ?? null;
		$this->prev_wp_query     = $GLOBALS['wp_query'] ?? null;
		$this->options           = [];
		$this->transients        = [];

		Functions\when( 'wp_doing_cron' )->justReturn( true );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'get_num_queries' )->justReturn( 58 );
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		Functions\when( 'wp_load_alloptions' )->justReturn(
			[
				'blogname'                                    => 'My Shop',
				'rewrite_rules'                               => str_repeat( 'a', 8192 ),
				'secret Bearer secret-jwt-token-value-12345'  => str_repeat( 'b', 4096 ),
			]
		);
		Functions\when( 'get_option' )->alias( fn ( string $name, mixed $default = false ): mixed => $this->options[ $name ] ?? $default );
		Functions\when( 'get_transient' )->alias( fn ( string $key ): mixed => $this->transients[ $key ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( string $key, mixed $value, int $expiration = 0 ): bool {
				unset( $expiration );
				$this->transients[ $key ] = $value;

				return true;
			}
		);
	}

	protected function tearDown(): void {
		$_SERVER                    = $this->server;
		$GLOBALS['wp_object_cache'] = $this->prev_object_cache;
		$GLOBALS['l10n']            = $this->prev_l10n;
		$GLOBALS['wp_query']        = $this->prev_wp_query;
		parent::tearDown();
	}

	public function test_off_mode_skips_profiling_and_on_pressure_fires_only_above_threshold(): void {
		$_SERVER['REQUEST_URI']        = '/checkout/?token=secret';
		$_SERVER['REQUEST_METHOD']     = 'POST';
		$_SERVER['REQUEST_TIME_FLOAT'] = 1000.0;

		$config_off = Config::from_array(
			[
				'api_url'              => 'https://logger.example',
				'api_key'              => self::KEY,
				'memory_profiler_mode' => 'off',
			]
		);
		$client     = $this->createMock( Client::class );
		$client->expects( self::never() )->method( 'send_memory_profiles' );
		$profiler = new MemoryProfiler();
		$profiler->attach( $config_off, $client, new MemoryProfilerRemoteConfig( $client ) );
		self::assertNull( $profiler->record( 90 * 1048576, 95 * 1048576, '100M', 1001.5 ) );

		$config_pressure = Config::from_array(
			[
				'api_url'                           => 'https://logger.example',
				'api_key'                           => self::KEY,
				'memory_profiler_mode'              => 'on_pressure',
				'memory_profiler_threshold_percent' => 75,
			]
		);
		$client_ok = $this->createMock( Client::class );
		$client_ok->expects( self::once() )
			->method( 'send_memory_profiles' )
			->willReturn( new DeliveryResult( DeliveryResult::DELIVERED ) );

		$GLOBALS['wp_object_cache'] = new class() {
			/** @var array<string, array<string, mixed>> */
			private array $cache = [
				'options' => [ 'a' => 'hello', 'b' => [ 'nested' => 'world' ] ],
			];
		};

		$profiler2 = new MemoryProfiler();
		$GLOBALS['l10n'] = [
			'woocommerce' => (object) [
				'entries' => [
					'Cart' => (object) [ 'translations' => [ 'Koszyk' ] ],
				],
			],
		];

		$fake_query = new class() {
			public int $post_count  = 10;
			public int $found_posts = 10;

			public function get( string $key ): mixed {
				return match ( $key ) {
					'posts_per_page' => -1,
					'post_type'      => [ 'post', 'page' ],
					default          => null,
				};
			}

			public function is_main_query(): bool {
				return false;
			}
		};
		$GLOBALS['wp_query'] = $fake_query;
		$posts               = [ (object) [ 'ID' => 1 ] ];
		self::assertSame( $posts, $profiler2->observe_wp_query_posts( $posts, $fake_query ) );

		$profiler2->attach( $config_pressure, $client_ok, new MemoryProfilerRemoteConfig( $client_ok ) );
		$profiler2->record_phase( 'init', 1000.35 );

		// 60% < 75% -> skipped.
		self::assertNull( $profiler2->record( 55 * 1048576, 60 * 1048576, '100M', 1001.0 ) );

		// 82% >= 75% -> dispatched.
		$profile = $profiler2->record( 78 * 1048576, 82 * 1048576, '100M', 1002.0 );
		self::assertNotNull( $profile );
		self::assertMatchesRegularExpression( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $profile['profile_id'] );
		self::assertSame( '/checkout/', $profile['url_path'] );
		self::assertSame( 'pressure', $profile['trigger_reason'] );
		self::assertSame( 'wp-module', $profile['client_package'] );
		self::assertFalse( $profile['plugin_memory_measured'] );
		self::assertSame( 58, $profile['db_queries'] );
		self::assertGreaterThan( 11.0, $profile['autoload_total_kb'] );
		self::assertSame( 3, $profile['autoload_count'] );
		self::assertSame( 'rewrite_rules', $profile['top_autoload'][0]['name'] );
		self::assertStringContainsString( '[REDACTED]', $profile['top_autoload'][1]['name'] );
		self::assertSame( 'options', $profile['object_cache_groups'][0]['group'] );
		self::assertEqualsWithDelta( 350.0, $profile['phases'][0]['elapsed_ms'], 1.0 );
		self::assertSame( 1, $profile['l10n_domains_count'] );
		self::assertSame( 'woocommerce', $profile['top_l10n'][0]['domain'] );
		self::assertNotNull( $profile['wp_query_summary'] );
		self::assertSame( 'post,page', $profile['wp_query_summary']['main_query_post_type'] );
		self::assertCount( 1, $profile['wp_query_summary']['unbounded_queries'] );
	}

	public function test_debug_window_honors_expiration_filters_and_rate_cap(): void {
		$_SERVER['REQUEST_URI'] = '/shop/';
		$config = Config::from_array(
			[
				'api_url' => 'https://logger.example',
				'api_key' => self::KEY,
			]
		);
		$client = $this->createMock( Client::class );
		$client->expects( self::once() )
			->method( 'send_memory_profiles' )
			->willReturn( new DeliveryResult( DeliveryResult::DELIVERED ) );

		$profiler = new MemoryProfiler();
		$profiler->attach( $config, $client, new MemoryProfilerRemoteConfig( $client ) );

		// Expired debug window -> skipped.
		$this->options[ MemoryProfilerRemoteConfig::OPTION ] = [
			'version'           => 'v1',
			'mode'              => 'debug_window',
			'threshold_percent' => 70,
			'context_filter'    => [ 'cron' ],
			'url_pattern'       => '/checkout/',
			'expires_at'        => 1000,
		];
		self::assertNull( $profiler->record( 20 * 1048576, 20 * 1048576, '256M', 2000.0 ) );

		// Non-matching URL -> skipped.
		$this->options[ MemoryProfilerRemoteConfig::OPTION ]['expires_at'] = 5000;
		self::assertNull( $profiler->record( 20 * 1048576, 20 * 1048576, '256M', 2000.0 ) );

		// Active debug window matching URL prefix & context -> sent.
		$_SERVER['REQUEST_URI'] = '/checkout/order-received/123/';
		$sent                   = $profiler->record( 20 * 1048576, 20 * 1048576, '256M', 2000.0 );
		self::assertNotNull( $sent );
		self::assertSame( 'debug_window', $sent['trigger_reason'] );

		// Rate cap exhausted -> skipped.
		$this->transients[ AtomicCounter::bucket_key( MemoryProfiler::RATE_CAP_TRANSIENT, 300 ) ] = MemoryProfiler::RATE_CAP_LIMIT;
		self::assertNull( $profiler->record( 20 * 1048576, 20 * 1048576, '256M', 2001.0 ) );
	}
}
