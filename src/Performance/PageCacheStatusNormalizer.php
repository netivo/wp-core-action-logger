<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Performance;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class PageCacheStatusNormalizer
 *
 * Extracts and normalizes full-page cache status headers emitted by common
 * CDN/proxy/server layers (Cloudflare, LiteSpeed, Varnish, Fastly, Nginx).
 */
final class PageCacheStatusNormalizer {

	/**
	 * Ordered header-to-backend detection map (checked after lowercasing header names).
	 *
	 * @var array<string, string>
	 */
	private const HEADER_BACKENDS = [
		'cf-cache-status'   => 'cloudflare',
		'x-litespeed-cache' => 'litespeed',
		'x-cache-status'    => 'varnish',
		'x-cache'           => 'varnish',
		'x-accel-expires'   => 'nginx',
	];

	/**
	 * Detects the page-cache status and backend from HTTP response headers.
	 *
	 * @param array<int, string>|null $headers Optional header lines (`Name: Value`). Uses `headers_list()` when null.
	 *
	 * @return array{status: string, backend: string}|null
	 */
	public static function from_headers( ?array $headers = null ): ?array {
		$lines = $headers ?? ( function_exists( 'headers_list' ) ? headers_list() : [] );
		if ( [] === $lines ) {
			return null;
		}

		$map = [];
		foreach ( $lines as $line ) {
			$pos = strpos( $line, ':' );
			if ( false === $pos ) {
				continue;
			}
			$name         = strtolower( trim( substr( $line, 0, $pos ) ) );
			$value        = trim( substr( $line, $pos + 1 ) );
			$map[ $name ] = $value;
		}

		foreach ( self::HEADER_BACKENDS as $header => $default_backend ) {
			if ( ! isset( $map[ $header ] ) || '' === $map[ $header ] ) {
				continue;
			}

			$backend = $default_backend;
			if ( 'x-cache' === $header && isset( $map['x-served-by'] ) && '' !== $map['x-served-by'] ) {
				$backend = 'fastly';
			}

			return [
				'status'  => self::normalize_status( $map[ $header ] ),
				'backend' => $backend,
			];
		}

		return null;
	}

	/**
	 * Normalizes a raw cache header value to the API enum.
	 *
	 * @param string $raw Raw header value.
	 *
	 * @return string One of `HIT`, `MISS`, `BYPASS`, `DYNAMIC`, `EXPIRED`, `STALE`, `REVALIDATED`, `UPDATING`, `UNKNOWN`.
	 */
	public static function normalize_status( string $raw ): string {
		$value = strtoupper( trim( $raw ) );
		if ( '' === $value ) {
			return 'UNKNOWN';
		}

		// Handle comma-separated chains (e.g. Fastly "HIT, MISS") by taking the first token.
		$first = trim( explode( ',', $value, 2 )[0] );

		if ( 'HIT' === $first || str_starts_with( $first, 'HIT ' ) || 'TCP_HIT' === $first || 'REFRESH_HIT' === $first ) {
			return 'HIT';
		}
		if ( 'MISS' === $first || str_starts_with( $first, 'MISS ' ) || 'TCP_MISS' === $first ) {
			return 'MISS';
		}
		if ( in_array( $first, [ 'BYPASS', 'NO-CACHE', 'PRIVATE', '0', 'OFF' ], true ) || str_starts_with( $first, 'BYPASS ' ) ) {
			return 'BYPASS';
		}
		if ( 'DYNAMIC' === $first || str_starts_with( $first, 'DYNAMIC ' ) ) {
			return 'DYNAMIC';
		}
		if ( 'EXPIRED' === $first || str_starts_with( $first, 'EXPIRED ' ) ) {
			return 'EXPIRED';
		}
		if ( 'STALE' === $first || str_starts_with( $first, 'STALE ' ) ) {
			return 'STALE';
		}
		if ( 'REVALIDATED' === $first || 'REVALIDATE' === $first ) {
			return 'REVALIDATED';
		}
		if ( 'UPDATING' === $first ) {
			return 'UPDATING';
		}

		return 'UNKNOWN';
	}
}
