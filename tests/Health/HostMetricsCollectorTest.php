<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Health;

use Netivo\Module\ActionLogger\Health\HostMetricsCollector;
use Netivo\Module\ActionLogger\Tests\TestCase;

final class HostMetricsCollectorTest extends TestCase {

	public function test_open_basedir_prefix_check(): void {
		self::assertTrue( HostMetricsCollector::path_allowed_by_open_basedir( '/proc/cpuinfo', '' ) );
		self::assertTrue( HostMetricsCollector::path_allowed_by_open_basedir( '/proc/cpuinfo', '/var/www' . PATH_SEPARATOR . '/proc' ) );
		self::assertFalse( HostMetricsCollector::path_allowed_by_open_basedir( '/proc/cpuinfo', '/var/www' ) );
	}

	public function test_collect_returns_well_shaped_array_or_null(): void {
		$metrics = ( new HostMetricsCollector() )->collect();
		if ( null === $metrics ) {
			self::assertNull( $metrics );

			return;
		}

		self::assertArrayHasKey( 'disk_free_bytes', $metrics );
		self::assertArrayHasKey( 'disk_total_bytes', $metrics );
		self::assertArrayHasKey( 'opcache_hit_rate', $metrics );
		self::assertArrayHasKey( 'php_memory_limit_mb', $metrics );
	}
}
