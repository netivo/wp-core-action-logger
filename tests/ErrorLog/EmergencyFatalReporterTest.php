<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\ErrorLog;

use Brain\Monkey\Functions;
use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\ErrorLog\EmergencyFatalReporter;
use Netivo\Module\ActionLogger\Payload\ErrorPayload;
use Netivo\Module\ActionLogger\Tests\TestCase;

final class EmergencyFatalReporterTest extends TestCase {
	private const KEY = 'nt_live_0123456789abcdef0123456789abcdef';

	private string $lock_dir;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'get_bloginfo' )->justReturn( '6.7.1' );
		Functions\when( 'wp_doing_cron' )->justReturn( false );

		$this->lock_dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nt-mod-fatal-test-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->lock_dir, 0777, true );
	}

	protected function tearDown(): void {
		$files = glob( $this->lock_dir . DIRECTORY_SEPARATOR . '*' );
		if ( is_array( $files ) ) {
			foreach ( $files as $file ) {
				@unlink( $file );
			}
		}
		@rmdir( $this->lock_dir );
		parent::tearDown();
	}

	private function active_config( array $overrides = [] ): Config {
		return Config::from_array(
			array_merge(
				[
					'api_url'                  => 'https://logger.example.com',
					'api_key'                  => self::KEY,
					'emergency_fatal_cooldown' => 60,
				],
				$overrides
			)
		);
	}

	public function test_register_early_hooks_shutdown_and_php_error_filter_once(): void {
		$reporter = new EmergencyFatalReporter( $this->active_config(), null, $this->lock_dir );

		Functions\expect( 'register_shutdown_function' )->once()->with( [ $reporter, 'handle_early_shutdown' ] );
		Functions\expect( 'add_filter' )->once()->with( 'wp_should_handle_php_error', [ $reporter, 'on_early_should_handle_php_error' ], 1, 2 );
		Functions\expect( 'set_error_handler' )->once()->with( [ $reporter, 'handle_early_error' ], EmergencyFatalReporter::NON_FATAL_TYPES )->andReturn( null );

		$reporter->register_early();
		$reporter->register_early();
	}

	public function test_handle_early_error_buffers_under_error_reporting_zero_and_drains_on_boot(): void {
		Functions\when( 'error_reporting' )->justReturn( 0 );
		$reporter = new EmergencyFatalReporter( $this->active_config(), null, $this->lock_dir );

		self::assertFalse( $reporter->handle_early_error( E_WARNING, 'Early warning', '/wp-content/themes/early/functions.php', 12 ) );
		self::assertFalse( $reporter->handle_early_error( E_WARNING, 'Early warning', '/wp-content/themes/early/functions.php', 12 ) );
		self::assertFalse( $reporter->handle_early_error( E_DEPRECATED, 'Early deprecated', '/wp-content/themes/early/functions.php', 20 ) );

		$reporter->mark_booted();
		self::assertFalse( $reporter->handle_early_error( E_NOTICE, 'After boot', '/x.php', 1 ) );

		$drained = $reporter->drain_early_errors();
		self::assertCount( 2, $drained );
		$first  = $drained[0]->to_array();
		$second = $drained[1]->to_array();
		self::assertSame( 'runtime_error', $first['source'] );
		self::assertSame( 'warning', $first['level'] );
		self::assertSame( 2, $first['occurrences'] );
		self::assertSame( 'pre_boot', $first['metadata']['bootstrap_stage'] );
		self::assertSame( 'E_WARNING', $first['metadata']['php_errno'] );
		self::assertSame( 'deprecated', $second['level'] );
		self::assertSame( [], $reporter->drain_early_errors() );
	}

	public function test_on_early_should_handle_php_error_sends_fatal_and_prevents_duplicate_shutdown_send(): void {
		$sent   = [];
		$sender = static function ( string $endpoint, array $body, array $headers, int $timeout ) use ( &$sent ): bool {
			$sent[] = compact( 'endpoint', 'body', 'headers', 'timeout' );

			return true;
		};

		$reporter = new EmergencyFatalReporter( $this->active_config(), $sender, $this->lock_dir, static fn (): int => 1_700_000_000 );
		$error    = [ 'type' => E_ERROR, 'message' => 'Call to undefined function broken_theme_fn()', 'file' => '/wp-content/themes/broken/functions.php', 'line' => 42 ];

		self::assertTrue( $reporter->on_early_should_handle_php_error( true, $error ) );
		self::assertCount( 1, $sent );
		self::assertSame( 'https://logger.example.com/api/v1/ingest/errors', $sent[0]['endpoint'] );
		self::assertSame( 'Bearer ' . self::KEY, $sent[0]['headers']['Authorization'] );
		self::assertSame( 'runtime_fatal', $sent[0]['body']['errors'][0]['source'] );
		self::assertSame( 'fatal', $sent[0]['body']['errors'][0]['level'] );
		self::assertSame( 'pre_boot', $sent[0]['body']['errors'][0]['metadata']['bootstrap_stage'] );
		self::assertTrue( $sent[0]['body']['errors'][0]['metadata']['emergency_delivery'] );

		Functions\when( 'error_get_last' )->justReturn( $error );
		$reporter->handle_early_shutdown();
		self::assertCount( 1, $sent );
	}

	public function test_handle_early_shutdown_reports_parse_error_and_ignores_warnings(): void {
		$sent     = [];
		$sender   = static function ( string $endpoint, array $body ) use ( &$sent ): bool {
			$sent[] = $body;

			return true;
		};
		$reporter = new EmergencyFatalReporter( $this->active_config(), $sender, $this->lock_dir, static fn (): int => 1_700_000_000 );

		Functions\when( 'error_get_last' )->justReturn( [ 'type' => E_WARNING, 'message' => 'warn', 'file' => '/x.php', 'line' => 1 ] );
		$reporter->handle_early_shutdown();
		self::assertCount( 0, $sent );

		Functions\when( 'error_get_last' )->justReturn( [ 'type' => E_PARSE, 'message' => 'syntax error', 'file' => '/wp-content/themes/bad/functions.php', 'line' => 7 ] );
		$reporter->handle_early_shutdown();
		self::assertCount( 1, $sent );
		self::assertSame( 'parse', $sent[0]['errors'][0]['level'] );
	}

	public function test_rate_limit_allows_one_emergency_request_per_cooldown_across_requests(): void {
		$now    = 1_700_000_000;
		$sent   = 0;
		$sender = static function () use ( &$sent ): bool {
			++$sent;

			return true;
		};
		$clock  = static function () use ( &$now ): int {
			return $now;
		};

		$config  = $this->active_config( [ 'emergency_fatal_cooldown' => 60 ] );
		$payload = ErrorPayload::create( 'runtime_fatal', 'fatal', 'Permanent fatal', '/x.php', 1 );

		$r1 = new EmergencyFatalReporter( $config, $sender, $this->lock_dir, $clock );
		self::assertTrue( $r1->send_payload( $payload, false ) );
		self::assertSame( 1, $sent );

		$now += 30;
		$r2   = new EmergencyFatalReporter( $config, $sender, $this->lock_dir, $clock );
		self::assertFalse( $r2->send_payload( $payload, false ) );
		self::assertSame( 1, $sent );

		$now += 30;
		$r3   = new EmergencyFatalReporter( $config, $sender, $this->lock_dir, $clock );
		self::assertTrue( $r3->send_payload( $payload, false ) );
		self::assertSame( 2, $sent );
	}

	public function test_mark_booted_and_deactivate_suppress_pre_boot_callbacks(): void {
		$sent     = 0;
		$sender   = static function () use ( &$sent ): bool {
			++$sent;

			return true;
		};
		$error    = [ 'type' => E_ERROR, 'message' => 'Boom', 'file' => '/x.php', 'line' => 1 ];
		$reporter = new EmergencyFatalReporter( $this->active_config(), $sender, $this->lock_dir, static fn (): int => 1_700_000_000 );

		$reporter->mark_booted();
		Functions\when( 'error_get_last' )->justReturn( $error );
		$reporter->handle_early_shutdown();
		self::assertTrue( $reporter->on_early_should_handle_php_error( true, $error ) );
		self::assertSame( 0, $sent );

		$reporter->deactivate();
		self::assertFalse( $reporter->send_payload( ErrorPayload::create( 'runtime_fatal', 'fatal', 'Boom', '/x.php', 1 ), false ) );
		self::assertSame( 0, $sent );
	}

	public function test_zero_cooldown_disables_emergency_http_delivery(): void {
		$sent     = 0;
		$sender   = static function () use ( &$sent ): bool {
			++$sent;

			return true;
		};
		$reporter = new EmergencyFatalReporter(
			$this->active_config( [ 'emergency_fatal_cooldown' => 0 ] ),
			$sender,
			$this->lock_dir,
			static fn (): int => 1_700_000_000
		);

		self::assertFalse( $reporter->send_payload( ErrorPayload::create( 'runtime_fatal', 'fatal', 'Boom', '/x.php', 1 ), false ) );
		self::assertSame( 0, $sent );
	}

	public function test_falls_back_to_transient_rate_limit_when_lock_directory_is_unwritable(): void {
		$sent   = 0;
		$sender = static function () use ( &$sent ): bool {
			++$sent;

			return true;
		};

		$GLOBALS['wpdb'] = new \stdClass();
		$transient       = false;

		Functions\when( 'get_transient' )->alias(
			static function () use ( &$transient ) {
				return $transient;
			}
		);
		Functions\when( 'set_transient' )->alias(
			static function ( string $key, mixed $value ) use ( &$transient ): bool {
				unset( $key );
				$transient = $value;

				return true;
			}
		);

		try {
			$missing_dir = $this->lock_dir . DIRECTORY_SEPARATOR . 'does-not-exist';
			$payload     = ErrorPayload::create( 'runtime_fatal', 'fatal', 'Boom', '/x.php', 1 );

			$r1 = new EmergencyFatalReporter( $this->active_config(), $sender, $missing_dir, static fn (): int => 1_700_000_000 );
			self::assertTrue( $r1->send_payload( $payload, false ) );

			$r2 = new EmergencyFatalReporter( $this->active_config(), $sender, $missing_dir, static fn (): int => 1_700_000_010 );
			self::assertFalse( $r2->send_payload( $payload, false ) );
			self::assertSame( 1, $sent );
		} finally {
			unset( $GLOBALS['wpdb'] );
		}
	}
}
