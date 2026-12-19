<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Health;

use Brain\Monkey\Functions;
use Netivo\Module\ActionLogger\Health\DbStatsCollector;
use Netivo\Module\ActionLogger\Tests\TestCase;
use wpdb;

final class DbStatsCollectorTest extends TestCase {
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

	public function test_collects_table_fragmentation_and_autoload_plugin_breakdown(): void {
		$db                         = new wpdb();
		$db->results['get_results'] = [
			[
				[ 'table_name' => 'wp_options', 'data_bytes' => '500000', 'data_free_bytes' => '900000' ],
				[ 'table_name' => 'wp_posts', 'data_bytes' => '800000', 'data_free_bytes' => '0' ],
			],
			[
				[ 'option_name' => 'woocommerce_settings', 'size_bytes' => '4000' ],
				[ 'option_name' => 'wpseo_titles', 'size_bytes' => '2500' ],
				[ 'option_name' => '_transient_big_cache', 'size_bytes' => '1500' ],
			],
		];

		$data = ( new DbStatsCollector( $db ) )->collect( 1700000000 );
		self::assertNotNull( $data );
		self::assertSame( 2200000, $data['total_allocated_bytes'] );
		self::assertSame( 1300000, $data['total_data_bytes'] );
		self::assertSame( 900000, $data['total_data_free_bytes'] );
		self::assertSame( 'wp_options', $data['largest_tables'][0]['name'] );
		self::assertSame( 8000, $data['autoload_bytes'] );
		self::assertSame( 3, $data['autoload_count'] );
		self::assertSame( 1500, $data['autoload_transients_bytes'] );
		self::assertSame( 1, $data['autoload_transients_count'] );
		self::assertSame( 'woocommerce', $data['autoload_by_plugin'][0]['plugin'] );
		self::assertSame( 'yoast', $data['autoload_by_plugin'][1]['plugin'] );
	}
}
