<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Health;

use Brain\Monkey\Functions;
use DateTimeImmutable;
use Netivo\Module\ActionLogger\Health\PaymentHealthCollector;
use Netivo\Module\ActionLogger\Tests\TestCase;

final class PaymentHealthCollectorTest extends TestCase {
	/** @var array<string, mixed> */
	private array $options = [];

	protected function setUp(): void {
		parent::setUp();
		$this->options = [];
		Functions\when( 'get_option' )->alias(
			fn ( string $name, mixed $default = false ): mixed => array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $default
		);
		Functions\when( 'update_option' )->alias(
			function ( string $name, mixed $value, mixed $autoload = null ): bool {
				unset( $autoload );
				$this->options[ $name ] = $value;

				return true;
			}
		);
	}

	public function test_aggregates_stuck_and_paid_orders_per_gateway_and_caches_result(): void {
		$now = 1700000000;

		$make_order = static fn ( string $method, int $age_sec ): object => new class( $method, $now - $age_sec ) {
			public function __construct( private string $method, private int $ts ) {
			}

			public function get_payment_method(): string {
				return $this->method;
			}

			public function get_date_created(): DateTimeImmutable {
				return ( new DateTimeImmutable() )->setTimestamp( $this->ts );
			}
		};

		$calls = 0;
		Functions\when( 'wc_get_orders' )->alias(
			static function ( array $args ) use ( &$calls, $make_order ): array {
				++$calls;
				if ( in_array( 'pending', $args['status'], true ) ) {
					return [
						$make_order( 'stripe', 3600 ),
						$make_order( 'stripe', 600 ),
						$make_order( 'weird gateway!', 2400 ),
					];
				}

				return [ $make_order( 'stripe', 1200 ), $make_order( '', 1200 ) ];
			}
		);

		$collector = new PaymentHealthCollector();
		$data      = $collector->collect( $now );
		self::assertNotNull( $data );
		self::assertSame( 2, $calls );
		self::assertSame( 24, $data['window_hours'] );

		$by_gateway = array_column( $data['gateways'], null, 'gateway' );
		self::assertSame( 2, $by_gateway['stripe']['awaiting'] );
		self::assertSame( 1, $by_gateway['stripe']['awaiting_stuck'] );
		self::assertSame( 1, $by_gateway['stripe']['paid'] );
		self::assertSame( 3600, $by_gateway['stripe']['oldest_awaiting_sec'] );
		self::assertSame( 1, $by_gateway['[other]']['awaiting_stuck'] );
		self::assertSame( 1, $by_gateway['(none)']['paid'] );

		// Cached within 30 minutes -> no extra wc_get_orders calls.
		$cached = $collector->collect( $now + 60 );
		self::assertSame( 2, $calls );
		self::assertSame( $data, $cached );
	}
}
