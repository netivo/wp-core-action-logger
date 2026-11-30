<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Vitals;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Netivo\Module\ActionLogger\Tests\TestCase;
use Netivo\Module\ActionLogger\Vitals\AssetUrl;

final class AssetUrlTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_normalize_path' )->alias( static fn ( string $path ): string => str_replace( '\\', '/', $path ) );
		Functions\when( 'untrailingslashit' )->alias( static fn ( string $value ): string => rtrim( $value, '/\\' ) );
		Functions\when( 'content_url' )->alias( static fn ( string $path = '' ): string => 'https://shop.example/wp-content' . $path );
		Functions\when( 'site_url' )->alias( static fn ( string $path = '' ): string => 'https://shop.example' . $path );
	}

	public function test_maps_a_theme_vendor_file_below_wp_content(): void {
		self::assertSame(
			'https://shop.example/wp-content/themes/netivo/vendor/netivo/wp-core-action-logger/assets/js/netivo-vitals.min.js',
			AssetUrl::resolve( WP_CONTENT_DIR . '/themes/netivo/vendor/netivo/wp-core-action-logger/assets/js/netivo-vitals.min.js' )
		);
	}

	public function test_maps_a_file_below_abspath(): void {
		self::assertSame(
			'https://shop.example/vendor/netivo/wp-core-action-logger/assets/js/netivo-vitals.min.js',
			AssetUrl::resolve( ABSPATH . 'vendor/netivo/wp-core-action-logger/assets/js/netivo-vitals.min.js' )
		);
	}

	public function test_returns_empty_outside_the_web_root(): void {
		self::assertSame( '', AssetUrl::resolve( '/opt/composer/vendor/netivo/wp-core-action-logger/assets/js/netivo-vitals.min.js' ) );
	}

	public function test_filter_can_provide_the_url(): void {
		Filters\expectApplied( AssetUrl::FILTER )->once()->andReturn( 'https://cdn.example/netivo-vitals.min.js' );

		self::assertSame( 'https://cdn.example/netivo-vitals.min.js', AssetUrl::resolve( '/opt/elsewhere/netivo-vitals.min.js' ) );
	}
}
