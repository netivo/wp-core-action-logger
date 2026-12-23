<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\ErrorLog;

use Brain\Monkey\Functions;
use Mockery;
use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\ErrorLog\ErrorCollector;
use Netivo\Module\ActionLogger\ErrorLog\FileScanner;
use Netivo\Module\ActionLogger\ErrorLog\FileTailer;
use Netivo\Module\ActionLogger\ErrorLog\LogParser;
use Netivo\Module\ActionLogger\Tests\TestCase;
use Netivo\Module\ActionLogger\Transport\Client;
use Netivo\Module\ActionLogger\Transport\DeliveryResult;
use Netivo\Module\ActionLogger\Transport\ErrorQueue;

final class ErrorCollectorTest extends TestCase {
	/** @var array<string, mixed> */
	private array $options = [];

	protected function setUp(): void {
		parent::setUp();
		mkdir( WP_CONTENT_DIR, 0777, true );

		$this->options = [];
		Functions\when( 'get_option' )->alias( fn ( string $name, mixed $default = false ): mixed => $this->options[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( string $name, mixed $value ): bool {
				$this->options[ $name ] = $value;

				return true;
			}
		);
		Functions\when( 'add_option' )->alias(
			function ( string $name, mixed $value ): bool {
				if ( array_key_exists( $name, $this->options ) ) {
					return false;
				}
				$this->options[ $name ] = $value;

				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( string $name ): bool {
				unset( $this->options[ $name ] );

				return true;
			}
		);
	}

	protected function tearDown(): void {
		foreach ( glob( WP_CONTENT_DIR . '/*' ) ?: [] as $file ) {
			unlink( $file );
		}
		rmdir( WP_CONTENT_DIR );
		parent::tearDown();
	}

	private function delivered( array $events ): array {
		return [
			'delivered' => array_keys( $events ),
			'failed'    => [],
			'rejected'  => [],
			'result'    => new DeliveryResult( DeliveryResult::DELIVERED ),
		];
	}

	public function test_collects_and_delivers_entries_found_in_a_discovered_log(): void {
		file_put_contents( WP_CONTENT_DIR . '/debug.log', "[02-Nov-2026 09:00:00 UTC] PHP Warning:  Oops in /a.php on line 1\n" );

		$sent   = null;
		$client = Mockery::mock( Client::class );
		$client->shouldReceive( 'deliver_errors' )->once()->andReturnUsing(
			function ( array $events ) use ( &$sent ): array {
				$sent = $events;

				return $this->delivered( $events );
			}
		);
		$queue = Mockery::mock( ErrorQueue::class );
		$queue->shouldNotReceive( 'push' );

		$collector = new ErrorCollector( new FileScanner(), new FileTailer(), new LogParser(), $client, $queue );

		self::assertSame( 1, $collector->collect() );
		self::assertSame( 'wp_debug_log', $sent[0]['source'] );
		self::assertSame( 'warning', $sent[0]['level'] );
		self::assertSame( 'Oops', $sent[0]['message'] );
	}

	public function test_queues_events_the_api_could_not_accept(): void {
		file_put_contents( WP_CONTENT_DIR . '/debug.log', "[02-Nov-2026 09:00:00 UTC] PHP Fatal error:  Boom in /a.php on line 1\n" );

		$client = Mockery::mock( Client::class );
		$client->shouldReceive( 'deliver_errors' )->once()->andReturnUsing(
			fn ( array $events ): array => [
				'delivered' => [],
				'failed'    => array_keys( $events ),
				'rejected'  => [],
				'result'    => new DeliveryResult( DeliveryResult::RETRY, null, 'network error' ),
			]
		);
		$queue = Mockery::mock( ErrorQueue::class );
		$queue->shouldReceive( 'push' )->once()->with( Mockery::on( fn ( array $events ): bool => 1 === count( $events ) ), 'network error', null )->andReturn( 1 );

		$collector = new ErrorCollector( new FileScanner(), new FileTailer(), new LogParser(), $client, $queue );

		$collector->collect();
		self::assertArrayHasKey( FileTailer::OPTION, $this->options );
	}

	public function test_does_not_commit_offset_when_queue_push_fails_and_forwards_retry_after_and_status(): void {
		$log = WP_CONTENT_DIR . '/debug.log';
		file_put_contents( $log, "[02-Nov-2026 09:00:00 UTC] PHP Fatal error:  Boom in /a.php on line 1\n" );

		$client = Mockery::mock( Client::class );
		$client->shouldReceive( 'deliver_errors' )->once()->andReturnUsing(
			fn ( array $events ): array => [
				'delivered' => [],
				'failed'    => array_keys( $events ),
				'rejected'  => [],
				'result'    => new DeliveryResult( DeliveryResult::RETRY, 429, 'rate limited', 120 ),
			]
		);
		$queue = Mockery::mock( ErrorQueue::class );
		$queue->shouldReceive( 'push' )->once()->with( Mockery::type( 'array' ), 'rate limited', 120 )->andReturn( 0 );
		$status = new \Netivo\Module\ActionLogger\Transport\Status();

		$collector = new ErrorCollector( new FileScanner(), new FileTailer(), new LogParser(), $client, $queue, null, $status );
		$collector->collect();

		self::assertArrayNotHasKey( FileTailer::OPTION, $this->options );
		self::assertSame( 'rate limited', $status->all()['last_error'] );
	}

	public function test_returns_zero_and_calls_nothing_when_no_log_files_exist(): void {
		$client = Mockery::mock( Client::class );
		$client->shouldNotReceive( 'deliver_errors' );
		$queue = Mockery::mock( ErrorQueue::class );

		$collector = new ErrorCollector( new FileScanner(), new FileTailer(), new LogParser(), $client, $queue );

		self::assertSame( 0, $collector->collect() );
	}

	public function test_skips_overlapping_run_when_lock_is_held_and_releases_after_completion(): void {
		file_put_contents( WP_CONTENT_DIR . '/debug.log', "[02-Nov-2026 09:00:00 UTC] PHP Fatal error:  Boom in /a.php on line 1\n" );
		$this->options[ ErrorCollector::LOCK_OPTION ] = (string) time();

		$client = Mockery::mock( Client::class );
		$client->shouldNotReceive( 'deliver_errors' );
		$queue = Mockery::mock( ErrorQueue::class );

		$collector = new ErrorCollector( new FileScanner(), new FileTailer(), new LogParser(), $client, $queue );
		self::assertSame( 0, $collector->collect() );

		// Stale lock is taken over and released cleanly on completion.
		$this->options[ ErrorCollector::LOCK_OPTION ] = (string) ( time() - ErrorCollector::LOCK_TTL - 10 );
		$client->shouldReceive( 'deliver_errors' )->once()->andReturnUsing( fn ( array $events ): array => $this->delivered( $events ) );

		self::assertSame( 1, $collector->collect() );
		self::assertArrayNotHasKey( ErrorCollector::LOCK_OPTION, $this->options );
	}

	public function test_pre_aggregates_non_fatal_entries_and_skips_php_non_fatals_when_runtime_capture_enabled(): void {
		file_put_contents(
			WP_CONTENT_DIR . '/debug.log',
			"[02-Nov-2026 09:00:00 UTC] PHP Warning:  Undefined key 101 in /a.php on line 5\n"
			. "[02-Nov-2026 09:01:00 UTC] PHP Warning:  Undefined key 202 in /a.php on line 5\n"
			. "[02-Nov-2026 09:02:00 UTC] PHP Fatal error:  Crash in /b.php on line 9\n"
		);

		$sent   = null;
		$client = Mockery::mock( Client::class );
		$client->shouldReceive( 'deliver_errors' )->once()->andReturnUsing(
			function ( array $events ) use ( &$sent ): array {
				$sent = $events;

				return $this->delivered( $events );
			}
		);
		$queue = Mockery::mock( ErrorQueue::class );
		$queue->shouldNotReceive( 'push' );

		// Without runtime capture: 2 warnings collapse to 1 with occurrences=2, plus 1 discrete fatal.
		$collector = new ErrorCollector( new FileScanner(), new FileTailer(), new LogParser(), $client, $queue, Config::from_array( [ 'capture_runtime_errors' => false ] ) );
		self::assertSame( 2, $collector->collect() );
		self::assertCount( 2, $sent );
		$levels = array_column( $sent, 'level' );
		sort( $levels );
		self::assertSame( [ 'fatal', 'warning' ], $levels );
		foreach ( $sent as $item ) {
			if ( 'warning' === $item['level'] ) {
				self::assertSame( 2, $item['occurrences'] );
			} else {
				self::assertMatchesRegularExpression( '/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $item['error_id'] );
			}
		}

		// With runtime capture enabled: tailed PHP warnings are skipped, only fatal is delivered.
		file_put_contents(
			WP_CONTENT_DIR . '/debug.log',
			"[02-Nov-2026 09:03:00 UTC] PHP Warning:  Ignored dup in /a.php on line 5\n"
			. "[02-Nov-2026 09:04:00 UTC] PHP Fatal error:  Still sent in /b.php on line 10\n",
			FILE_APPEND
		);
		$sent2   = null;
		$client2 = Mockery::mock( Client::class );
		$client2->shouldReceive( 'deliver_errors' )->once()->andReturnUsing(
			function ( array $events ) use ( &$sent2 ): array {
				$sent2 = $events;

				return $this->delivered( $events );
			}
		);
		$collector2 = new ErrorCollector( new FileScanner(), new FileTailer(), new LogParser(), $client2, $queue, Config::from_array( [ 'capture_runtime_errors' => true ] ) );
		self::assertSame( 1, $collector2->collect() );
		self::assertSame( 'fatal', $sent2[0]['level'] );
	}
}
