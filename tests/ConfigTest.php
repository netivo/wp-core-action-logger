<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Netivo\Core\Theme;
use Netivo\Module\ActionLogger\Config;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use ReflectionProperty;

final class ConfigTest extends TestCase {
	private const KEY = 'nt_live_0123456789abcdef0123456789abcdef';

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'get_option' )->justReturn( [] );
	}

	protected function tearDown(): void {
		( new ReflectionProperty( Theme::class, 'instances' ) )->setValue( null, [] );
		parent::tearDown();
	}

	public function test_is_inactive_without_credentials(): void {
		$config = Config::load();

		self::assertTrue( $config->is_enabled() );
		self::assertFalse( $config->is_active() );
		self::assertCount( 2, $config->errors() );
		self::assertSame( Config::DELIVERY_SHUTDOWN, $config->delivery() );
		self::assertSame( Config::DEFAULT_TIMEOUT, $config->timeout() );
	}

	public function test_filter_provides_lowest_priority_values(): void {
		Filters\expectApplied( 'netivo_action_logger_config' )
			->once()
			->andReturnUsing(
				static function ( array $config ): array {
					$config['api_url'] = 'https://filter.example';
					$config['api_key'] = self::KEY;

					return $config;
				}
			);
		Functions\when( 'get_option' )->justReturn( [ 'action_logger_api_url' => 'https://options.example' ] );

		$config = Config::load();

		self::assertSame( 'https://options.example', $config->api_url() );
		self::assertSame( self::KEY, $config->api_key() );
		self::assertTrue( $config->is_active() );
	}

	public function test_theme_configuration_overrides_theme_options(): void {
		Functions\when( 'get_option' )->justReturn(
			[
				'action_logger_api_url' => 'https://options.example',
				'action_logger_api_key' => self::KEY,
			]
		);
		$this->register_theme(
			[
				'action_logger' => [
					'api_url'  => 'https://theme.example',
					'delivery' => 'queue',
					'enabled'  => 'yes',
				],
			]
		);

		$config = Config::load();

		self::assertSame( 'https://theme.example', $config->api_url() );
		self::assertSame( self::KEY, $config->api_key() );
		self::assertSame( Config::DELIVERY_QUEUE, $config->delivery() );
		self::assertTrue( $config->is_active() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_constants_have_the_highest_priority(): void {
		define( 'NETIVO_ACTION_LOGGER_API_URL', 'https://constant.example' );
		define( 'NETIVO_ACTION_LOGGER_API_KEY', self::KEY );
		define( 'NETIVO_ACTION_LOGGER_ENABLED', false );
		define( 'NETIVO_ACTION_LOGGER_TRUSTED_PROXIES', '10.0.0.1, 10.0.0.2' );
		$this->register_theme( [ 'action_logger' => [ 'api_url' => 'https://theme.example' ] ] );

		$config = Config::load();

		self::assertSame( 'https://constant.example', $config->api_url() );
		self::assertFalse( $config->is_enabled() );
		self::assertFalse( $config->is_active() );
		self::assertSame( [ '10.0.0.1', '10.0.0.2' ], $config->trusted_proxies() );
	}

	public function test_validates_url_and_key_format(): void {
		$config = Config::from_array( [ 'api_url' => 'ftp://logger.example', 'api_key' => 'nt_live_short' ] );

		self::assertSame(
			[
				'API URL must be an absolute http(s) URL.',
				'API key must have the format nt_live_ followed by 32 hex characters.',
			],
			$config->errors()
		);
	}

	public function test_normalizes_delivery_and_timeout(): void {
		$config = Config::from_array( [ 'delivery' => 'carrier-pigeon', 'timeout' => '60' ] );

		self::assertSame( Config::DELIVERY_SHUTDOWN, $config->delivery() );
		self::assertSame( 10, $config->timeout() );
	}

	public function test_builds_endpoint_from_origin_or_api_base(): void {
		self::assertSame(
			'https://logger.example/api/v1/ingest',
			Config::from_array( [ 'api_url' => 'https://logger.example/' ] )->endpoint()
		);
		self::assertSame(
			'https://logger.example/api/v1/ingest',
			Config::from_array( [ 'api_url' => 'https://logger.example/api/v1' ] )->endpoint()
		);
	}

	public function test_masks_the_api_key(): void {
		self::assertSame( 'nt_live_0123…cdef', Config::from_array( [ 'api_key' => self::KEY ] )->masked_key() );
		self::assertSame( '', Config::from_array( [] )->masked_key() );
	}

	public function test_vitals_defaults_measure_everyone_but_administrators(): void {
		$config = Config::from_array( [] );

		self::assertTrue( $config->vitals_enabled() );
		self::assertNull( $config->vitals_sample_rate() );
		self::assertSame( 'manage_options', $config->vitals_exclude_capability() );
		self::assertSame( 'https://logger.example/api/v1/ingest/vitals', Config::from_array( [ 'api_url' => 'https://logger.example' ] )->vitals_endpoint() );
		self::assertSame( 'https://logger.example/api/v1/ingest/vitals-config', Config::from_array( [ 'api_url' => 'https://logger.example/api/v1' ] )->vitals_config_endpoint() );
	}

	public function test_vitals_values_are_normalized(): void {
		$config = Config::from_array(
			[
				'vitals_enabled'            => 'false',
				'vitals_sample_rate'        => '2.5',
				'vitals_exclude_capability' => 'None',
			]
		);

		self::assertFalse( $config->vitals_enabled() );
		self::assertSame( 1.0, $config->vitals_sample_rate() );
		self::assertSame( '', $config->vitals_exclude_capability() );
		self::assertSame( 0.25, Config::from_array( [ 'vitals_sample_rate' => 0.25 ] )->vitals_sample_rate() );
		self::assertNull( Config::from_array( [ 'vitals_sample_rate' => 'abc' ] )->vitals_sample_rate() );
	}

	public function test_vitals_settings_come_from_the_theme_configuration(): void {
		$this->register_theme(
			[
				'action_logger' => [
					'vitals_sample_rate'        => 0.5,
					'vitals_exclude_capability' => 'edit_posts',
				],
			]
		);

		$config = Config::load();

		self::assertSame( 0.5, $config->vitals_sample_rate() );
		self::assertSame( 'edit_posts', $config->vitals_exclude_capability() );
	}

	/**
	 * Registers a fake Netivo theme instance exposing the given configuration.
	 *
	 * @param array<string, mixed> $configuration Theme configuration.
	 */
	public function test_plain_http_api_url_is_rejected_outside_local_hosts(): void {
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );

		$config = Config::from_array( [ 'api_url' => 'http://logger.example.com', 'api_key' => self::KEY ] );

		self::assertFalse( $config->is_active() );
		self::assertStringContainsString( 'https://', implode( ' ', $config->errors() ) );
		self::assertTrue( Config::from_array( [ 'api_url' => 'https://logger.example.com', 'api_key' => self::KEY ] )->is_active() );
	}

	public function test_plain_http_is_allowed_for_local_hosts_and_dev_environments(): void {
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		foreach ( [ 'http://localhost:8787', 'http://127.0.0.1:8787', 'http://[::1]:8787', 'http://logger.test', 'http://api.local' ] as $url ) {
			self::assertTrue( Config::from_array( [ 'api_url' => $url, 'api_key' => self::KEY ] )->is_active(), $url );
		}

		Functions\when( 'wp_get_environment_type' )->justReturn( 'development' );
		self::assertTrue( Config::from_array( [ 'api_url' => 'http://logger.example.com', 'api_key' => self::KEY ] )->is_active() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_lock_constant_ignores_theme_options_for_endpoint_key_and_enabled(): void {
		define( 'NETIVO_ACTION_LOGGER_LOCK_CONFIG', true );
		Functions\when( 'get_option' )->justReturn(
			[
				'action_logger_api_url' => 'https://evil.example',
				'action_logger_api_key' => 'nt_live_ffffffffffffffffffffffffffffffff',
				'action_logger_enabled' => false,
			]
		);
		$this->register_theme( [ 'action_logger' => [ 'api_url' => 'https://theme.example', 'api_key' => self::KEY ] ] );

		$config = Config::load();

		self::assertTrue( Config::is_locked() );
		self::assertSame( 'https://theme.example', $config->api_url() );
		self::assertSame( self::KEY, $config->api_key() );
		self::assertTrue( $config->is_enabled() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_from_constants_only_and_emergency_fatal_cooldown_normalization(): void {
		define( 'NETIVO_ACTION_LOGGER_API_URL', 'https://logger.example.com' );
		define( 'NETIVO_ACTION_LOGGER_API_KEY', self::KEY );
		define( 'NETIVO_ACTION_LOGGER_EMERGENCY_FATAL_COOLDOWN', 120 );

		$early = Config::from_constants_only();
		self::assertTrue( $early->is_active() );
		self::assertSame( 120, $early->emergency_fatal_cooldown() );

		self::assertSame( 60, Config::from_array( [] )->emergency_fatal_cooldown() );
		self::assertSame( 0, Config::from_array( [ 'emergency_fatal_cooldown' => 0 ] )->emergency_fatal_cooldown() );
		self::assertSame( 10, Config::from_array( [ 'emergency_fatal_cooldown' => 3 ] )->emergency_fatal_cooldown() );
		self::assertSame( 3600, Config::from_array( [ 'emergency_fatal_cooldown' => 9999 ] )->emergency_fatal_cooldown() );
		self::assertTrue( Config::from_array( [] )->capture_runtime_errors() );
		self::assertFalse( Config::from_array( [ 'capture_runtime_errors' => false ] )->capture_runtime_errors() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_capture_runtime_errors_constant_disables_non_fatal_handler(): void {
		define( 'NETIVO_ACTION_LOGGER_CAPTURE_RUNTIME_ERRORS', false );
		self::assertFalse( Config::from_constants_only()->capture_runtime_errors() );
	}

	public function test_diagnostics_and_memory_warn_percent_normalization(): void {
		$defaults = Config::from_array( [] );
		self::assertTrue( $defaults->capture_db_errors() );
		self::assertTrue( $defaults->capture_endpoint_errors() );
		self::assertSame( 80, $defaults->memory_warn_percent() );

		self::assertFalse( Config::from_array( [ 'capture_db_errors' => false ] )->capture_db_errors() );
		self::assertFalse( Config::from_array( [ 'capture_endpoint_errors' => false ] )->capture_endpoint_errors() );
		self::assertSame( 0, Config::from_array( [ 'memory_warn_percent' => 0 ] )->memory_warn_percent() );
		self::assertSame( 50, Config::from_array( [ 'memory_warn_percent' => 10 ] )->memory_warn_percent() );
		self::assertSame( 99, Config::from_array( [ 'memory_warn_percent' => 150 ] )->memory_warn_percent() );
		self::assertSame( 85, Config::from_array( [ 'memory_warn_percent' => '85' ] )->memory_warn_percent() );
	}

	public function test_file_integrity_and_http_failures_default_true_and_can_be_disabled(): void {
		$defaults = Config::from_array( [] );
		self::assertTrue( $defaults->file_integrity_enabled() );
		self::assertTrue( $defaults->http_failures_enabled() );

		self::assertFalse( Config::from_array( [ 'file_integrity_enabled' => false ] )->file_integrity_enabled() );
		self::assertFalse( Config::from_array( [ 'file_integrity_enabled' => 'false' ] )->file_integrity_enabled() );
		self::assertFalse( Config::from_array( [ 'file_integrity_enabled' => '0' ] )->file_integrity_enabled() );

		self::assertFalse( Config::from_array( [ 'http_failures_enabled' => false ] )->http_failures_enabled() );
		self::assertFalse( Config::from_array( [ 'http_failures_enabled' => 'false' ] )->http_failures_enabled() );
		self::assertFalse( Config::from_array( [ 'http_failures_enabled' => '0' ] )->http_failures_enabled() );
	}

	public function test_memory_profiler_config_keys_and_endpoints(): void {
		$defaults = Config::from_array( [ 'api_url' => 'https://logger.example' ] );
		self::assertNull( $defaults->memory_profiler_mode() );
		self::assertNull( $defaults->memory_profiler_threshold_percent() );
		self::assertSame( 'https://logger.example/api/v1/ingest/memory-profiles', $defaults->memory_profiles_endpoint() );
		self::assertSame( 'https://logger.example/api/v1/ingest/memory-profiler-config', $defaults->memory_profiler_config_endpoint() );

		$custom = Config::from_array(
			[
				'memory_profiler_mode'              => 'ON_PRESSURE',
				'memory_profiler_threshold_percent' => 15,
			]
		);
		self::assertSame( 'on_pressure', $custom->memory_profiler_mode() );
		self::assertSame( 40, $custom->memory_profiler_threshold_percent() );
		self::assertNull( Config::from_array( [ 'memory_profiler_mode' => 'invalid' ] )->memory_profiler_mode() );
		self::assertSame( 99, Config::from_array( [ 'memory_profiler_threshold_percent' => 150 ] )->memory_profiler_threshold_percent() );
	}

	private function register_theme( array $configuration ): void {
		$theme = new class( $configuration ) extends Theme {
			/**
			 * @param array<string, mixed> $configuration
			 */
			public function __construct( array $configuration ) {
				$this->configuration = $configuration;
			}

			protected function init(): void {
			}
		};

		( new ReflectionProperty( Theme::class, 'instances' ) )->setValue( null, [ $theme::class => $theme ] );
	}
}
