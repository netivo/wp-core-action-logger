<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\ErrorLog;

use Brain\Monkey\Functions;
use Mockery;
use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\ErrorLog\EmergencyFatalReporter;
use Netivo\Module\ActionLogger\ErrorLog\RuntimeInterceptor;
use Netivo\Module\ActionLogger\Payload\ErrorPayload;
use Netivo\Module\ActionLogger\Tests\TestCase;
use Netivo\Module\ActionLogger\Transport\ErrorSink;
use RuntimeException;
use Throwable;

final class RuntimeInterceptorTest extends TestCase {
	public function test_register_hooks_shutdown_and_chains_the_previous_exception_handler(): void {
		$sink = Mockery::mock( ErrorSink::class );
		$sink->shouldReceive( 'dispatch' )->once();
		$interceptor = new RuntimeInterceptor( $sink );

		$previous_called_with = null;
		$previous              = function ( Throwable $e ) use ( &$previous_called_with ): void {
			$previous_called_with = $e;
		};

		Functions\expect( 'add_action' )->once()->with( 'shutdown', [ $interceptor, 'handle_fatal' ], 1 );
		Functions\expect( 'set_exception_handler' )->once()->with( [ $interceptor, 'handle_exception' ] )->andReturn( $previous );
		Functions\expect( 'set_error_handler' )->once()->with( [ $interceptor, 'handle_error' ], RuntimeInterceptor::NON_FATAL_TYPES )->andReturn( null );

		$interceptor->register();

		$exception = new RuntimeException( 'boom' );
		$interceptor->handle_exception( $exception );

		self::assertSame( $exception, $previous_called_with );
	}

	public function test_handle_fatal_reports_a_fatal_error(): void {
		$captured = null;
		$sink     = Mockery::mock( ErrorSink::class );
		$sink->shouldReceive( 'dispatch' )->once()->with(
			Mockery::on(
				function ( ErrorPayload $payload ) use ( &$captured ): bool {
					$captured = $payload;

					return true;
				}
			)
		);

		Functions\when( 'error_get_last' )->justReturn( [ 'type' => E_ERROR, 'message' => 'Out of memory', 'file' => '/x.php', 'line' => 10 ] );

		( new RuntimeInterceptor( $sink ) )->handle_fatal();

		self::assertSame( 'fatal', $captured->level() );
	}

	public function test_handle_fatal_maps_a_parse_error_to_the_parse_level(): void {
		$captured = null;
		$sink     = Mockery::mock( ErrorSink::class );
		$sink->shouldReceive( 'dispatch' )->once()->with(
			Mockery::on(
				function ( ErrorPayload $payload ) use ( &$captured ): bool {
					$captured = $payload;

					return true;
				}
			)
		);

		Functions\when( 'error_get_last' )->justReturn( [ 'type' => E_PARSE, 'message' => 'syntax error', 'file' => '/x.php', 'line' => 1 ] );

		( new RuntimeInterceptor( $sink ) )->handle_fatal();

		self::assertSame( 'parse', $captured->level() );
	}

	public function test_handle_fatal_maps_compile_error_to_parse_and_user_error_to_fatal(): void {
		$captured = [];
		$sink     = Mockery::mock( ErrorSink::class );
		$sink->shouldReceive( 'dispatch' )->twice()->with(
			Mockery::on(
				static function ( ErrorPayload $payload ) use ( &$captured ): bool {
					$captured[] = $payload->level();

					return true;
				}
			)
		);

		Functions\when( 'error_get_last' )->justReturn( [ 'type' => E_COMPILE_ERROR, 'message' => 'compile error', 'file' => '/x.php', 'line' => 2 ] );
		( new RuntimeInterceptor( $sink ) )->handle_fatal();

		Functions\when( 'error_get_last' )->justReturn( [ 'type' => E_USER_ERROR, 'message' => 'user error', 'file' => '/x.php', 'line' => 3 ] );
		( new RuntimeInterceptor( $sink ) )->handle_fatal();

		self::assertSame( [ 'parse', 'fatal' ], $captured );
	}

	public function test_handle_fatal_ignores_a_non_fatal_last_error(): void {
		$sink = Mockery::mock( ErrorSink::class );
		$sink->shouldNotReceive( 'dispatch' );

		Functions\when( 'error_get_last' )->justReturn( [ 'type' => E_WARNING, 'message' => 'x', 'file' => '/x.php', 'line' => 1 ] );

		( new RuntimeInterceptor( $sink ) )->handle_fatal();
	}

	public function test_handle_fatal_does_nothing_when_there_is_no_error(): void {
		$sink = Mockery::mock( ErrorSink::class );
		$sink->shouldNotReceive( 'dispatch' );

		Functions\when( 'error_get_last' )->justReturn( null );

		( new RuntimeInterceptor( $sink ) )->handle_fatal();
	}

	public function test_handle_exception_reports_with_the_class_and_message_and_rethrows_without_a_previous_handler(): void {
		$captured = null;
		$sink     = Mockery::mock( ErrorSink::class );
		$sink->shouldReceive( 'dispatch' )->once()->with(
			Mockery::on(
				function ( ErrorPayload $payload ) use ( &$captured ): bool {
					$captured = $payload;

					return true;
				}
			)
		);
		Functions\expect( 'restore_exception_handler' )->never();

		$exception = new RuntimeException( 'boom' );
		try {
			( new RuntimeInterceptor( $sink ) )->handle_exception( $exception );
			self::fail( 'The exception must be re-thrown so PHP reports it natively.' );
		} catch ( RuntimeException $thrown ) {
			self::assertSame( $exception, $thrown );
		}

		self::assertSame( 'fatal', $captured->level() );
	}

	public function test_the_native_uncaught_fatal_is_not_reported_twice(): void {
		$sink = Mockery::mock( ErrorSink::class );
		$sink->shouldReceive( 'dispatch' )->once();
		Functions\when( 'error_get_last' )->justReturn( [ 'type' => E_ERROR, 'message' => 'Uncaught RuntimeException: boom', 'file' => '/x.php', 'line' => 1 ] );

		$interceptor = new RuntimeInterceptor( $sink );
		try {
			$interceptor->handle_exception( new RuntimeException( 'boom' ) );
		} catch ( RuntimeException ) {
			// Expected.
		}
		$interceptor->handle_fatal();
	}

	public function test_stack_trace_never_contains_call_arguments(): void {
		$previous_setting = ini_set( 'zend.exception_ignore_args', '0' );
		$previous_length  = ini_set( 'zend.exception_string_param_max_len', '15' );
		$captured         = null;
		$sink             = Mockery::mock( ErrorSink::class );
		$sink->shouldReceive( 'dispatch' )->once()->with(
			Mockery::on(
				function ( ErrorPayload $payload ) use ( &$captured ): bool {
					$captured = $payload->to_array();

					return true;
				}
			)
		);

		try {
			self::authenticate( null, 'admin', 'S3cret!' );
		} catch ( RuntimeException $e ) {
			self::assertStringContainsString( 'S3cret!', $e->getTraceAsString(), 'Precondition: PHP keeps arguments in this environment.' );
			try {
				( new RuntimeInterceptor( $sink ) )->handle_exception( $e );
			} catch ( RuntimeException ) {
				// Re-thrown on purpose.
			}
		} finally {
			ini_set( 'zend.exception_ignore_args', false === $previous_setting ? '1' : $previous_setting );
			ini_set( 'zend.exception_string_param_max_len', false === $previous_length ? '0' : $previous_length );
		}

		self::assertStringNotContainsString( 'S3cret!', (string) json_encode( $captured ) );
		self::assertStringContainsString( 'authenticate()', $captured['stack_trace'] );
	}

	public function test_wp_should_handle_php_error_reports_the_fatal_and_flushes_buffers_without_changing_the_value(): void {
		$sink = Mockery::mock( ErrorSink::class );
		$sink->shouldReceive( 'dispatch' )->once();
		$flushed = 0;

		$interceptor = new RuntimeInterceptor( $sink, [ static function () use ( &$flushed ): void { ++$flushed; } ] );
		$error       = [ 'type' => E_ERROR, 'message' => 'Out of memory', 'file' => '/x.php', 'line' => 10 ];

		self::assertTrue( $interceptor->on_should_handle_php_error( true, $error ) );
		self::assertFalse( $interceptor->on_should_handle_php_error( false, $error ) );
		self::assertSame( 2, $flushed );

		// The shutdown handler must not report the same fatal again.
		Functions\when( 'error_get_last' )->justReturn( $error );
		$interceptor->handle_fatal();
	}

	public function test_wp_should_handle_php_error_ignores_non_fatal_errors(): void {
		$sink = Mockery::mock( ErrorSink::class );
		$sink->shouldNotReceive( 'dispatch' );

		$interceptor = new RuntimeInterceptor( $sink, [ static function (): void { self::fail( 'No flush expected.' ); } ] );

		self::assertTrue( $interceptor->on_should_handle_php_error( true, [ 'type' => E_WARNING, 'message' => 'x' ] ) );
	}

	public function test_handle_exception_breaks_reentrant_previous_handler_recursion(): void {
		$sink = Mockery::mock( ErrorSink::class );
		$sink->shouldReceive( 'dispatch' )->once();
		$interceptor = new RuntimeInterceptor( $sink );

		$previous = static function ( Throwable $e ) use ( $interceptor ): void {
			$interceptor->handle_exception( $e );
		};

		Functions\expect( 'add_action' )->once()->with( 'shutdown', [ $interceptor, 'handle_fatal' ], 1 );
		Functions\expect( 'set_exception_handler' )->once()->with( [ $interceptor, 'handle_exception' ] )->andReturn( $previous );
		Functions\expect( 'set_error_handler' )->once()->with( [ $interceptor, 'handle_error' ], RuntimeInterceptor::NON_FATAL_TYPES )->andReturn( null );

		$interceptor->register();

		$exception = new RuntimeException( 'boom' );
		try {
			$interceptor->handle_exception( $exception );
			self::fail( 'Re-entrant handle_exception must re-throw the original exception.' );
		} catch ( RuntimeException $thrown ) {
			self::assertSame( $exception, $thrown );
		}
	}

	public function test_handle_error_captures_all_non_fatal_levels_even_when_error_reporting_is_zero(): void {
		$captured = [];
		$sink     = Mockery::mock( ErrorSink::class );
		$sink->shouldReceive( 'dispatch' )->times( 7 )->with(
			Mockery::on(
				function ( ErrorPayload $payload ) use ( &$captured ): bool {
					$captured[] = $payload->to_array();

					return true;
				}
			)
		);

		Functions\when( 'error_reporting' )->justReturn( 0 );
		Functions\when( 'error_get_last' )->justReturn( null );

		$interceptor = new RuntimeInterceptor( $sink );
		$cases       = [
			[ E_WARNING, 'warning', 'E_WARNING' ],
			[ E_USER_WARNING, 'warning', 'E_USER_WARNING' ],
			[ E_RECOVERABLE_ERROR, 'error', 'E_RECOVERABLE_ERROR' ],
			[ E_NOTICE, 'notice', 'E_NOTICE' ],
			[ E_USER_NOTICE, 'notice', 'E_USER_NOTICE' ],
			[ E_DEPRECATED, 'deprecated', 'E_DEPRECATED' ],
			[ E_USER_DEPRECATED, 'deprecated', 'E_USER_DEPRECATED' ],
		];

		foreach ( $cases as $index => [ $errno, $expected_level, $expected_name ] ) {
			self::assertFalse( $interceptor->handle_error( $errno, 'msg ' . $index, '/wp-content/themes/x/x.php', $index + 1 ) );
		}

		$interceptor->handle_fatal();

		self::assertCount( 7, $captured );
		foreach ( $cases as $index => [ $errno, $expected_level, $expected_name ] ) {
			unset( $errno );
			self::assertSame( 'runtime_error', $captured[ $index ]['source'] );
			self::assertSame( $expected_level, $captured[ $index ]['level'] );
			self::assertSame( $expected_name, $captured[ $index ]['metadata']['php_errno'] );
			self::assertNotEmpty( $captured[ $index ]['stack_trace'] );
			self::assertArrayHasKey( 'php_version', $captured[ $index ]['metadata'] );
			self::assertArrayHasKey( 'memory_peak_mb', $captured[ $index ]['metadata'] );
			self::assertArrayHasKey( 'request_context', $captured[ $index ]['metadata'] );
		}
	}

	public function test_handle_error_skips_at_silenced_warnings_but_keeps_recoverable_errors(): void {
		$captured = [];
		$sink     = Mockery::mock( ErrorSink::class );
		$sink->shouldReceive( 'dispatch' )->once()->with(
			Mockery::on(
				function ( ErrorPayload $payload ) use ( &$captured ): bool {
					$captured[] = $payload->to_array();

					return true;
				}
			)
		);

		$silenced_mask = E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR | E_PARSE;
		Functions\when( 'error_reporting' )->justReturn( $silenced_mask );
		Functions\when( 'error_get_last' )->justReturn( null );

		$interceptor = new RuntimeInterceptor( $sink );
		$interceptor->handle_error( E_WARNING, 'fopen failed', '/x.php', 10 );
		$interceptor->handle_error( E_NOTICE, 'silenced notice', '/x.php', 11 );
		$interceptor->handle_error( E_RECOVERABLE_ERROR, 'recoverable error', '/x.php', 12 );
		$interceptor->handle_fatal();

		self::assertCount( 1, $captured );
		self::assertSame( 'error', $captured[0]['level'] );
		self::assertSame( 'E_RECOVERABLE_ERROR', $captured[0]['metadata']['php_errno'] );
	}

	public function test_handle_error_deduplicates_repeats_and_caps_unique_entries_per_request(): void {
		$captured = [];
		$sink     = Mockery::mock( ErrorSink::class );
		$sink->shouldReceive( 'dispatch' )->times( RuntimeInterceptor::MAX_NON_FATAL_PER_REQUEST )->with(
			Mockery::on(
				function ( ErrorPayload $payload ) use ( &$captured ): bool {
					$captured[] = $payload->to_array();

					return true;
				}
			)
		);

		Functions\when( 'error_reporting' )->justReturn( E_ALL );
		Functions\when( 'error_get_last' )->justReturn( null );

		$interceptor = new RuntimeInterceptor( $sink );
		$interceptor->handle_error( E_WARNING, 'Repeated warning', '/x.php', 1 );
		$interceptor->handle_error( E_WARNING, 'Repeated warning', '/x.php', 1 );
		$interceptor->handle_error( E_WARNING, 'Repeated warning', '/x.php', 1 );

		for ( $i = 1; $i <= RuntimeInterceptor::MAX_NON_FATAL_PER_REQUEST + 5; $i++ ) {
			$interceptor->handle_error( E_NOTICE, 'Notice #' . $i, '/x.php', $i + 1 );
		}

		$interceptor->handle_fatal();

		self::assertCount( RuntimeInterceptor::MAX_NON_FATAL_PER_REQUEST, $captured );
		self::assertSame( 3, $captured[0]['occurrences'] );
	}

	public function test_handle_error_chains_previous_handler_and_guards_reentrancy(): void {
		$sink = Mockery::mock( ErrorSink::class );
		$sink->shouldReceive( 'dispatch' )->once();
		Functions\when( 'error_reporting' )->justReturn( 0 );
		Functions\when( 'error_get_last' )->justReturn( null );

		$interceptor  = new RuntimeInterceptor( $sink );
		$chained      = 0;
		$prev_handler = static function ( int $errno, string $errstr, string $errfile, int $errline ) use ( $interceptor, &$chained ): bool {
			++$chained;
			$interceptor->handle_error( $errno, $errstr, $errfile, $errline );

			return true;
		};

		Functions\expect( 'add_action' )->once();
		Functions\expect( 'add_filter' )->once();
		Functions\expect( 'set_exception_handler' )->once()->andReturn( null );
		Functions\expect( 'set_error_handler' )->once()->andReturn( $prev_handler );

		$interceptor->register();

		self::assertTrue( $interceptor->handle_error( E_USER_DEPRECATED, 'old fn', '/x.php', 99 ) );
		self::assertSame( 1, $chained );
		$interceptor->handle_fatal();
	}

	public function test_wp_should_handle_php_error_delivers_via_emergency_reporter_and_flushes_buffers(): void {
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'get_bloginfo' )->justReturn( '6.7.1' );

		$lock_dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nt-mod-ri-test-' . bin2hex( random_bytes( 6 ) );
		mkdir( $lock_dir, 0777, true );

		try {
			$sent   = [];
			$config = Config::from_array(
				[
					'api_url'                  => 'https://logger.example.com',
					'api_key'                  => 'nt_live_0123456789abcdef0123456789abcdef',
					'emergency_fatal_cooldown' => 60,
				]
			);
			$reporter = new EmergencyFatalReporter(
				$config,
				static function ( string $endpoint, array $body ) use ( &$sent ): bool {
					$sent[] = $body;

					return true;
				},
				$lock_dir,
				static fn (): int => 1_700_000_000
			);
			$reporter->mark_booted();

			$sink = Mockery::mock( ErrorSink::class );
			$sink->shouldNotReceive( 'dispatch' );
			$flushed = 0;

			$interceptor = new RuntimeInterceptor( $sink, [ static function () use ( &$flushed ): void { ++$flushed; } ], $reporter );
			$error       = [ 'type' => E_ERROR, 'message' => 'Permanent fatal', 'file' => '/x.php', 'line' => 10 ];

			self::assertTrue( $interceptor->on_should_handle_php_error( true, $error ) );
			self::assertCount( 1, $sent );
			self::assertSame( 1, $flushed );
			self::assertSame( 'runtime', $sent[0]['errors'][0]['metadata']['bootstrap_stage'] );
		} finally {
			foreach ( glob( $lock_dir . DIRECTORY_SEPARATOR . '*' ) ?: [] as $file ) {
				@unlink( $file );
			}
			@rmdir( $lock_dir );
		}
	}

	public function test_wp_should_handle_php_error_falls_back_to_sink_when_emergency_reporter_is_rate_limited(): void {
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'get_bloginfo' )->justReturn( '6.7.1' );

		$lock_dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nt-mod-ri-rl-' . bin2hex( random_bytes( 6 ) );
		mkdir( $lock_dir, 0777, true );

		try {
			$config   = Config::from_array(
				[
					'api_url'                  => 'https://logger.example.com',
					'api_key'                  => 'nt_live_0123456789abcdef0123456789abcdef',
					'emergency_fatal_cooldown' => 0,
				]
			);
			$reporter = new EmergencyFatalReporter( $config, static fn (): bool => true, $lock_dir );
			$reporter->mark_booted();

			$sink = Mockery::mock( ErrorSink::class );
			$sink->shouldReceive( 'dispatch' )->once();
			$flushed = 0;

			$interceptor = new RuntimeInterceptor( $sink, [ static function () use ( &$flushed ): void { ++$flushed; } ], $reporter );
			$error       = [ 'type' => E_ERROR, 'message' => 'Permanent fatal', 'file' => '/x.php', 'line' => 10 ];

			self::assertTrue( $interceptor->on_should_handle_php_error( true, $error ) );
			self::assertSame( 1, $flushed );
		} finally {
			foreach ( glob( $lock_dir . DIRECTORY_SEPARATOR . '*' ) ?: [] as $file ) {
				@unlink( $file );
			}
			@rmdir( $lock_dir );
		}
	}

	public function test_handle_fatal_triggers_emergency_reporter_in_queue_delivery_mode(): void {
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'get_bloginfo' )->justReturn( '6.7.1' );
		Functions\when( 'error_get_last' )->justReturn( [ 'type' => E_ERROR, 'message' => 'Shutdown fatal', 'file' => '/x.php', 'line' => 5 ] );

		$lock_dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nt-mod-ri-q-' . bin2hex( random_bytes( 6 ) );
		mkdir( $lock_dir, 0777, true );

		try {
			$sent   = [];
			$config = Config::from_array(
				[
					'api_url'                  => 'https://logger.example.com',
					'api_key'                  => 'nt_live_0123456789abcdef0123456789abcdef',
					'delivery'                 => Config::DELIVERY_QUEUE,
					'emergency_fatal_cooldown' => 60,
				]
			);
			$reporter = new EmergencyFatalReporter(
				$config,
				static function ( string $endpoint, array $body ) use ( &$sent ): bool {
					$sent[] = $body;

					return true;
				},
				$lock_dir,
				static fn (): int => 1_700_000_000
			);
			$reporter->mark_booted();

			$sink = Mockery::mock( ErrorSink::class );
			$sink->shouldReceive( 'dispatch' )->once();

			$interceptor = new RuntimeInterceptor( $sink, [], $reporter );
			$interceptor->handle_fatal();

			self::assertCount( 1, $sent );
			self::assertSame( 'Shutdown fatal', $sent[0]['errors'][0]['message'] );
		} finally {
			foreach ( glob( $lock_dir . DIRECTORY_SEPARATOR . '*' ) ?: [] as $file ) {
				@unlink( $file );
			}
			@rmdir( $lock_dir );
		}
	}

	public function test_uncaught_exception_then_wp_should_handle_php_error_delivers_exception_payload_via_emergency_reporter(): void {
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'get_bloginfo' )->justReturn( '6.7.1' );

		$lock_dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nt-mod-ri-ex-' . bin2hex( random_bytes( 6 ) );
		mkdir( $lock_dir, 0777, true );

		try {
			$sent   = [];
			$config = Config::from_array(
				[
					'api_url'                  => 'https://logger.example.com',
					'api_key'                  => 'nt_live_0123456789abcdef0123456789abcdef',
					'emergency_fatal_cooldown' => 60,
				]
			);
			$reporter = new EmergencyFatalReporter(
				$config,
				static function ( string $endpoint, array $body ) use ( &$sent ): bool {
					$sent[] = $body;

					return true;
				},
				$lock_dir,
				static fn (): int => 1_700_000_000
			);
			$reporter->mark_booted();

			$sink = Mockery::mock( ErrorSink::class );
			$sink->shouldReceive( 'dispatch' )->once();
			$flushed = 0;

			$interceptor = new RuntimeInterceptor( $sink, [ static function () use ( &$flushed ): void { ++$flushed; } ], $reporter );
			try {
				$interceptor->handle_exception( new RuntimeException( 'kaboom' ) );
			} catch ( RuntimeException ) {
				// Expected.
			}

			$error = [ 'type' => E_ERROR, 'message' => 'Uncaught RuntimeException: kaboom', 'file' => '/x.php', 'line' => 1 ];
			self::assertTrue( $interceptor->on_should_handle_php_error( true, $error ) );
			self::assertCount( 1, $sent );
			self::assertSame( 'runtime_exception', $sent[0]['errors'][0]['source'] );
			self::assertNotEmpty( $sent[0]['errors'][0]['stack_trace'] );
			self::assertSame( 1, $flushed );
		} finally {
			foreach ( glob( $lock_dir . DIRECTORY_SEPARATOR . '*' ) ?: [] as $file ) {
				@unlink( $file );
			}
			@rmdir( $lock_dir );
		}
	}

	public function test_throttles_repeated_deprecated_and_notice_errors_across_requests(): void {
		$transients = [];
		Functions\when( 'get_transient' )->alias(
			static function ( string $key ) use ( &$transients ) {
				return $transients[ $key ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			static function ( string $key, mixed $value ) use ( &$transients ): bool {
				$transients[ $key ] = $value;
				return true;
			}
		);

		$sink = Mockery::mock( ErrorSink::class );
		$sink->shouldReceive( 'dispatch' )->times( 3 );

		$interceptor = new RuntimeInterceptor( $sink );
		// First request: deprecated + warning both dispatch.
		$interceptor->handle_error( E_DEPRECATED, 'Dynamic property', '/app/a.php', 10 );
		$interceptor->handle_error( E_WARNING, 'Division by zero', '/app/b.php', 20 );
		$interceptor->flush_non_fatal_errors();

		// Second request: same deprecated is suppressed by cooldown; warning still dispatches.
		$interceptor->handle_error( E_DEPRECATED, 'Dynamic property', '/app/a.php', 10 );
		$interceptor->handle_error( E_WARNING, 'Division by zero', '/app/b.php', 20 );
		$interceptor->flush_non_fatal_errors();
	}

	public function test_fatal_timeout_includes_rich_context_while_non_fatal_stays_lightweight(): void {
		$saved_post    = $_POST;
		$saved_server  = $_SERVER;
		$saved_filters = $GLOBALS['wp_current_filter'] ?? null;
		$saved_wpdb    = $GLOBALS['wpdb'] ?? null;

		try {
			Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
			Functions\when( 'wp_doing_cron' )->justReturn( false );
			Functions\when( 'wp_doing_ajax' )->justReturn( true );

			$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - 30.1;
			$_SERVER['REQUEST_URI']        = '/wp-admin/admin-ajax.php';
			$_POST['action']               = 'slow_sync_job';
			$GLOBALS['wp_current_filter']  = [ 'init', 'wp_ajax_slow_sync_job', 'shutdown' ];

			$wpdb              = new \stdClass();
			$wpdb->num_queries = 1500;
			$wpdb->last_query  = "SELECT * FROM wp_postmeta WHERE post_id = 42 AND meta_key = 'sync_lock'";
			$GLOBALS['wpdb']   = $wpdb;

			$collector = new \Netivo\Module\ActionLogger\ErrorLog\FatalContextCollector();
			$collector->on_http_request_args( [ 'method' => 'POST' ], 'https://remote.example.com/hook?secret=xyz' );

			$captured = [];
			$sink     = Mockery::mock( ErrorSink::class );
			$sink->shouldReceive( 'dispatch' )->twice()->with(
				Mockery::on(
					function ( ErrorPayload $payload ) use ( &$captured ): bool {
						$captured[] = $payload->to_array();

						return true;
					}
				)
			);

			Functions\when( 'error_get_last' )->justReturn(
				[
					'type'    => E_ERROR,
					'message' => 'Maximum execution time of 30 seconds exceeded',
					'file'    => '/wp-includes/class-wpdb.php',
					'line'    => 2345,
				]
			);

			$interceptor = new RuntimeInterceptor( $sink, [], null, true, $collector );
			$interceptor->handle_error( E_WARNING, 'Minor warning', '/app/a.php', 5 );
			$interceptor->handle_fatal();

			$by_source = [];
			foreach ( $captured as $entry ) {
				$by_source[ $entry['source'] ] = $entry;
			}

			self::assertArrayHasKey( 'runtime_fatal', $by_source );
			$fatal_meta = $by_source['runtime_fatal']['metadata'];
			self::assertSame( 'init → wp_ajax_slow_sync_job', $fatal_meta['active_hooks'] );
			self::assertSame( 'slow_sync_job', $fatal_meta['ajax_action'] );
			self::assertSame( 1500, $fatal_meta['db_queries'] );
			self::assertSame( 'SELECT * FROM wp_postmeta WHERE post_id = ? AND meta_key = ?', $fatal_meta['last_query'] );
			self::assertArrayHasKey( 'max_execution_time', $fatal_meta );
			self::assertGreaterThanOrEqual( 29000, $fatal_meta['elapsed_ms'] );
			self::assertStringStartsWith( 'POST remote.example.com/hook (', $fatal_meta['http_in_flight'] );

			self::assertArrayHasKey( 'runtime_error', $by_source );
			$warn_meta = $by_source['runtime_error']['metadata'];
			self::assertArrayNotHasKey( 'last_query', $warn_meta );
			self::assertArrayNotHasKey( 'active_hooks', $warn_meta );
		} finally {
			$_POST   = $saved_post;
			$_SERVER = $saved_server;
			if ( null === $saved_filters ) {
				unset( $GLOBALS['wp_current_filter'] );
			} else {
				$GLOBALS['wp_current_filter'] = $saved_filters;
			}
			if ( null === $saved_wpdb ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				$GLOBALS['wpdb'] = $saved_wpdb;
			}
		}
	}

	private static function authenticate( mixed $user, string $login, string $password ): never {
		throw new RuntimeException( 'denied ' . strlen( $login . $password ) . ( null === $user ? '' : 'u' ) );
	}
}
