<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Performance;

use Brain\Monkey\Functions;
use Mockery;
use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\Payload\ErrorPayload;
use Netivo\Module\ActionLogger\Performance\ResourcePressureMonitor;
use Netivo\Module\ActionLogger\Tests\TestCase;
use Netivo\Module\ActionLogger\Transport\ErrorSink;

final class ResourcePressureMonitorTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
	}

	public function test_parses_memory_limits_and_counts_input_vars(): void {
		self::assertSame( 0, ResourcePressureMonitor::parse_bytes( '-1' ) );
		self::assertSame( 524288, ResourcePressureMonitor::parse_bytes( '512K' ) );
		self::assertSame( 134217728, ResourcePressureMonitor::parse_bytes( '128M' ) );
		self::assertSame( 1073741824, ResourcePressureMonitor::parse_bytes( '1G' ) );

		self::assertSame(
			4,
			ResourcePressureMonitor::count_input_vars(
				[
					'a' => '1',
					'b' => [ 'x', 'y', 'z' ],
				]
			)
		);
	}

	public function test_reports_memory_warning_error_and_input_vars_pressure(): void {
		$captured = [];
		$sink     = Mockery::mock( ErrorSink::class );
		$sink->shouldReceive( 'dispatch' )->times( 5 )->with(
			Mockery::on(
				static function ( ErrorPayload $payload ) use ( &$captured ): bool {
					$captured[] = $payload->to_array();

					return true;
				}
			)
		);

		$monitor = new ResourcePressureMonitor( Config::from_array( [] ), $sink );

		// Below threshold -> no-op.
		$monitor->inspect( 50 * 1024 * 1024, '100M', 1000, [ 'a' => '1' ] );
		// 85% -> warning.
		$monitor->inspect( 85 * 1024 * 1024, '100M', 1000, [] );
		// 93% -> warning (error threshold raised to 95%).
		$monitor->inspect( 93 * 1024 * 1024, '100M', 1000, [] );
		// 95% -> error + max_input_vars warning (19/20 = 95%).
		$monitor->inspect( 95 * 1024 * 1024, '100M', 20, array_fill( 0, 19, 'v' ) );
		// 100% max_input_vars -> error (active truncation).
		$monitor->inspect( 50 * 1024 * 1024, '100M', 20, array_fill( 0, 20, 'v' ) );

		self::assertCount( 5, $captured );
		self::assertSame( 'resource_pressure', $captured[0]['source'] );
		self::assertSame( 'warning', $captured[0]['level'] );
		self::assertSame( 'memory', $captured[0]['metadata']['pressure_type'] );
		self::assertEquals( 85.0, $captured[0]['metadata']['memory_percent'] );

		self::assertSame( 'warning', $captured[1]['level'] );
		self::assertSame( 'warning', $captured[1]['metadata']['pressure_severity'] );
		self::assertEquals( 93.0, $captured[1]['metadata']['memory_percent'] );

		self::assertSame( 'warning', $captured[2]['level'] );
		self::assertSame( 'critical', $captured[2]['metadata']['pressure_severity'] );
		self::assertEquals( 95.0, $captured[2]['metadata']['memory_percent'] );

		self::assertSame( 'warning', $captured[3]['level'] );
		self::assertSame( 'warning', $captured[3]['metadata']['pressure_severity'] );
		self::assertSame( 'max_input_vars', $captured[3]['metadata']['pressure_type'] );
		self::assertSame( 19, $captured[3]['metadata']['input_vars_count'] );
		self::assertSame( 20, $captured[3]['metadata']['max_input_vars'] );

		self::assertSame( 'warning', $captured[4]['level'] );
		self::assertSame( 'critical', $captured[4]['metadata']['pressure_severity'] );
		self::assertSame( 'max_input_vars', $captured[4]['metadata']['pressure_type'] );
		self::assertSame( 20, $captured[4]['metadata']['input_vars_count'] );
	}

	public function test_skips_when_disabled_or_rate_cap_reached(): void {
		$sink = Mockery::mock( ErrorSink::class );
		$sink->shouldReceive( 'dispatch' )->never();

		$disabled = new ResourcePressureMonitor( Config::from_array( [ 'memory_warn_percent' => 0 ] ), $sink );
		$disabled->inspect( 99 * 1024 * 1024, '100M', 1000, [] );

		Functions\when( 'get_transient' )->justReturn( ResourcePressureMonitor::RATE_CAP_LIMIT );
		Functions\when( 'set_transient' )->justReturn( true );
		$capped = new ResourcePressureMonitor( Config::from_array( [] ), $sink );
		$capped->inspect( 95 * 1024 * 1024, '100M', 10, array_fill( 0, 10, 'x' ) );

		self::assertTrue( true );
	}

	public function test_register_hooks_zero_arg_shutdown_callback_safe_with_wp_empty_string_arg(): void {
		$sink = Mockery::mock( ErrorSink::class );
		$sink->shouldReceive( 'dispatch' )->never();

		$monitor  = new ResourcePressureMonitor( Config::from_array( [ 'memory_warn_percent' => 0 ] ), $sink );
		$callback = null;

		Functions\expect( 'add_action' )
			->once()
			->with( 'shutdown', [ $monitor, 'run' ], 2, 0 )
			->andReturnUsing(
				static function ( string $hook, callable $cb ) use ( &$callback ): bool {
					unset( $hook );
					$callback = $cb;

					return true;
				}
			);

		$monitor->register();
		$monitor->register();

		self::assertIsCallable( $callback );

		$previous_post = $_POST;
		$_POST         = [];

		try {
			// WordPress `do_action( 'shutdown' )` invokes callbacks with `''` when no arguments are supplied.
			call_user_func( $callback, '' );
		} finally {
			$_POST = $previous_post;
		}

		self::assertTrue( true );
	}
}
