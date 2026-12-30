<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Transport;

use Brain\Monkey\Functions;
use Netivo\Module\ActionLogger\Tests\TestCase;
use Netivo\Module\ActionLogger\Transport\AtomicCounter;

final class AtomicCounterTest extends TestCase {
	public function test_increments_fixed_window_using_object_cache(): void {
		$store = [];
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		Functions\when( 'wp_cache_add' )->alias(
			static function ( string $key, mixed $val, string $group = '' ) use ( &$store ): bool {
				$full = $group . ':' . $key;
				if ( array_key_exists( $full, $store ) ) {
					return false;
				}
				$store[ $full ] = (int) $val;

				return true;
			}
		);
		Functions\when( 'wp_cache_incr' )->alias(
			static function ( string $key, int $offset = 1, string $group = '' ) use ( &$store ): int {
				$full           = $group . ':' . $key;
				$store[ $full ] = ( $store[ $full ] ?? 0 ) + $offset;

				return $store[ $full ];
			}
		);
		Functions\when( 'wp_cache_get' )->alias(
			static function ( string $key, string $group = '' ) use ( &$store ): mixed {
				return $store[ $group . ':' . $key ] ?? false;
			}
		);

		self::assertSame( 1, AtomicCounter::increment( 'nt_al_test', 300, 1000 ) );
		self::assertSame( 2, AtomicCounter::increment( 'nt_al_test', 300, 1050 ) );
		self::assertSame( 2, AtomicCounter::get( 'nt_al_test', 300, 1050 ) );
		self::assertSame( 1, AtomicCounter::increment( 'nt_al_test', 300, 1300 ) );
	}

	public function test_falls_back_to_transients_when_wpdb_is_missing(): void {
		$transients = [];
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		Functions\when( 'get_transient' )->alias(
			static function ( string $key ) use ( &$transients ): mixed {
				return $transients[ $key ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			static function ( string $key, mixed $val ) use ( &$transients ): bool {
				$transients[ $key ] = $val;

				return true;
			}
		);

		self::assertSame( 1, AtomicCounter::increment( 'nt_al_t', 60, 120 ) );
		self::assertSame( 2, AtomicCounter::increment( 'nt_al_t', 60, 130 ) );
		self::assertSame( 1, AtomicCounter::increment( 'nt_al_t', 60, 180 ) );
	}

	public function test_uses_wpdb_upsert_and_handles_throwable_when_no_ext_object_cache(): void {
		$wpdb = new class() extends \wpdb {
			public string $options = 'wp_options';

			/** @var array<int, string> */
			public array $seen_queries = [];

			public function prepare( string $query, mixed ...$args ): string {
				unset( $args );

				return $query;
			}

			public function query( string $query ): int {
				$this->seen_queries[] = $query;

				return 1;
			}

			public function get_var( string $query ): string {
				unset( $query );

				return '4';
			}
		};
		$GLOBALS['wpdb'] = $wpdb;

		try {
			self::assertSame( 4, AtomicCounter::increment( 'nt_al_db', 60, 300 ) );
			self::assertNotEmpty( $wpdb->seen_queries );
			self::assertStringContainsString( 'ON DUPLICATE KEY UPDATE', $wpdb->seen_queries[0] );

			$failing = new class() extends \wpdb {
				public string $options = 'wp_options';

				public function prepare( string $query, mixed ...$args ): string {
					unset( $query, $args );
					throw new \RuntimeException( 'db gone' );
				}
			};
			$GLOBALS['wpdb'] = $failing;
			self::assertSame( 1, AtomicCounter::increment( 'nt_al_db', 60, 300 ) );
		} finally {
			unset( $GLOBALS['wpdb'] );
		}
	}
}
