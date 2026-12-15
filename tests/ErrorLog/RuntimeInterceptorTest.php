<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\ErrorLog;

use Brain\Monkey\Functions;
use Mockery;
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

		$interceptor->register();

		$exception = new RuntimeException( 'boom' );
		try {
			$interceptor->handle_exception( $exception );
			self::fail( 'Re-entrant handle_exception must re-throw the original exception.' );
		} catch ( RuntimeException $thrown ) {
			self::assertSame( $exception, $thrown );
		}
	}

	private static function authenticate( mixed $user, string $login, string $password ): never {
		throw new RuntimeException( 'denied ' . strlen( $login . $password ) . ( null === $user ? '' : 'u' ) );
	}
}
