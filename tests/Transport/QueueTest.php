<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Transport;

use Brain\Monkey\Functions;
use Netivo\Module\ActionLogger\Tests\TestCase;
use Netivo\Module\ActionLogger\Transport\Queue;
use wpdb;

final class QueueTest extends TestCase {
	private wpdb $db;

	private Queue $queue;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		$this->db    = new wpdb();
		$this->queue = new Queue( $this->db );
	}

	public function test_installs_table_once_per_schema_version(): void {
		$upgrade = ABSPATH . 'wp-admin/includes/upgrade.php';
		if ( ! file_exists( $upgrade ) ) {
			mkdir( dirname( $upgrade ), 0777, true );
			file_put_contents( $upgrade, '<?php' );
		}

		Functions\expect( 'get_option' )->twice()->with( Queue::VERSION_OPTION )->andReturn( false, Queue::DB_VERSION );
		Functions\expect( 'dbDelta' )
			->once()
			->with( \Mockery::on( static fn ( string $sql ): bool => str_contains( $sql, 'CREATE TABLE wp_nt_action_log_queue' ) && str_contains( $sql, 'PRIMARY KEY  (id)' ) && str_contains( $sql, 'priority tinyint' ) ) );
		Functions\expect( 'update_option' )->once()->with( Queue::VERSION_OPTION, Queue::DB_VERSION, true );
		$this->db->results['get_var'] = [ 'wp_nt_action_log_queue' ];

		$this->queue->install();
		$this->queue->install();
	}

	public function test_install_does_not_cache_version_when_table_missing(): void {
		$upgrade = ABSPATH . 'wp-admin/includes/upgrade.php';
		if ( ! file_exists( $upgrade ) ) {
			mkdir( dirname( $upgrade ), 0777, true );
			file_put_contents( $upgrade, '<?php' );
		}

		Functions\expect( 'get_option' )->once()->with( Queue::VERSION_OPTION )->andReturn( false );
		Functions\expect( 'dbDelta' )->once();
		Functions\expect( 'update_option' )->never();
		$this->db->results['get_var'] = [ null ];

		$this->queue->install();
	}

	public function test_push_chunks_large_inserts_and_records_dropped_on_db_failure(): void {
		$status = new \Netivo\Module\ActionLogger\Transport\Status();
		$queue  = new Queue( $this->db, Queue::TABLE, Queue::VERSION_OPTION, $status );
		$big    = str_repeat( 'x', 300000 );
		$stored = [];
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'update_option' )->alias(
			static function ( string $name, mixed $value ) use ( &$stored ): bool {
				$stored = $value;

				return true;
			}
		);

		$this->db->results['query']   = [ 1, 1 ];
		$this->db->results['get_var'] = [ '2' ];
		self::assertSame( 2, $queue->push( [ [ 'note' => $big ], [ 'note' => $big ] ] ) );
		self::assertStringStartsWith( 'INSERT INTO', $this->db->queries[0] );
		self::assertStringStartsWith( 'INSERT INTO', $this->db->queries[1] );

		$this->db->last_error       = 'disk full';
		$this->db->results['query'] = [ false ];
		self::assertSame( 0, $queue->push( [ [ 'note' => 'small' ] ] ) );
		self::assertSame( 1, $stored['dropped_total'] );
	}

	public function test_pushes_events_in_one_insert_with_priority_and_skips_trim_when_within_the_cap(): void {
		$this->db->results['get_var'] = [ '2' ];

		$stored = $this->queue->push( [ [ 'action' => 'a', 'severity' => 'critical' ], [ 'action' => "it's" ] ], 'cURL error 7' );

		self::assertSame( 2, $stored );
		self::assertStringStartsWith( 'INSERT INTO `wp_nt_action_log_queue` (event_payload, priority, attempts, created_at, last_error) VALUES (', $this->db->queries[0] );
		self::assertSame( 2, substr_count( $this->db->queries[0], "'cURL error 7'" ) );
		self::assertStringContainsString( "it\'s", $this->db->queries[0] );
		self::assertMatchesRegularExpression( '/\}\', 2, 1, /', $this->db->queries[0] );
		self::assertMatchesRegularExpression( '/\}\', 0, 1, /', $this->db->queries[0] );
		self::assertStringStartsWith( 'SELECT COUNT(*)', $this->db->queries[1] );
		self::assertCount( 2, $this->db->queries );
	}

	public function test_push_without_error_stores_zero_attempts(): void {
		$this->db->results['get_var'] = [ '1' ];

		$this->queue->push( [ [ 'action' => 'a' ] ] );

		self::assertStringContainsString( ', 0, 0, ', $this->db->queries[0] );
		self::assertStringEndsWith( ', NULL)', $this->db->queries[0] );
	}

	public function test_priority_ranks_anonymous_auth_noise_lowest_and_critical_highest(): void {
		self::assertSame( Queue::PRIORITY_LOW, Queue::priority_of( [ 'category' => 'auth', 'action' => 'wp_login_failed', 'severity' => 'warning', 'actor' => [ 'login' => 'x', 'ip' => '1.1.1.1' ] ] ) );
		self::assertSame( Queue::PRIORITY_LOW, Queue::priority_of( [ 'category' => 'content', 'severity' => 'info', 'actor' => [ 'id' => 1 ] ] ) );
		self::assertSame( Queue::PRIORITY_NORMAL, Queue::priority_of( [ 'category' => 'auth', 'severity' => 'warning', 'actor' => [ 'id' => 1 ] ] ) );
		self::assertSame( Queue::PRIORITY_CRITICAL, Queue::priority_of( [ 'category' => 'user', 'severity' => 'critical', 'actor' => [ 'id' => 1 ] ] ) );
		self::assertSame( Queue::PRIORITY_CRITICAL, Queue::priority_of( [ 'level' => 'fatal' ] ) );
		self::assertSame( Queue::PRIORITY_LOW, Queue::priority_of( [ 'level' => 'notice' ] ) );
	}

	public function test_trim_evicts_lowest_priority_first_and_records_lost_critical_events(): void {
		$stored = [];
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'update_option' )->alias(
			static function ( string $name, mixed $value ) use ( &$stored ): bool {
				$stored = $value;

				return true;
			}
		);
		$this->db->results['get_var']     = [ (string) ( Queue::MAX_ROWS + 3 ) ];
		$this->db->results['get_results'] = [ [ [ 'id' => '4', 'priority' => '0' ], [ 'id' => '9', 'priority' => '0' ], [ 'id' => '2', 'priority' => '2' ] ] ];

		$this->queue->push( [ [ 'action' => 'a' ] ] );

		self::assertStringContainsString( 'ORDER BY priority ASC, id ASC LIMIT 3', $this->db->queries[2] );
		self::assertSame( 'DELETE FROM `wp_nt_action_log_queue` WHERE id IN (4, 9, 2)', $this->db->queries[3] );
		self::assertSame( 3, $stored['dropped_total'] );
		self::assertSame( 1, $stored['evicted_critical_total'] );
	}

	public function test_returns_due_events_decoded_as_objects(): void {
		$this->db->results['get_results'] = [
			[
				[ 'id' => '5', 'attempts' => '2', 'event_payload' => '{"action":"wp_login","entity":{}}' ],
				[ 'id' => '6', 'attempts' => '0', 'event_payload' => 'not json' ],
			],
		];

		$due = $this->queue->due( 50 );

		self::assertCount( 1, $due );
		self::assertSame( 5, $due[0]['id'] );
		self::assertSame( 2, $due[0]['attempts'] );
		self::assertSame( '{"action":"wp_login","entity":{}}', json_encode( $due[0]['payload'] ) );
		self::assertStringContainsString( 'next_attempt_at IS NULL OR next_attempt_at <=', $this->db->queries[0] );
		self::assertStringEndsWith( 'LIMIT 50', $this->db->queries[0] );
		self::assertSame( 'DELETE FROM `wp_nt_action_log_queue` WHERE id IN (6)', $this->db->queries[1] );
	}

	public function test_release_schedules_backoff(): void {
		$this->queue->release( [ 3, 4 ], 'HTTP 503' );

		self::assertStringContainsString( 'SET attempts = attempts + 1', $this->db->queries[0] );
		self::assertStringContainsString( "last_error = 'HTTP 503'", $this->db->queries[0] );
		self::assertStringContainsString( 'LEAST(3600, 60 * POW(2, LEAST(attempts, 6)))', $this->db->queries[0] );
		self::assertStringEndsWith( 'WHERE id IN (3, 4)', $this->db->queries[0] );
	}

	public function test_ignores_empty_id_lists(): void {
		$this->queue->delete( [] );
		$this->queue->release( [], 'x' );

		self::assertSame( [], $this->db->queries );
	}

	public function test_counts_and_drops_exhausted_rows(): void {
		$this->db->results['get_var'] = [ '17', '2026-10-23 10:00:00' ];
		$this->db->results['query']   = [ 3 ];

		self::assertSame( 17, $this->queue->count() );
		self::assertSame( '2026-10-23 10:00:00', $this->queue->oldest() );
		self::assertSame( 3, $this->queue->drop_exhausted( 20 ) );
		self::assertSame( 'DELETE FROM `wp_nt_action_log_queue` WHERE attempts >= 20', $this->db->queries[2] );
	}

	public function test_push_and_release_honor_retry_after_floor(): void {
		$this->db->results['get_var'] = [ '1' ];
		$this->queue->push( [ [ 'action' => 'wp_login', 'severity' => 'info' ] ], 'HTTP 429', 180 );
		self::assertStringContainsString( 'next_attempt_at', $this->db->queries[0] );

		$this->queue->release( [ 7, 8 ], 'HTTP 429', 180 );
		self::assertStringContainsString( 'GREATEST(180, LEAST(3600, 60 * POW(2, LEAST(attempts, 6))))', $this->db->queries[2] );
	}
}
