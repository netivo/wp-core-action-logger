<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\ErrorLog;

use Brain\Monkey\Functions;
use Mockery;
use Netivo\Module\ActionLogger\ErrorLog\DatabaseErrorMonitor;
use Netivo\Module\ActionLogger\Payload\ErrorPayload;
use Netivo\Module\ActionLogger\Tests\TestCase;
use Netivo\Module\ActionLogger\Transport\ErrorSink;
use wpdb;

final class DatabaseErrorMonitorTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['EZSQL_ERROR'], $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_captures_wpdb_and_ezsql_errors_deduplicates_and_normalizes_sql(): void {
		$captured = [];
		$sink     = Mockery::mock( ErrorSink::class );
		$sink->shouldReceive( 'dispatch' )->twice()->with(
			Mockery::on(
				static function ( ErrorPayload $payload ) use ( &$captured ): bool {
					$captured[] = $payload->to_array();

					return true;
				}
			)
		);

		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );

		$wpdb             = new wpdb();
		$wpdb->last_error = 'Deadlock found when trying to get lock; try restarting transaction';
		$wpdb->last_query = "UPDATE wp_options SET option_value = 'secret-pass' WHERE option_id IN (1, 2, 3)";
		$GLOBALS['wpdb']  = $wpdb;

		$GLOBALS['EZSQL_ERROR'] = [
			[
				'query'     => "SELECT * FROM wp_users WHERE user_email = 'alice@example.com' AND ID = 42",
				'error_str' => "Table 'app.wp_users' doesn't exist",
			],
			[
				'query'     => "UPDATE wp_options SET option_value = 'other' WHERE option_id IN (9, 10)",
				'error_str' => 'Deadlock found when trying to get lock; try restarting transaction',
			],
		];

		( new DatabaseErrorMonitor( $sink ) )->inspect();

		self::assertCount( 2, $captured );
		self::assertSame( 'wpdb_error', $captured[0]['source'] );
		self::assertSame( 'error', $captured[0]['level'] );
		self::assertStringContainsString( "'?'", (string) $captured[0]['metadata']['query_normalized'] );
		self::assertStringNotContainsString( 'alice@example.com', (string) $captured[0]['metadata']['query_normalized'] );
		self::assertStringNotContainsString( '42', (string) $captured[0]['metadata']['query_normalized'] );

		self::assertSame( 'error', $captured[1]['level'] );
		self::assertStringContainsString( 'IN (?)', (string) $captured[1]['metadata']['query_normalized'] );
		self::assertStringNotContainsString( 'secret-pass', (string) $captured[1]['metadata']['query_normalized'] );
	}

	public function test_classifies_critical_storage_and_connectivity_errors_and_duplicate_entry_warnings(): void {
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

		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );

		$wpdb             = new wpdb();
		$wpdb->last_error = '';
		$GLOBALS['wpdb']  = $wpdb;

		$GLOBALS['EZSQL_ERROR'] = [
			[ 'query' => 'SELECT 1', 'error_str' => 'Lock wait timeout exceeded; try restarting transaction' ],
			[ 'query' => 'INSERT INTO t VALUES (1)', 'error_str' => 'Disk full (/tmp/#sql); waiting for someone to free some space' ],
			[ 'query' => 'SELECT 2', 'error_str' => "Access denied for user 'wp'@'localhost'" ],
			[ 'query' => 'SELECT 3', 'error_str' => 'MySQL server has gone away' ],
			[ 'query' => 'INSERT INTO wp_options VALUES (1)', 'error_str' => "Duplicate entry 'foo' for key 'option_name'" ],
		];

		( new DatabaseErrorMonitor( $sink ) )->inspect();

		self::assertSame( [ 'critical', 'critical', 'critical', 'critical', 'warning' ], array_column( $captured, 'level' ) );
	}

	public function test_skips_when_rate_cap_reached_or_no_errors_present(): void {
		$sink = Mockery::mock( ErrorSink::class );
		$sink->shouldReceive( 'dispatch' )->never();

		$wpdb             = new wpdb();
		$wpdb->last_error = '';
		$GLOBALS['wpdb']  = $wpdb;

		( new DatabaseErrorMonitor( $sink ) )->inspect();

		$wpdb->last_error = 'Lock wait timeout exceeded';
		Functions\when( 'get_transient' )->justReturn( DatabaseErrorMonitor::RATE_CAP_LIMIT );

		( new DatabaseErrorMonitor( $sink ) )->inspect();
		self::assertTrue( true );
	}
}
