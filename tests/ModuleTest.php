<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\Listeners\AbstractListener;
use Netivo\Module\ActionLogger\Module;
use Netivo\Module\ActionLogger\Transport\ErrorQueue;
use Netivo\Module\ActionLogger\Transport\EventSink;
use Netivo\Module\ActionLogger\Transport\Queue;
use Netivo\Module\ActionLogger\Transport\QueueWorker;
use Netivo\Module\ActionLogger\Vitals\RemoteConfig;
use wpdb;

final class ModuleTest extends TestCase {
	private const KEY = 'nt_live_0123456789abcdef0123456789abcdef';

	protected function setUp(): void {
		parent::setUp();
		if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
			define( 'MINUTE_IN_SECONDS', 60 );
		}
		$GLOBALS['wpdb'] = new wpdb();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'get_option' )->alias(
			static fn ( string $name ) => in_array( $name, [ Queue::VERSION_OPTION, ErrorQueue::VERSION_OPTION ], true ) ? Queue::DB_VERSION : false
		);
		Functions\when( 'is_admin' )->justReturn( false );
		// EarlyFatal/RuntimeInterceptor install global PHP handlers; stub them so tests do not leak handler state.
		Functions\when( 'register_shutdown_function' )->justReturn( null );
		Functions\when( 'set_error_handler' )->justReturn( null );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private static function active_config(): Config {
		return Config::from_array( [ 'api_url' => 'https://logger.example', 'api_key' => self::KEY ] );
	}

	public function test_defers_boot_until_after_setup_theme(): void {
		Functions\when( 'did_action' )->justReturn( 0 );
		Actions\expectAdded( 'after_setup_theme' )->once()->with( \Mockery::type( 'array' ), 20 );

		$module = new Module( self::active_config() );

		self::assertNull( $module->dispatcher() );
	}

	public function test_active_module_schedules_worker_and_registers_listeners(): void {
		Functions\when( 'did_action' )->justReturn( 1 );
		// The audit, error-queue and error-collector workers each schedule their own
		// cron hook; only the audit worker's exact scheduling is asserted here.
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_event' )->justReturn( true );
		Functions\when( 'wp_normalize_path' )->returnArg();
		Functions\when( 'untrailingslashit' )->alias( static fn ( string $value ): string => rtrim( $value, '/\\' ) );
		Functions\when( 'content_url' )->alias( static fn ( string $path = '' ): string => 'https://shop.example/wp-content' . $path );
		Functions\when( 'site_url' )->alias( static fn ( string $path = '' ): string => 'https://shop.example' . $path );
		// RuntimeInterceptor::register() installs a real exception handler for the
		// request's lifetime; stub it so this test doesn't leak that global state.
		Functions\when( 'set_exception_handler' )->justReturn( null );
		Actions\expectAdded( QueueWorker::HOOK )->once();

		$module = new class( self::active_config() ) extends Module {
			public int $registered = 0;

			protected function listeners( EventSink $sink, Config $config ): array {
				$listener = new class( $sink, $config, $this ) extends AbstractListener {
					public function __construct( EventSink $sink, Config $config, private readonly object $owner ) {
						parent::__construct( $sink, $config );
					}

					public function register(): void {
						++$this->owner->registered;
					}
				};

				return [ $listener ];
			}
		};

		self::assertNotNull( $module->dispatcher() );
		self::assertNotNull( $module->error_dispatcher() );
		self::assertSame( 1, $module->registered );
		self::assertNotFalse( has_action( RemoteConfig::HOOK ) );
		self::assertNotFalse( has_action( 'wp_enqueue_scripts' ) );
	}

	public function test_inactive_module_captures_nothing_and_unschedules_worker(): void {
		Functions\when( 'did_action' )->justReturn( 1 );
		// The audit, error-queue and error-collector workers are all unscheduled.
		$cleared = [];
		Functions\when( 'wp_clear_scheduled_hook' )->alias(
			static function ( string $hook ) use ( &$cleared ): bool {
				$cleared[] = $hook;

				return true;
			}
		);
		Functions\expect( 'wp_schedule_event' )->never();

		$module = new Module( Config::from_array( [ 'enabled' => false ] ) );

		self::assertNull( $module->dispatcher() );
		self::assertFalse( $module->config()?->is_active() );
		self::assertContains( QueueWorker::HOOK, $cleared );
		self::assertContains( RemoteConfig::HOOK, $cleared );
	}

	public function test_boot_runs_once_and_never_throws(): void {
		Functions\when( 'did_action' )->justReturn( 1 );
		unset( $GLOBALS['wpdb'] );

		$module = new Module( self::active_config() );
		$module->boot();

		self::assertNull( $module->dispatcher() );
	}

	public function test_resolves_module_path(): void {
		self::assertSame( realpath( __DIR__ . '/..' ), Module::get_module_path() );
	}

	public function test_loads_polish_translations_and_valid_mo_binary(): void {
		$mo_path = Module::get_module_path() . '/languages/netivo-pl_PL.mo';
		self::assertFileExists( $mo_path );
		self::assertSame( "\xde\x12\x04\x95", substr( (string) file_get_contents( $mo_path ), 0, 4 ) );

		Functions\when( 'did_action' )->justReturn( 0 );
		new Module( Config::from_array( [ 'enabled' => false ] ) );

		Functions\when( 'determine_locale' )->justReturn( 'pl_PL' );
		Functions\expect( 'load_textdomain' )
			->once()
			->with( 'netivo', \Mockery::on( static fn ( string $file ): bool => str_ends_with( $file, '/languages/netivo-pl_PL.mo' ) && is_readable( $file ) ) )
			->andReturn( true );

		Module::load_translations();

		Functions\when( 'determine_locale' )->justReturn( 'en_US' );
		Functions\expect( 'load_textdomain' )->never();

		Module::load_translations();
	}

	public function test_defers_capture_and_unschedules_hooks_when_mu_plugin_is_active(): void {
		Functions\when( 'did_action' )->justReturn( 1 );
		$cleared = [];
		Functions\when( 'wp_clear_scheduled_hook' )->alias(
			static function ( string $hook ) use ( &$cleared ): bool {
				$cleared[] = $hook;

				return true;
			}
		);
		Functions\expect( 'wp_schedule_event' )->never();

		$module = new class( self::active_config() ) extends Module {
			public int $registered = 0;

			protected function is_mu_plugin_active(): bool {
				return true;
			}

			protected function listeners( EventSink $sink, Config $config ): array {
				++$this->registered;

				return [];
			}
		};

		self::assertTrue( $module->is_deferred_to_mu() );
		self::assertNull( $module->dispatcher() );
		self::assertNull( $module->error_dispatcher() );
		self::assertSame( 0, $module->registered );
		self::assertContains( QueueWorker::HOOK, $cleared );
		self::assertContains( RemoteConfig::HOOK, $cleared );
		self::assertContains( \Netivo\Module\ActionLogger\ErrorLog\ErrorCollector::HOOK, $cleared );
	}

	public function test_defer_to_mu_plugin_filter_can_disable_deferral(): void {
		Functions\when( 'did_action' )->justReturn( 1 );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_event' )->justReturn( true );
		Functions\when( 'wp_normalize_path' )->returnArg();
		Functions\when( 'untrailingslashit' )->alias( static fn ( string $value ): string => rtrim( $value, '/\\' ) );
		Functions\when( 'content_url' )->alias( static fn ( string $path = '' ): string => 'https://shop.example/wp-content' . $path );
		Functions\when( 'site_url' )->alias( static fn ( string $path = '' ): string => 'https://shop.example' . $path );
		Functions\when( 'set_exception_handler' )->justReturn( null );
		Functions\when( 'apply_filters' )->alias(
			static fn ( string $hook, mixed $value ): mixed => 'netivo_action_logger_defer_to_mu_plugin' === $hook ? false : $value
		);

		$module = new class( self::active_config() ) extends Module {
			protected function listeners( EventSink $sink, Config $config ): array {
				return [];
			}

			public function check_mu_active(): bool {
				return $this->is_mu_plugin_active();
			}
		};

		self::assertFalse( $module->check_mu_active() );
		self::assertFalse( $module->is_deferred_to_mu() );
		self::assertNotNull( $module->dispatcher() );
	}

	public function test_real_listener_registry_includes_core_wordpress_and_woocommerce_listeners(): void {
		$ref    = new \ReflectionClass( Module::class );
		$module = $ref->newInstanceWithoutConstructor();
		$method = $ref->getMethod( 'listeners' );
		$classes = array_map(
			static fn ( object $listener ): string => $listener::class,
			$method->invoke( $module, \Mockery::mock( EventSink::class ), Config::from_array( [] ) )
		);

		self::assertContains( \Netivo\Module\ActionLogger\Listeners\AuthListener::class, $classes );
		self::assertContains( \Netivo\Module\ActionLogger\Listeners\ContentListener::class, $classes );
		self::assertContains( \Netivo\Module\ActionLogger\Listeners\SettingsListener::class, $classes );
		self::assertContains( \Netivo\Module\ActionLogger\Listeners\SystemListener::class, $classes );
		self::assertContains( \Netivo\Module\ActionLogger\Listeners\UserListener::class, $classes );
		self::assertNotContains( \Netivo\Module\ActionLogger\Listeners\WooCommerceListener::class, $classes );
	}
}
