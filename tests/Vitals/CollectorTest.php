<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Vitals;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;
use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\Tests\TestCase;
use Netivo\Module\ActionLogger\Vitals\BotClassifier;
use Netivo\Module\ActionLogger\Vitals\Collector;
use Netivo\Module\ActionLogger\Vitals\RemoteConfig;
use PHPUnit\Framework\Attributes\DataProvider;

final class CollectorTest extends TestCase {
	private const PUBLIC_KEY = 'nt_pub_0123456789abcdef0123456789abcdef';
	private const SCRIPT     = 'https://shop.example/wp-content/themes/netivo/vendor/netivo/wp-core-action-logger/assets/js/netivo-vitals.min.js';
	private const CONDITIONALS = [
		'is_admin',
		'wp_doing_ajax',
		'is_feed',
		'is_preview',
		'is_customize_preview',
		'is_embed',
		'is_robots',
		'is_trackback',
		'is_user_logged_in',
		'is_front_page',
		'is_home',
		'is_404',
		'is_search',
		'is_singular',
		'is_category',
		'is_tag',
		'is_tax',
		'is_post_type_archive',
		'is_author',
		'is_date',
	];

	/** @var array<string, bool> */
	private array $state = [];

	protected function setUp(): void {
		parent::setUp();
		$this->state = [];
		foreach ( self::CONDITIONALS as $function ) {
			Functions\when( $function )->alias( fn (): bool => $this->state[ $function ] ?? false );
		}
		Functions\when( 'current_user_can' )->alias( fn ( string $capability ): bool => $this->state[ 'can:' . $capability ] ?? false );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
	}

	/**
	 * @param array<string, mixed>                                                        $config Config overrides.
	 * @param array{public_key: string, sample_rate: float, capture_js_errors?: bool}|null $remote Dashboard settings.
	 */
	private function collector( array $config = [], ?array $remote = [ 'public_key' => self::PUBLIC_KEY, 'sample_rate' => 1.0 ] ): Collector {
		$remote_config = Mockery::mock( RemoteConfig::class );
		$remote_config->shouldReceive( 'active' )->andReturn( $remote );

		return new Collector( Config::from_array( array_merge( [ 'api_url' => 'https://logger.example' ], $config ) ), $remote_config, self::SCRIPT );
	}

	public function test_prints_the_inline_config_and_enqueues_a_deferred_script(): void {
		$this->state['is_front_page'] = true;
		Functions\expect( 'wp_register_script' )->once()->with(
			Collector::HANDLE,
			self::SCRIPT,
			[],
			Mockery::type( 'string' ),
			[
				'in_footer' => true,
				'strategy'  => 'defer',
			]
		);
		Functions\expect( 'wp_add_inline_script' )->once()->with(
			Collector::HANDLE,
			'window.ntVitals={"endpoint":"https:\/\/logger.example\/api\/v1\/ingest\/vitals","key":"' . self::PUBLIC_KEY . '","sampleRate":1,"pageType":"front"};',
			'before'
		);
		Functions\expect( 'wp_enqueue_script' )->once()->with( Collector::HANDLE );

		$this->collector()->enqueue();
	}

	public function test_does_not_enqueue_when_settings_are_missing(): void {
		Functions\expect( 'wp_register_script' )->never();

		$this->collector( [], null )->enqueue();
	}

	public function test_skips_administrators_but_measures_customers(): void {
		$this->state['is_user_logged_in']  = true;
		$this->state['can:manage_options'] = true;
		self::assertNull( $this->collector()->settings() );

		$this->state['can:manage_options'] = false;
		self::assertNotNull( $this->collector()->settings() );
	}

	public function test_measures_administrators_when_exclusion_is_off(): void {
		$this->state['is_user_logged_in']  = true;
		$this->state['can:manage_options'] = true;

		self::assertNotNull( $this->collector( [ 'vitals_exclude_capability' => 'none' ] )->settings() );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function non_page_requests(): array {
		return [
			'admin'     => [ 'is_admin' ],
			'ajax'      => [ 'wp_doing_ajax' ],
			'feed'      => [ 'is_feed' ],
			'preview'   => [ 'is_preview' ],
			'customize' => [ 'is_customize_preview' ],
			'embed'     => [ 'is_embed' ],
			'robots'    => [ 'is_robots' ],
		];
	}

	#[DataProvider( 'non_page_requests' )]
	public function test_skips_non_page_requests( string $conditional ): void {
		$this->state[ $conditional ] = true;

		self::assertNull( $this->collector()->settings() );
	}

	public function test_skips_when_disabled_locally_or_remotely(): void {
		self::assertNull( $this->collector( [ 'vitals_enabled' => false ] )->settings() );
		self::assertNull( $this->collector( [], null )->settings() );
	}

	public function test_filter_can_skip_a_request(): void {
		Filters\expectApplied( Collector::FILTER )->once()->andReturn( false );

		self::assertNull( $this->collector()->settings() );
	}

	public function test_local_sample_rate_overrides_the_dashboard(): void {
		self::assertSame( 0.1, $this->collector( [ 'vitals_sample_rate' => 0.1 ] )->settings()['sampleRate'] ?? null );
		self::assertSame( 0.4, $this->collector( [], [ 'public_key' => self::PUBLIC_KEY, 'sample_rate' => 0.4 ] )->settings()['sampleRate'] ?? null );
	}

	public function test_singular_pages_report_post_type_and_id(): void {
		$this->state['is_singular'] = true;
		Functions\when( 'get_post_type' )->justReturn( 'page' );
		Functions\when( 'get_queried_object_id' )->justReturn( 42 );

		$settings = $this->collector()->settings();

		self::assertSame( 'singular:page', $settings['pageType'] ?? null );
		self::assertSame( 42, $settings['pageId'] ?? null );
	}

	public function test_taxonomy_archives_report_the_taxonomy(): void {
		$this->state['is_tax'] = true;
		Functions\when( 'get_queried_object' )->justReturn( (object) [ 'taxonomy' => 'genre' ] );

		self::assertSame(
			[
				'type' => 'archive:genre',
				'id'   => 0,
			],
			$this->collector()->page_context()
		);
	}

	public function test_loads_errors_only_mode_on_frontend_for_administrators_when_capture_js_errors_is_enabled(): void {
		$this->state['is_front_page']      = true;
		$this->state['is_user_logged_in']  = true;
		$this->state['can:manage_options'] = true;

		$settings = $this->collector(
			[],
			[
				'public_key'        => self::PUBLIC_KEY,
				'sample_rate'       => 1.0,
				'capture_js_errors' => true,
			]
		)->settings();

		self::assertIsArray( $settings );
		self::assertFalse( $settings['measureVitals'] ?? true );
		self::assertTrue( $settings['captureJsErrors'] ?? false );
		self::assertSame( 0.0, $settings['sampleRate'] ?? null );
		self::assertSame( 'https://logger.example/api/v1/ingest/browser-errors', $settings['errorEndpoint'] ?? null );
	}

	public function test_admin_settings_requires_admin_and_capture_js_errors_and_respects_filter(): void {
		$this->state['is_admin'] = true;
		Functions\when( 'get_current_screen' )->justReturn( (object) [ 'id' => 'edit-shop_order' ] );

		self::assertNull( $this->collector()->admin_settings() );

		$collector = $this->collector(
			[],
			[
				'public_key'        => self::PUBLIC_KEY,
				'sample_rate'       => 1.0,
				'capture_js_errors' => true,
			]
		);

		$settings = $collector->admin_settings();
		self::assertSame(
			[
				'endpoint'        => 'https://logger.example/api/v1/ingest/vitals',
				'errorEndpoint'   => 'https://logger.example/api/v1/ingest/browser-errors',
				'key'             => self::PUBLIC_KEY,
				'sampleRate'      => 0.0,
				'measureVitals'   => false,
				'captureJsErrors' => true,
				'pageType'        => 'admin:edit-shop_order',
			],
			$settings
		);

		Filters\expectApplied( Collector::ADMIN_FILTER )->once()->andReturn( false );
		self::assertNull( $collector->admin_settings() );
	}

	public function test_enqueue_admin_prints_errors_only_inline_config_when_enabled(): void {
		$this->state['is_admin'] = true;
		Functions\when( 'get_current_screen' )->justReturn( (object) [ 'id' => 'dashboard' ] );
		Functions\expect( 'wp_register_script' )->once()->with(
			Collector::HANDLE,
			self::SCRIPT,
			[],
			Mockery::type( 'string' ),
			[
				'in_footer' => true,
				'strategy'  => 'defer',
			]
		);
		Functions\expect( 'wp_add_inline_script' )->once()->with(
			Collector::HANDLE,
			Mockery::on(
				static fn ( string $inline ): bool => str_contains( $inline, '"measureVitals":false' )
					&& str_contains( $inline, '"captureJsErrors":true' )
					&& str_contains( $inline, '"pageType":"admin:dashboard"' )
			),
			'before'
		);
		Functions\expect( 'wp_enqueue_script' )->once()->with( Collector::HANDLE );

		$this->collector(
			[],
			[
				'public_key'        => self::PUBLIC_KEY,
				'sample_rate'       => 1.0,
				'capture_js_errors' => true,
			]
		)->enqueue_admin();
	}

	public function test_skips_known_bots_unless_filter_allows(): void {
		$prev                       = $_SERVER['HTTP_USER_AGENT'] ?? null;
		$_SERVER['HTTP_USER_AGENT'] = 'meta-externalagent/1.1';
		BotClassifier::reset_cache();
		try {
			self::assertNull( $this->collector()->settings() );

			Filters\expectApplied( Collector::BOT_FILTER )->once()->with( true, 'meta_external_agent' )->andReturn( false );
			self::assertNotNull( $this->collector()->settings() );
		} finally {
			if ( null === $prev ) {
				unset( $_SERVER['HTTP_USER_AGENT'] );
			} else {
				$_SERVER['HTTP_USER_AGENT'] = $prev;
			}
			BotClassifier::reset_cache();
		}
	}
}
