<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Performance;

use Netivo\Module\ActionLogger\Performance\PageCacheStatusNormalizer;
use Netivo\Module\ActionLogger\Tests\TestCase;

final class PageCacheStatusNormalizerTest extends TestCase {
	public function test_returns_null_when_no_cache_headers_present(): void {
		self::assertNull(
			PageCacheStatusNormalizer::from_headers(
				[
					'Content-Type: text/html; charset=UTF-8',
					'Cache-Control: max-age=0',
				]
			)
		);
		self::assertNull( PageCacheStatusNormalizer::from_headers( [] ) );
	}

	public function test_detects_cloudflare_litespeed_varnish_fastly_and_nginx(): void {
		self::assertSame(
			[
				'status'  => 'HIT',
				'backend' => 'cloudflare',
			],
			PageCacheStatusNormalizer::from_headers( [ 'CF-Cache-Status: HIT' ] )
		);

		self::assertSame(
			[
				'status'  => 'MISS',
				'backend' => 'litespeed',
			],
			PageCacheStatusNormalizer::from_headers( [ 'X-LiteSpeed-Cache: miss' ] )
		);

		self::assertSame(
			[
				'status'  => 'BYPASS',
				'backend' => 'varnish',
			],
			PageCacheStatusNormalizer::from_headers( [ 'X-Cache-Status: BYPASS' ] )
		);

		self::assertSame(
			[
				'status'  => 'HIT',
				'backend' => 'fastly',
			],
			PageCacheStatusNormalizer::from_headers(
				[
					'X-Cache: HIT, MISS',
					'X-Served-By: cache-fra19130-FRA',
				]
			)
		);

		self::assertSame(
			[
				'status'  => 'BYPASS',
				'backend' => 'nginx',
			],
			PageCacheStatusNormalizer::from_headers( [ 'X-Accel-Expires: 0' ] )
		);
	}

	public function test_normalizes_extended_status_values(): void {
		self::assertSame( 'DYNAMIC', PageCacheStatusNormalizer::normalize_status( 'DYNAMIC' ) );
		self::assertSame( 'EXPIRED', PageCacheStatusNormalizer::normalize_status( 'expired' ) );
		self::assertSame( 'STALE', PageCacheStatusNormalizer::normalize_status( 'stale' ) );
		self::assertSame( 'REVALIDATED', PageCacheStatusNormalizer::normalize_status( 'REVALIDATED' ) );
		self::assertSame( 'UPDATING', PageCacheStatusNormalizer::normalize_status( 'updating' ) );
		self::assertSame( 'HIT', PageCacheStatusNormalizer::normalize_status( 'Hit from cloudfront' ) );
		self::assertSame( 'MISS', PageCacheStatusNormalizer::normalize_status( 'TCP_MISS' ) );
		self::assertSame( 'UNKNOWN', PageCacheStatusNormalizer::normalize_status( 'something-custom' ) );
	}
}
