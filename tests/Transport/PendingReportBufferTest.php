<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Transport;

use Brain\Monkey\Functions;
use Netivo\Module\ActionLogger\Tests\TestCase;
use Netivo\Module\ActionLogger\Transport\PendingReportBuffer;

final class PendingReportBufferTest extends TestCase {
	/** @var array<string, mixed> */
	private array $options = [];

	protected function setUp(): void {
		parent::setUp();
		$this->options = [];
		Functions\when( 'get_option' )->alias( fn ( string $name, mixed $default = false ): mixed => $this->options[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( string $name, mixed $value ): bool {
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

	public function test_buffers_caps_and_flushes_by_kind(): void {
		$buffer = new PendingReportBuffer( 'nt_action_logger_test_pending', 2 );
		$buffer->push( [ 'id' => 1 ], 'slow' );
		$buffer->push( [ 'id' => 2 ], 'mem' );
		$buffer->push( [ 'id' => 3 ], 'slow' );

		$items = $buffer->read();
		self::assertCount( 2, $items );
		self::assertSame( 2, $items[0]['payload']['id'] );
		self::assertSame( 3, $items[1]['payload']['id'] );

		$sent = [];
		$cleared = $buffer->flush(
			static function ( array $payload ) use ( &$sent ): bool {
				$sent[] = $payload['id'];

				return true;
			},
			'slow'
		);
		self::assertSame( 1, $cleared );
		self::assertSame( [ 3 ], $sent );
		self::assertCount( 1, $buffer->read() );
	}

	public function test_drops_items_after_max_attempts_or_max_age(): void {
		$buffer = new PendingReportBuffer( 'nt_action_logger_test_pending', 10 );
		$this->options['nt_action_logger_test_pending'] = [
			[ 'kind' => '', 'payload' => [ 'id' => 'old' ], 'attempts' => 0, 'created_at' => time() - PendingReportBuffer::MAX_AGE_SECONDS - 1 ],
			[ 'kind' => '', 'payload' => [ 'id' => 'exhausted' ], 'attempts' => PendingReportBuffer::MAX_ATTEMPTS, 'created_at' => time() ],
			[ 'kind' => '', 'payload' => [ 'id' => 'keep' ], 'attempts' => 1, 'created_at' => time() ],
		];

		$buffer->flush( static fn (): bool => false );

		$remaining = $buffer->read();
		self::assertCount( 1, $remaining );
		self::assertSame( 'keep', $remaining[0]['payload']['id'] );
		self::assertSame( 2, $remaining[0]['attempts'] );
	}
}
