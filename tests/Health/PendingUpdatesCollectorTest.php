<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Health;

use Brain\Monkey\Functions;
use Netivo\Module\ActionLogger\Health\PendingUpdatesCollector;
use Netivo\Module\ActionLogger\Tests\TestCase;

final class PendingUpdatesCollectorTest extends TestCase {

	public function test_reads_pending_updates_from_site_transients(): void {
		Functions\when( 'get_site_transient' )->alias(
			static function ( string $key ): mixed {
				return match ( $key ) {
					'update_core'    => (object) [ 'updates' => [ (object) [ 'response' => 'upgrade', 'version' => '6.8.4' ] ] ],
					'update_plugins' => (object) [
						'checked'  => [ 'akismet/akismet.php' => '5.2' ],
						'response' => [ 'akismet/akismet.php' => (object) [ 'slug' => 'akismet', 'new_version' => '5.3' ] ],
					],
					'update_themes'  => (object) [
						'checked'  => [ 'twentytwentyfive' => '1.0' ],
						'response' => [ 'twentytwentyfive' => [ 'new_version' => '1.1' ] ],
					],
					default          => false,
				};
			}
		);

		$result = ( new PendingUpdatesCollector() )->collect();
		self::assertSame( '6.8.4', $result['core'] );
		self::assertSame( 3, $result['total'] );
		self::assertSame( 'akismet', $result['plugins'][0]['name'] );
		self::assertSame( '5.2', $result['plugins'][0]['current_version'] );
		self::assertSame( '5.3', $result['plugins'][0]['new_version'] );
		self::assertSame( '1.1', $result['themes'][0]['new_version'] );
	}
}
