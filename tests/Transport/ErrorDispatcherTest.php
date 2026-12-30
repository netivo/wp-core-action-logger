<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Transport;

use Brain\Monkey\Functions;
use Mockery;
use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\Payload\ErrorPayload;
use Netivo\Module\ActionLogger\Tests\TestCase;
use Netivo\Module\ActionLogger\Transport\Client;
use Netivo\Module\ActionLogger\Transport\DeliveryResult;
use Netivo\Module\ActionLogger\Transport\ErrorDispatcher;
use Netivo\Module\ActionLogger\Transport\ErrorQueue;
use Netivo\Module\ActionLogger\Transport\Status;
use RuntimeException;
use TypeError;

final class ErrorDispatcherTest extends TestCase {

	private function error( string $message = 'Boom' ): ErrorPayload {
		return ErrorPayload::create( 'runtime_fatal', 'fatal', $message );
	}

	public function test_short_circuits_remaining_batches_on_unauthorized_and_swallows_throwable(): void {
		$config = Config::from_array( [ 'delivery' => Config::DELIVERY_SHUTDOWN ] );
		$queue  = Mockery::mock( ErrorQueue::class );
		$client = Mockery::mock( Client::class );
		$status = Mockery::mock( Status::class );

		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'wp_doing_cron' )->justReturn( true );

		$dispatcher = new ErrorDispatcher( $config, $queue, $client, $status );
		for ( $i = 0; $i < ErrorDispatcher::BATCH_SIZE + 5; $i++ ) {
			$dispatcher->dispatch( $this->error( "Err {$i}" ) );
		}
		self::assertSame( ErrorDispatcher::BATCH_SIZE + 5, $dispatcher->pending() );

		$status->shouldReceive( 'is_auth_blocked' )->once()->andReturn( false );
		$unauth = DeliveryResult::from_status_code( 401, 'bad key' );
		$client->shouldReceive( 'deliver_errors' )->once()->andReturn(
			[
				'delivered' => [],
				'failed'    => range( 0, ErrorDispatcher::BATCH_SIZE - 1 ),
				'rejected'  => [],
				'result'    => $unauth,
			]
		);
		$queue->shouldReceive( 'push' )->once()->with( Mockery::type( 'array' ), 'HTTP 401: bad key', null, false );
		$queue->shouldReceive( 'push' )->once()->with( Mockery::on( static fn ( array $items ): bool => 5 === count( $items ) ), 'HTTP 401: bad key', null, false );
		$status->shouldReceive( 'record_failure' )->once()->with( $unauth );

		$dispatcher->flush();
		self::assertSame( 0, $dispatcher->pending() );

		// Non-Exception Error (TypeError) must also be caught cleanly.
		$dispatcher->dispatch( $this->error( 'Throw TypeError' ) );
		$status->shouldReceive( 'is_auth_blocked' )->once()->andThrow( new TypeError( 'bad type' ) );
		$dispatcher->flush();
	}

	public function test_short_circuits_on_retry_spends_attempt_and_records_dropped_on_rejected(): void {
		$config = Config::from_array( [ 'delivery' => Config::DELIVERY_SHUTDOWN ] );
		$queue  = Mockery::mock( ErrorQueue::class );
		$client = Mockery::mock( Client::class );
		$status = Mockery::mock( Status::class );

		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'wp_doing_cron' )->justReturn( true );

		$dispatcher = new ErrorDispatcher( $config, $queue, $client, $status );
		for ( $i = 0; $i < ErrorDispatcher::BATCH_SIZE + 2; $i++ ) {
			$dispatcher->dispatch( $this->error( "Retry {$i}" ) );
		}

		$status->shouldReceive( 'is_auth_blocked' )->once()->andReturn( false );
		$retry = DeliveryResult::from_status_code( 429, 'slow down', 30 );
		$client->shouldReceive( 'deliver_errors' )->once()->andReturn(
			[
				'delivered' => [],
				'failed'    => range( 0, ErrorDispatcher::BATCH_SIZE - 2 ),
				'rejected'  => [ ErrorDispatcher::BATCH_SIZE - 1 ],
				'result'    => $retry,
			]
		);
		$queue->shouldReceive( 'push' )->once()->with( Mockery::on( static fn ( array $items ): bool => ( ErrorDispatcher::BATCH_SIZE - 1 ) === count( $items ) ), 'HTTP 429: slow down', 30, true );
		$queue->shouldReceive( 'push' )->once()->with( Mockery::on( static fn ( array $items ): bool => 2 === count( $items ) ), 'HTTP 429: slow down', 30, true );
		$status->shouldReceive( 'record_failure' )->once()->with( $retry );
		$status->shouldReceive( 'record_dropped' )->once()->with( 1, 'HTTP 429: slow down' );

		$dispatcher->flush();
		self::assertSame( 0, $dispatcher->pending() );
	}

	public function test_queues_directly_when_auth_blocked_on_shutdown(): void {
		$config = Config::from_array( [ 'delivery' => Config::DELIVERY_SHUTDOWN ] );
		$queue  = Mockery::mock( ErrorQueue::class );
		$client = Mockery::mock( Client::class );
		$status = Mockery::mock( Status::class );

		Functions\when( 'add_action' )->justReturn( true );

		$dispatcher = new ErrorDispatcher( $config, $queue, $client, $status );
		$dispatcher->dispatch( $this->error( 'AuthBlocked' ) );
		$status->shouldReceive( 'is_auth_blocked' )->once()->andReturn( true );
		$queue->shouldReceive( 'push' )->once()->with( Mockery::on( static fn ( array $items ): bool => 1 === count( $items ) ) );
		$client->shouldNotReceive( 'deliver_errors' );
		$dispatcher->flush();
	}

	public function test_queues_directly_when_auth_blocked_or_flush_to_queue(): void {
		$config = Config::from_array( [ 'delivery' => Config::DELIVERY_QUEUE ] );
		$queue  = Mockery::mock( ErrorQueue::class );
		$client = Mockery::mock( Client::class );
		$status = Mockery::mock( Status::class );

		Functions\when( 'add_action' )->justReturn( true );

		$dispatcher = new ErrorDispatcher( $config, $queue, $client, $status );
		$dispatcher->dispatch( $this->error( 'Queued' ) );
		$queue->shouldReceive( 'push' )->once()->with( Mockery::on( static fn ( array $items ): bool => 1 === count( $items ) ) );
		$client->shouldNotReceive( 'deliver_errors' );
		$dispatcher->flush();

		$dispatcher->dispatch( $this->error( 'Fatal path' ) );
		$queue->shouldReceive( 'push' )->once()->andThrow( new RuntimeException( 'db down' ) );
		$dispatcher->flush_to_queue();
		self::assertSame( 0, $dispatcher->pending() );
	}
}
